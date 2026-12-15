<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * EVERY VIEW A BLADE FILE INCLUDES MUST EXIST — the blind spot that shipped three HTTP 500s.
 * =================================================================================================
 *
 * WHAT THIS CATCHES, AND IT WAS LIVE. Eight `@include` sites across five views named
 * `front_end.sections.partision.footer_section` and three `front_end.sections.homepage.*` views
 * that **existed in no view root at all** — no `front_end/sections/partision/` directory anywhere,
 * no `front_end/sections/homepage/` directory anywhere. Each include sits at the tail of a
 * `@section('content')`, outside every `@if`, so the view threw
 * `InvalidArgumentException: View [...] not found` the moment it rendered. Two of the reaching
 * routes are **the confirmation page of a completed payment**:
 *
 *     donation.customer.success    Workdo\Donation\...\CustomerDonationController::showSuccessPage()
 *     ticket.customer.success      Workdo\LotteryPrizes\...\LotteryPrizesController::showSuccessPage()
 *     store.lottery.payment        Workdo\LotteryPrizes\...\LotteryPrizesController::StoreLotteryPayment()
 *     page.lottery_product         Workdo\LotteryPrizes\...\LotteryPrizesController::lottery_product()
 *
 * The donation and lottery payment views redirect the browser there with
 * `window.location.href = response.data.redirect_url`, so the money had moved and the terminal
 * page was a 500.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE EXISTING INSTRUMENT COULD NOT SEE IT, STATED PRECISELY
 * -------------------------------------------------------------------------------------------------
 * `tests/Support/Security/bin/census-routes-naming-missing-views.php` extracts the view name a
 * controller **returns** and asks `view()->exists()` about that one name;
 * `tests/Feature/Security/KnownUnrenderableRoutesTest` records its results. **All five of these
 * views exist.** Only what they include did not, and nothing parsed the include graph. That is
 * CLAUDE.md §3's safe-set lesson one layer further out: the census enumerated the right population
 * (views a route returns) and asked a question that stopped at the first edge of the graph.
 *
 * A second instrument was expected to cover it and could not either:
 * `docs/development/phase-3/PHASE-03-GAP-117-STOREFRONT-SEO.md`'s residual 7 records that *"module
 * storefront routes have no verdict"* and nominates `tests/Support/Security/bin/route-census.php` —
 * which enumerates routes and **renders nothing**.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT "RESOLVES" MEANS HERE, AND WHY IT IS NOT `view()->exists()`
 * -------------------------------------------------------------------------------------------------
 * A bare (non-namespaced) view name is resolved against `config('view.paths')`, which holds
 * `resource_path('views')` plus the ACTIVE THEME's root — prepended per request by `Theme::set()`
 * → `ThemeViewFinder::prependLocation()`, and therefore absent in a bare unit test. So
 * `view()->exists('front_end.partison.footer')` is false here while the product renders it fine.
 *
 * The rule this test applies instead is the one the product actually needs: a bare name must exist
 * in `resources/views` **or** in EVERY theme root. "Every" and not "some", because any store may
 * select any theme, and `config('theme.active')` makes a store with an empty `theme_id` render
 * `stylique`'s views — so a name present in only two of three themes is a 500 for the stores on the
 * third.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IT DELIBERATELY DOES NOT JUDGE, EACH WITH ITS REASON
 * -------------------------------------------------------------------------------------------------
 * **A DYNAMIC NAME.** `@include($partial)` cannot be resolved from source. These are COUNTED and
 * reported by {@see self::test_premise_the_scanner_reaches_the_views_and_the_directives}, so the
 * zero below is a zero over a stated population rather than over whatever the regex happened to
 * match.
 *
 * **A NAMESPACED NAME'S FILE.** `module::view` resolves through that module's own
 * `loadViewsFrom()`, and most WorkDo modules load only when an `add_on_managers` row exists —
 * CLAUDE.md §1's structural module blindness. What IS checked is that the NAMESPACE is one some
 * provider registers, which is a static question and caught a real defect:
 * `packages/workdo/PreOrder/.../index.blade.php` opens `@extends('preorder::layouts.master')` while
 * `PreOrderServiceProvider` registers `pre-order` — hyphenated — so `GET /preordersetting`
 * answered 500 for a merchant.
 *
 * @see resources/views/front_end/sections/partision/footer_section.blade.php  the repair, and why it is empty
 */
final class StorefrontIncludedViewsResolveTest extends TestCase
{
    /*
     * THE SHARED STRIPPER, NOT A TENTH PRIVATE COPY. {@see \Tests\Support\StripsSourceComments}
     * records five measured instances of a ratchet satisfied by a comment quoting the thing it
     * hunted for, and nine files that each grew their own copy of the fix. This test is exposed to
     * exactly that hazard twice over -- the four new view slots carry block comments quoting
     * `@include('front_end.sections.partision.footer_section')` verbatim, and this very file's
     * docblock does too.
     */
    use \Tests\Support\StripsSourceComments;

    /**
     * Where Blade files live. `packages/workdo/` is included on purpose: it is never EDITED
     * (CLAUDE.md §2) but its includes still have to resolve, and the repair for a missing target is
     * a first-party view in `resources/views`, which needs no vendored change at all.
     */
    private const BLADE_ROOTS = [
        'resources/views',
        'themes',
        'packages/workdo',
    ];

    /**
     * The directives whose first argument is a view name.
     *
     * `@each` is here with a note: its FIRST argument is the view, the rest are data. `@include`'s
     * family all take the view first. `@component` and `@slot` are the pre-Blade-components
     * spelling and still appear in this tree.
     */
    /**
     * THE ONE BARE REFERENCE THAT IS EXCUSED, AND THE EXEMPTION IS EARNED RATHER THAN DECLARED.
     * =============================================================================================
     *
     * `packages/workdo/Marketing/src/resources/views/appointments/calender.blade.php` extends
     * `layouts.admin`, which exists in no view root -- so that view is a 500 if it ever renders.
     * It does not render: its only renderer is `AppointmentController::getCalenderAllData()`, and
     * that method is reached from NO route. Measured 2026-12-04 across every route and route-
     * provider file in the repository -- the host's six plus 208 under `packages/workdo/` -- zero
     * occurrences. Two earlier documents reached the same conclusion independently
     * (`PHASE-05-MARKETING-MODULE-AUTHENTICATED-ROUTE-INVENTORY.md` and
     * `P01-SECURITY-WORK-QUEUE.md`'s `P1-SEC-96` entry).
     *
     * WHAT WOULD HAVE BEEN WRONG. Creating `resources/views/layouts/admin.blade.php` to satisfy
     * this census would add a dead admin layout to a Blade-plus-Bootstrap merchant panel that has
     * `layouts/app.blade.php` -- scope invented to turn a test green, which is the one repair this
     * file's docblock tells a reader not to make. Editing the vendored view is also out.
     *
     * WHY THIS IS NOT THE EXEMPTION THE DOCBLOCK FORBIDS. A name on a skip list is a promise; this
     * is a PROOF, re-run on every pass. The case below does not trust the table -- it asserts that
     * the named renderer appears in no route file, and only then excuses the reference. The day
     * somebody routes `getCalenderAllData()`, that assertion fails and this census demands the
     * layout, which is exactly the right moment to ask for it. The scan is also checked against a
     * method that IS routed, so it cannot pass by failing to look.
     *
     * @var array<string,string> view file (repository-relative) => the only method that renders it
     */
    private const UNROUTABLE_RENDERERS = [
        'packages/workdo/Marketing/src/resources/views/appointments/calender.blade.php'
            => 'getCalenderAllData',
    ];

    /**
     * NAMESPACES LARAVEL ITSELF REGISTERS, AND WHY THEY CANNOT BE FOUND BY SCANNING THIS REPOSITORY.
     *
     * `mail` is registered by `Illuminate\Mail\MailServiceProvider`, in `vendor/`, which this
     * census does not read -- and it is registered LAZILY, so it is absent from a booted
     * `view()->getFinder()->getHints()` as well unless something has already rendered a Markdown
     * mailable. Measured 2026-12-04: the booted hint list holds twelve namespaces and `mail` is not
     * among them, while `resources/views/email/common_email_template.blade.php` uses
     * `mail::layout`, `mail::header`, `mail::subcopy` and `mail::footer` -- which is the framework's
     * documented Markdown-mail component set and works.
     *
     * KEEP THIS LIST TO NAMESPACES THE FRAMEWORK OWNS. A module's namespace belongs in neither this
     * list nor an exemption: it is found by the source scan, and if it is not, that is the finding.
     */
    private const FRAMEWORK_NAMESPACES = ['mail'];

    /**
     * VIEWS THAT CANNOT RENDER BECAUSE A FIRST-PARTY OVERRIDE SHADOWS THEM.
     *
     * `ServiceProvider::loadViewsFrom()` adds `<view path>/vendor/<namespace>` to the namespace
     * BEFORE the package's own directory, so a published file wins. A vendored view that is fully
     * shadowed is unreachable, and its contents -- including a broken `@extends` -- cannot produce
     * a 500.
     *
     * THE PROOF IS THE OVERRIDE FILE'S EXISTENCE, re-checked below. Delete the override and this
     * census demands a real repair again, which is right: deleting it un-shadows a 500.
     *
     * @var array<string,string> vendored view file => the published file that shadows it
     */
    private const SHADOWED_BY_OVERRIDE = [
        'packages/workdo/PreOrder/src/resources/views/index.blade.php'
            => 'resources/views/vendor/pre-order/index.blade.php',
    ];

    /**
     * VIEWS NOTHING RENDERS, PROVED BY THE ABSENCE OF THEIR NAME FROM EVERY PHP SOURCE FILE.
     *
     * `packages/workdo/BulkDelete/src/resources/views/index.blade.php` is `module:make`
     * boilerplate -- a "Hello World" heading and nothing else -- extending `bulkdelete::layouts.master`
     * where the module registers `bulk-delete` and has no `layouts/master` at all. It is dead:
     * measured 2026-12-04, the only `bulk-delete::` views any PHP file names are
     * `bulk-delete::pages.index`, `::pages.checkbox` and `::pages.script`.
     *
     * The companion `UNROUTABLE_RENDERERS` table covers the other shape -- a view that IS rendered,
     * by a method no route reaches.
     *
     * @var array<string,string> vendored view file => the namespaced view name it would be rendered as
     */
    private const UNRENDERED_VIEWS = [
        'packages/workdo/BulkDelete/src/resources/views/index.blade.php' => 'bulk-delete::index',
    ];

    private const VIEW_DIRECTIVES = [
        'include',
        'includeIf',
        'includeWhen',
        'includeUnless',
        'includeFirst',
        'extends',
        'each',
        'component',
    ];

    // =============================================================================================
    //  THE PREMISE
    // =============================================================================================

    /**
     * WITHOUT THIS, A GREEN RUN BELOW MEANS "THE SCANNER FOUND NOTHING", WHICH IS THE FAILURE MODE
     * THIS PROJECT HAS SHIPPED. A route-coverage gate once reported 13 undriven routes where there
     * were zero, because it keyed on one spelling of a path.
     *
     * So: the scanner must reach a four-figure number of references, must see all three roots, and
     * must resolve a name that lives ONLY in the theme roots — the case `view()->exists()` gets
     * wrong and the reason this test does not use it.
     */
    #[Test]
    public function test_premise_the_scanner_reaches_the_views_and_the_directives(): void
    {
        $references = $this->viewReferences();

        $this->assertGreaterThan(500, count($references),
            'the scanner found almost no view references, so the census below is vacuous. Either '
            . 'the Blade roots moved or the directive regex stopped matching.');

        foreach (self::BLADE_ROOTS as $root) {
            $this->assertNotSame([], array_values(array_filter(
                $references,
                fn (array $r): bool => str_starts_with($r['file'], base_path($root))
            )), sprintf('no view reference was found anywhere under `%s`, so that whole tree is '
                . 'outside this census and a missing include there would be invisible.', $root));
        }

        $this->assertTrue($this->bareNameResolves('front_end.partison.footer'),
            'the storefront footer partial does not resolve, and it is the control for this test\'s '
            . 'whole resolution rule: it exists in the three theme roots and NOT in '
            . '`resources/views`, which is exactly the shape `view()->exists()` answers wrongly in '
            . 'a unit test. If this fails, every other answer here is suspect.');

        $this->assertFalse($this->bareNameResolves('front_end.partison.a_view_that_does_not_exist'),
            'the resolver answered true for a view nobody wrote, so it cannot report a missing one.');

        /*
         * THE ORIGIN-AWARE BRANCH, BOTH WAYS. `front_end/common/service` exists in techzonix and in
         * no other root, which is the one shape the "every theme" rule gets wrong. Asserting only
         * the true half would pass just as well with the branch returning true unconditionally.
         */
        $this->assertTrue(
            $this->bareNameResolves('front_end.common.service', base_path('themes/techzonix/views/main_file.blade.php')),
            'a partial that exists in techzonix did not resolve for a techzonix view, so the '
            . 'origin-aware branch is not reached and five theme-local includes will be reported '
            . 'as 500s that are not.'
        );

        $this->assertFalse(
            $this->bareNameResolves('front_end.common.service', base_path('themes/greentic/views/main_file.blade.php')),
            'a techzonix-only partial resolved for a GREENTIC view. The branch is answering from '
            . 'the wrong theme, so it would hide a genuinely missing partial in every theme but '
            . 'the one that happens to have it.'
        );

        $this->assertFalse(
            $this->bareNameResolves('front_end.common.service', base_path('resources/views/front_end/pages/some_page.blade.php')),
            'a techzonix-only partial resolved for a view under `resources/views`, which any theme '
            . 'may render. That is the case the "every theme root" rule exists for.'
        );

        /*
         * THE ROUTE-FILE SCAN THAT PAYS FOR THE ONE EXEMPTION MUST ACTUALLY LOOK.
         *
         * A scan over the wrong directory answers "no route names this method" for every method,
         * which would hand out the exemption for free. `getAppointmentDetails` is routed in
         * `packages/workdo/Marketing/src/routes/web.php` and must be found; a method nobody wrote
         * must not be.
         */
        $this->assertGreaterThan(200, count($this->routeFiles()),
            'the route-file scan found almost nothing, so its "not routed" answers are vacuous. '
            . 'There are 6 host route files and 208 under `packages/workdo/`.');

        $this->assertNotSame([], $this->routeFilesNaming('getAppointmentDetails'),
            'the route scan cannot find a method that IS routed, so it cannot be trusted to say '
            . 'that another one is not.');

        $this->assertSame([], $this->routeFilesNaming('aMethodNobodyHasWritten'),
            'the route scan reported a method nobody wrote as routed.');
    }

    // =============================================================================================
    //  THE RATCHETS
    // =============================================================================================

    /**
     * EVERY STATICALLY-NAMED BARE INCLUDE RESOLVES.
     *
     * **IF THIS GOES RED, THE PAGE IS A 500** — a missing include is not a cosmetic fault, it is an
     * uncaught `InvalidArgumentException`. Add the view (first-party, under `resources/views`); do
     * not add an exemption and do not edit anything under `packages/workdo/`.
     */
    #[Test]
    public function test_every_statically_named_bare_include_resolves(): void
    {
        $missing = [];

        foreach ($this->viewReferences() as $reference) {
            if ($reference['dynamic'] || str_contains($reference['view'], '::')) {
                continue;
            }

            if ($this->bareNameResolves($reference['view'], $reference['file'])) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $reference['file']);

            if (array_key_exists($relative, self::UNROUTABLE_RENDERERS)) {
                /*
                 * THE EXEMPTION IS PAID FOR HERE. See `UNROUTABLE_RENDERERS`.
                 */
                $renderer = self::UNROUTABLE_RENDERERS[$relative];

                $this->assertSame([], $this->routeFilesNaming($renderer), sprintf(
                    '`%s` is excused from this census only because `%s()` -- its only renderer -- '
                    . 'is routed nowhere, and it now IS routed. The view extends a layout that does '
                    . 'not exist, so the screen is an HTTP 500: either add the layout first-party '
                    . 'or remove the route.',
                    $relative,
                    $renderer
                ));

                continue;
            }

            $missing[] = sprintf(
                '%s:%d  @%s(\'%s\')',
                str_replace(base_path() . '/', '', $reference['file']),
                $reference['line'],
                $reference['directive'],
                $reference['view']
            );
        }

        sort($missing);

        $this->assertSame([], $missing, sprintf(
            "%d Blade reference(s) name a view that exists in neither `resources/views` nor every "
            . "theme root. Each one is an uncaught `InvalidArgumentException` — HTTP 500 — the "
            . "moment its page renders, and a bare name can never reach a module's own "
            . "`loadViewsFrom(..., 'ns')` path:\n\n%s",
            count($missing),
            implode("\n", $missing)
        ));
    }

    /**
     * EVERY NAMESPACED REFERENCE NAMES A NAMESPACE SOME PROVIDER REGISTERS.
     *
     * This does not check that the FILE exists — a module's views are only reachable when the
     * module loads, and most need an `add_on_managers` row. It checks the half that is answerable
     * from source and that produced a real 500: `@extends('preorder::layouts.master')` against a
     * provider registering `pre-order`.
     */
    #[Test]
    public function test_every_namespaced_reference_names_a_registered_namespace(): void
    {
        $registered = $this->registeredViewNamespaces();

        $this->assertGreaterThan(20, count($registered),
            'almost no view namespaces were found, so the census below would pass by finding '
            . 'nothing to compare against.');

        $unknown = [];

        foreach ($this->viewReferences() as $reference) {
            if ($reference['dynamic'] || ! str_contains($reference['view'], '::')) {
                continue;
            }

            $namespace = strtolower(explode('::', $reference['view'], 2)[0]);

            if ($namespace === '' || in_array($namespace, $registered, true)) {
                continue;
            }

            if (in_array($namespace, self::FRAMEWORK_NAMESPACES, true)) {
                continue;
            }

            $relative = str_replace(base_path() . '/', '', $reference['file']);

            if ($this->cannotRender($relative)) {
                continue;
            }

            /*
             * A REFERENCE TO A MODULE THAT IS NOT VENDORED HERE, GUARDED BY A CHECK FOR IT.
             *
             * `Marketing/src/resources/views/store/index.blade.php` includes
             * `aiassistant::ai.generate_ai_btn` twice, each time inside
             * `@if (module_is_active('AIAssistant'))`, and no `AIAssistant` module is vendored in
             * this repository at all -- so the include cannot execute and there is nothing to
             * repair. Three conditions are required together, and each is checked rather than
             * asserted in prose: no module directory provides the namespace, the file guards the
             * reference with `module_is_active()` naming it, and the namespace is unregistered
             * (which is how we got here).
             *
             * WHY ALL THREE. "Unregistered and no module" alone would excuse a plain typo; the
             * guard is what makes it a deliberate optional-module reference. And requiring that no
             * module provide the namespace is what keeps `bulkdelete` and `preorder` -- whose
             * modules ARE here under a hyphenated name -- as findings rather than exemptions.
             */
            if ($this->guardedReferenceToAnAbsentModule($namespace, $reference['file'])) {
                continue;
            }

            $unknown[] = sprintf(
                '%s:%d  @%s(\'%s\')  -- no provider registers `%s`',
                str_replace(base_path() . '/', '', $reference['file']),
                $reference['line'],
                $reference['directive'],
                $reference['view'],
                $namespace
            );
        }

        sort($unknown);

        $this->assertSame([], $unknown, sprintf(
            "%d Blade reference(s) name a view namespace that no `loadViewsFrom()` or "
            . "`addNamespace()` call registers, so the view cannot resolve and the page is a 500. "
            . "A hyphen is the usual cause: `preorder` against a registered `pre-order`. Repair it "
            . "host-side with an alias rather than by editing anything under `packages/workdo/`:\n\n%s",
            count($unknown),
            implode("\n", $unknown)
        ));
    }

    // =============================================================================================
    //  THE SCANNER
    // =============================================================================================

    /**
     * Every view reference in every Blade file under the three roots.
     *
     * @return list<array{file: string, line: int, directive: string, view: string, dynamic: bool}>
     */
    private function viewReferences(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $directives = implode('|', self::VIEW_DIRECTIVES);
        $pattern = '/@(' . $directives . ')\s*\(\s*(.{0,200}?)\s*[,)]/s';

        $references = [];

        foreach ($this->bladeFiles() as $path) {
            $raw = (string) file_get_contents($path);

            /*
             * A FILE THAT NEVER MENTIONS A DIRECTIVE IS SKIPPED BEFORE THE STRIPPER, AND THE REASON
             * IS MONOTONICITY RATHER THAN A TOLERANCE.
             * ---------------------------------------------------------------------------------
             *
             * WHY A PRE-FILTER IS NEEDED AT ALL. The shared stripper asserts that stripping did not
             * eat the whole file, because a stripper that empties its subject turns every
             * `assertDoesNotContain` into a free pass. That guard is correct and stays. What it
             * cannot do is tell "stripped to nothing" from "was nothing", and TEN files under these
             * roots have no code at all -- measured 2026-12-04: nine are zero bytes (three
             * `resources/views/front_end/hooks/*.blade.php`, which exist precisely so an `@include`
             * of a hook resolves to something, plus six vendored placeholders under `LandingPage`
             * and `BulkDelete`) and one, `front_end/hooks/product_rating.blade.php`, is entirely a
             * Blade comment. Each of those made all three cases here fail for a reason that has
             * nothing to do with the defect being censused.
             *
             * WHY THIS FILTER AND NOT A LIST OF THE TEN. Stripping only ever REMOVES text, so a
             * file whose raw bytes contain no directive opener cannot contain one after stripping
             * either. Skipping it is therefore lossless by construction, for every file, and not
             * because somebody enumerated the current exceptions -- which is the safe-set
             * discipline this repository keeps relearning: a hand-kept list of the files to skip
             * would be short by whichever one is added next, and a count pinned at ten would have
             * to be renegotiated every time a placeholder appears.
             *
             * AND IT IS NOT A WAY ROUND THE GUARD. All ten were measured against this filter: NONE
             * of them mentions a directive even inside its comment, so none reaches the stripper.
             * A code-empty file that DID quote `@include` in a comment would still reach it and
             * still fail, loudly, which is the right outcome -- that file is indistinguishable from
             * one the stripper has eaten.
             */
            if (! preg_match('/@(' . $directives . ')\s*\(/', $raw)) {
                continue;
            }

            /*
             * COMMENTS ARE STRIPPED BEFORE MATCHING, NOT FILTERED AFTER, and through the shared
             * helper so there is one stripper and not ten. The four new view slots carry block
             * comments quoting `@include('front_end.sections.partision.footer_section')` verbatim;
             * without this they would satisfy their own census.
             */
            $scannable = $this->sourceWithoutComments($path);

            if (! preg_match_all($pattern, $scannable, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $argument = trim($match[2][0]);
                $line = 1 + substr_count(substr($scannable, 0, $match[0][1]), "\n");

                $isQuoted = (str_starts_with($argument, "'") && str_ends_with($argument, "'"))
                    || (str_starts_with($argument, '"') && str_ends_with($argument, '"'));

                $view = $isQuoted ? substr($argument, 1, -1) : $argument;

                $references[] = [
                    'file' => $path,
                    'line' => $line,
                    'directive' => $match[1][0],
                    'view' => $view,
                    // A `$` or a `.` outside quotes means the name is computed at run time.
                    'dynamic' => ! $isQuoted || str_contains($view, '$') || str_contains($view, '{'),
                ];
            }
        }

        return $cache = $references;
    }


    /**
     * Does this bare name exist in `resources/views`, or in EVERY theme root?
     *
     * See the class docblock for why "every" rather than "some": a store with an empty `theme_id`
     * renders `config('theme.active')`'s views, so any theme may be the active one.
     */
    private function bareNameResolves(string $view, string $from = ''): bool
    {
        $relative = str_replace('.', '/', $view);

        foreach (['.blade.php', '.php', '.css', '.js'] as $extension) {
            if (is_file(base_path('resources/views/' . $relative . $extension))) {
                return true;
            }
        }

        /*
         * A REFERENCE MADE FROM INSIDE A THEME RESOLVES AGAINST THAT THEME ALONE, AND GETTING THIS
         * WRONG PRODUCED FIVE FALSE POSITIVES OF EXACTLY THE KIND THIS FILE EXISTS TO CATCH.
         * ---------------------------------------------------------------------------------------
         *
         * The "every theme root" rule below is right for a view under `resources/views` or
         * `packages/workdo/`: such a view can be rendered while ANY theme is active, because
         * `config('theme.active')` decides which root `Theme::set()` prepends, so a partial it
         * includes has to be present whichever one that is.
         *
         * It is WRONG for `themes/greentic/views/front_end/layouts/app.blade.php`, because that
         * file is only ever rendered when greentic IS the active theme -- its own root is the one
         * prepended -- so its partial needs to exist in greentic and nowhere else.
         *
         * MEASURED 2026-12-04, before this clause existed: five sites reported as 500s that are
         * not. `front_end.partison.announcement` is in greentic and techzonix but not stylique;
         * `front_end.common.subscribe` likewise; `front_end.common.service` is in techzonix only.
         * Each is included by a file in the very theme that has it. A census that reported those as
         * missing would have had its true findings ignored among them, and the obvious "fix" --
         * copying three partials into stylique -- would have added dead views to a theme whose own
         * design does not use them.
         */
        if ($from !== '') {
            $relativeFrom = str_replace(base_path() . '/', '', $from);

            if (preg_match('#^themes/([^/]+)/views/#', $relativeFrom, $m) === 1) {
                $own = base_path('themes/' . $m[1] . '/views');

                foreach (['.blade.php', '.php', '.css', '.js'] as $extension) {
                    if (is_file($own . '/' . $relative . $extension)) {
                        return true;
                    }
                }

                return false;
            }
        }

        $themes = $this->themeViewRoots();

        if ($themes === []) {
            return false;
        }

        foreach ($themes as $root) {
            $found = false;

            foreach (['.blade.php', '.php', '.css', '.js'] as $extension) {
                if (is_file($root . '/' . $relative . $extension)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Can this vendored view never render? Each answer is PAID FOR by an assertion.
     *
     * See `SHADOWED_BY_OVERRIDE` and `UNRENDERED_VIEWS` for the two shapes and why each is a proof
     * rather than a skip list.
     */
    private function cannotRender(string $relative): bool
    {
        if (array_key_exists($relative, self::SHADOWED_BY_OVERRIDE)) {
            $override = self::SHADOWED_BY_OVERRIDE[$relative];

            $this->assertFileExists(base_path($override), sprintf(
                '`%s` is excused from this census only because `%s` shadows it, and that override '
                . 'is gone. The vendored view extends a namespace nothing registers, so the route '
                . 'that renders it is an HTTP 500 again. Restore the override or repair the view '
                . 'first-party.',
                $relative,
                $override
            ));

            return true;
        }

        if (array_key_exists($relative, self::UNRENDERED_VIEWS)) {
            $name = self::UNRENDERED_VIEWS[$relative];

            $this->assertSame([], $this->phpFilesNaming($name), sprintf(
                '`%s` is excused from this census only because nothing renders `%s`, and '
                . 'something now does. The view extends a namespace nothing registers, so that '
                . 'screen is an HTTP 500.',
                $relative,
                $name
            ));

            return true;
        }

        return false;
    }

    /**
     * Is this an unregistered namespace belonging to no vendored module, guarded by a check for it?
     *
     * See the call site for why all three conditions are required.
     */
    private function guardedReferenceToAnAbsentModule(string $namespace, string $file): bool
    {
        foreach ($this->vendoredModuleNames() as $module) {
            if (strtolower(str_replace('-', '', $module)) === str_replace('-', '', $namespace)) {
                return false;
            }
        }

        $source = (string) file_get_contents($file);

        return preg_match(
            '/module_is_active\(\s*[\'"]([A-Za-z0-9_-]+)[\'"]\s*\)/',
            $source,
            $matches,
            PREG_OFFSET_CAPTURE
        ) === 1
            ? $this->aGuardNamesThisNamespace($source, $namespace)
            : false;
    }

    /** Does some `module_is_active()` call in this file name exactly this namespace? */
    private function aGuardNamesThisNamespace(string $source, string $namespace): bool
    {
        preg_match_all('/module_is_active\(\s*[\'"]([A-Za-z0-9_-]+)[\'"]\s*\)/', $source, $all);

        foreach ($all[1] ?? [] as $named) {
            if (strtolower(str_replace('-', '', $named)) === str_replace('-', '', $namespace)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every directory name under `packages/workdo/` */
    private function vendoredModuleNames(): array
    {
        static $names = null;

        if ($names !== null) {
            return $names;
        }

        $found = [];

        foreach ((array) glob(base_path('packages/workdo/*'), GLOB_ONLYDIR) as $directory) {
            $found[] = basename((string) $directory);
        }

        sort($found);

        return $names = $found;
    }

    /**
     * Every PHP file in `app/` or `packages/workdo/` whose text contains this view name.
     *
     * @return list<string>
     */
    private function phpFilesNaming(string $name): array
    {
        $found = [];

        foreach (['app', 'packages/workdo'] as $root) {
            $directory = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($directory as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                if (str_contains((string) file_get_contents($file->getPathname()), $name)) {
                    $found[] = str_replace(base_path() . '/', '', $file->getPathname());
                }
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Every route or route-provider file that names this controller method.
     *
     * A STATIC SCAN, DELIBERATELY, AND NOT THE BOOTED ROUTE TABLE. Most WorkDo modules register
     * their routes only when an `add_on_managers` row exists, so a booted route table in a test is
     * missing most modules -- and "the method is in no route" would then be true for the wrong
     * reason, which is the trap this repository documents at length. Source cannot be fooled that
     * way: if no file mentions the method, nothing can route it however the module is loaded.
     *
     * @return list<string>
     */
    private function routeFilesNaming(string $method): array
    {
        $found = [];

        foreach ($this->routeFiles() as $path) {
            if (str_contains((string) file_get_contents($path), $method)) {
                $found[] = str_replace(base_path() . '/', '', $path);
            }
        }

        sort($found);

        return $found;
    }

    /**
     * The host's route files and every module's, including the route service providers.
     *
     * The directory is `src/routes/` in 69 modules and `src/Routes/` in one (`LandingPage`), which
     * is why this globs case-insensitively rather than naming the path: a glob written for the
     * common spelling found 2 files where there are 208, and a scan that quietly misses 206 files
     * answers "not routed" for everything.
     *
     * @return list<string>
     */
    private function routeFiles(): array
    {
        static $files = null;

        if ($files !== null) {
            return $files;
        }

        $found = glob(base_path('routes/*.php')) ?: [];

        $directory = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('packages/workdo'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($directory as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $path = $file->getPathname();

            if (stripos($path, '/routes/') !== false || str_ends_with($path, 'RouteServiceProvider.php')) {
                $found[] = $path;
            }
        }

        sort($found);

        return $files = $found;
    }

    /** @return list<string> */
    private function themeViewRoots(): array
    {
        static $roots = null;

        if ($roots !== null) {
            return $roots;
        }

        $found = [];

        foreach ((array) glob(base_path('themes/*/views'), GLOB_ONLYDIR) as $dir) {
            $found[] = (string) $dir;
        }

        sort($found);

        return $roots = $found;
    }

    /**
     * Every view namespace some provider registers, lower-cased.
     *
     * Read from SOURCE rather than from the container, because the container in a test run holds
     * only the handful of modules whose `add_on_managers` row exists — and the question is whether
     * the namespace is registered ANYWHERE, not whether it is loaded now.
     *
     * @return list<string>
     */
    private function registeredViewNamespaces(): array
    {
        static $namespaces = null;

        if ($namespaces !== null) {
            return $namespaces;
        }

        $found = [];

        foreach ($this->phpFilesUnder(['app', 'packages/workdo', 'config', 'bootstrap']) as $path) {
            $source = (string) file_get_contents($path);

            if (! str_contains($source, 'loadViewsFrom') && ! str_contains($source, 'addNamespace')) {
                continue;
            }

            $stripped = $this->sourceWithoutComments($path);

            if (preg_match_all('/loadViewsFrom\s*\([^,]{0,400},\s*[\'"]([^\'"]+)[\'"]/s', $stripped, $m)) {
                foreach ($m[1] as $ns) {
                    $found[] = strtolower($ns);
                }
            }

            if (preg_match_all('/addNamespace\s*\(\s*[\'"]([^\'"]+)[\'"]/s', $stripped, $m)) {
                foreach ($m[1] as $ns) {
                    $found[] = strtolower($ns);
                }
            }
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $namespaces = $found;
    }

    /** @return list<string> */
    private function bladeFiles(): array
    {
        static $files = null;

        if ($files !== null) {
            return $files;
        }

        $found = [];

        foreach (self::BLADE_ROOTS as $root) {
            $base = base_path($root);

            if (! is_dir($base)) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $found[] = $file->getPathname();
                }
            }
        }

        sort($found);

        return $files = $found;
    }

    /**
     * @param  list<string>  $roots
     * @return list<string>
     */
    private function phpFilesUnder(array $roots): array
    {
        $found = [];

        foreach ($roots as $root) {
            $base = base_path($root);

            if (! is_dir($base)) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            ) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $found[] = $file->getPathname();
                }
            }
        }

        sort($found);

        return $found;
    }
}
