/**
 * GAP-179 / P06-06 -- THE SUPER-ADMIN SURFACE, MEASURED IN THE FOUR REAL CONFIGURATIONS.
 * =================================================================================================
 *
 * Phase 2.5 established the bar for merchant surfaces and the instruments for proving it. This is
 * the same instrument pointed at the PLATFORM OPERATOR's screens, which Phase 2.5 was explicitly
 * scoped away from ("Premium Merchant Experience ... premium UI/UX across merchant web and
 * Flutter"). It reuses Phase 2.5's two foundations rather than inventing a second standard:
 *
 *   the state tool        docs/development/phase-2/tools/set-admin-preview-state.php
 *   the contrast walk     the compositing + WCAG algorithm from
 *                         docs/development/phase-2.5/tools/census-low-contrast-text.cjs
 *
 * WHAT IT ADDS, and each addition is here because the thing it guards has really gone wrong:
 *
 *  1. IT SIGNS IN AS THE OPERATOR, NOT THE MERCHANT. Every Phase 2.5 live harness passes
 *     `merchant@example.test`. The operator's chrome is a different code path --
 *     `layouts/app.blade.php:2-7` takes `getAdminAllSetting()` for type `admin` and
 *     `getSuperAdminAllSetting()` for everyone else -- so a merchant run says nothing about it.
 *
 *  2. IT ASSERTS THE DARK PREMISE PER PAGE AND REFUSES TO MEASURE WITHOUT IT.
 *     THE ADMIN THEME IS A SETTING, NOT `prefers-color-scheme`. It is the `cust_darklayout`
 *     setting choosing `style-dark.css`, so Playwright's `colorScheme` emulation changes nothing
 *     and produces two identical "light" captures -- already recorded as a failure mode in this
 *     repository, twice, in two directions. A premise that is merely hoped for is how four
 *     byte-identical light/dark pairs were once filed as evidence. Here a dark pass must observe
 *     `data-ss-theme="dark"`, the dark host sheet in `#main-style-link`, AND a body background of
 *     exactly rgb(34,36,44); a light pass must observe none of those. A mismatch is a FAILURE with
 *     its own line, never a skip.
 *
 *  3. IT CATCHES `redirect()->back()`. A screen the principal cannot open answers HTTP 200 with a
 *     fully rendered page -- the PREVIOUS screen. Measured on this fixture: six operator screens
 *     in a row each photographed their predecessor while reporting 200. So the final URL is
 *     compared with the requested one and a mismatch is a failure, not a pass.
 *
 *  4. IT REPORTS DISTINCT CAPTURES. Two combinations that render byte-identically are evidence of
 *     a broken harness, not of a page that looks the same -- the direction at least must differ.
 *     Each capture's SHA-256 is printed so a reader can see the four differ.
 *
 * NEITHER THE THRESHOLD NOR THE SURFACE LIST MAY BE RELAXED TO MAKE A RUN PASS. The floors are
 * WCAG 2.1 AA: 4.5:1 for body text, 3:1 for large text (>=24px, or >=18.66px at weight >=700).
 *
 * PRECONDITIONS, all of which fail loudly rather than silently:
 *   - a dev server YOU STARTED, serving THIS worktree's public/ and database/p2dev.sqlite with
 *     CACHE_STORE=file (PORT=<yours> docs/development/phase-2.5/tools/serve-dev.sh, or the same
 *     four variables by hand), named with --base. **PICK A PORT NO OTHER WORKTREE IS USING AND
 *     VERIFY THE DOCROOT BEFORE TRUSTING A NUMBER.** This line said "127.0.0.1:8899" until
 *     2026-12-01, which is the default below; on that date 8899 was another lane's server, so a
 *     run that took the default would have measured ANOTHER WORKTREE'S CODE and reported it
 *     against this one -- a wrong reading that passes, with nothing in the output to show it.
 *     `ls -l /proc/<pid>/cwd` for the serving process, and fetch one stylesheet and count its
 *     rules, before reading a single contrast figure.
 *   - `operator@example.test` present, type `super admin` (database/seed-p2dev.php)
 *   - that operator holding production's `super admin` role
 *     (tests/Support/bin/grant-dev-operator-role.php -- WITHOUT IT MOST SCREENS ANSWER
 *     `redirect()->back()` AND THE RUN MEASURES THE PREVIOUS PAGE)
 *
 * usage:
 *   node tests/Support/bin/measure-superadmin-premium-live.cjs \
 *        [--out <dir>] [--combos light-en,dark-en,light-ar,dark-ar] [--surfaces /a,/b] [--shots]
 *
 * exit 0 only when every premise held and no contrast floor was breached.
 */
'use strict';

const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const REPO = path.resolve(__dirname, '../../..');
const STATE_TOOL = path.join(REPO, 'docs/development/phase-2/tools/set-admin-preview-state.php');
const OPERATOR = 'operator@example.test';
const OPERATOR_PASSWORD = 'password';

const argv = process.argv.slice(2);
const arg = (k, d) => { const i = argv.indexOf('--' + k); return i >= 0 ? argv[i + 1] : d; };
const has = (k) => argv.includes('--' + k);

const BASE = arg('base', 'http://127.0.0.1:8899');

/*
 * `--skip-state` EXISTS ONLY TO PROVE THE PREMISE ASSERTION BITES, and it is the one flag that
 * makes this harness lie on purpose. With it the theme/direction state is NOT written, so the
 * run still CLAIMS the combination it was asked for while the server serves whatever it was
 * already serving. Every premise must then fail.
 *
 * Without such a switch the premise assertion is unfalsifiable from the outside: a harness whose
 * dark pass silently measured the light theme is exactly the failure already recorded twice in
 * this repository, and "I added an assertion" is not evidence that the assertion can fail.
 *
 *   php docs/development/phase-2/tools/set-admin-preview-state.php 1 light ltr en operator@example.test
 *   node tests/Support/bin/measure-superadmin-premium-live.cjs --combos dark-en --skip-state
 *     -> expect: premise failures == the number of surfaces, contrast findings == 0 (nothing is
 *        measured, because a failed premise refuses to measure)
 */
const SKIP_STATE = has('skip-state');
const OUT = arg('out', null);
const SHOTS = has('shots') || !!OUT;

/*
 * THE SURFACE LIST IS DERIVED FROM THE ROUTE TABLE, NOT CHOSEN BY EYE, and it is split because
 * the two tiers are different kinds of thing and carry different ownership.
 *
 * TIER A -- OPERATOR-EXCLUSIVE. Every one carries `App\Http\Middleware\PlatformOperatorOnly`, so
 * no merchant can reach it and Phase 2.5 cannot have covered it. Taken from
 * `php artisan route:list --json`, filtered on that middleware, GET only, page-rendering only
 * (the export and action endpoints are excluded: there is nothing to look at).
 *
 * TIER B -- SHARED CHROME, OPERATOR CONTENT. Reached through the same `layouts.app` as a
 * merchant's screens, but what they SHOW the operator is the platform's own data: every tenant's
 * stores, the subscription plans, the platform's own settings. Identified by the views that branch
 * on `type == 'super admin'` plus the screens production's `super admin` role is granted.
 */
const TIER_A = [
  ['/platform/revenue', 'resources/views/superadmin/platform_revenue.blade.php'],
  ['/platform/resources', 'resources/views/superadmin/platform_resources.blade.php'],
  ['/platform/analytics', 'resources/views/platform/analytics.blade.php'],
  ['/platform/documentation', 'resources/views/platform/docs/'],
  ['/platform/site-content', 'resources/views/platform/content/index.blade.php'],
  ['/platform/site-content/home', 'resources/views/platform/content/edit.blade.php'],
  ['/plan-coupon', 'resources/views/plan-coupon/index.blade.php'],
  /* GAP-179 slice 3. `plan-coupon/show.blade.php` is a `PlatformOperatorOnly` GET that renders a
     page, so it belongs on this list on the same grounds as every other Tier A entry, and it was
     never on it -- it needs a `plan_coupons` row to resolve, and the fixture had none, which is
     how a reachable surface reads as absent. `plan_coupons.id = 1` is the fixture's only coupon. */
  ['/plan-coupon/1', 'resources/views/plan-coupon/show.blade.php'],
  ['/super-admin/lynomia-integration', 'packages/workdo/LynomiaChat (first-party)'],
  /*
   * `ADM-002` / `CTRL-001`/`002`/`003` / `SUPPORT-004`(b) -- FIVE MORE SURFACES THAT MEET THIS
   * LIST'S OWN DERIVATION RULE AND WERE NOT ON IT. THE SECOND TIME THIS HAS HAPPENED, which is
   * the part worth acting on rather than just fixing.
   *
   * NAV-004's note directly above records four such screens. These five arrived the same way,
   * from three more workstreams, and every one is a `PlatformOperatorOnly` page-rendering GET:
   *
   *   /platform/stores        `ADM-002`'s Store 360 roster      (StoreThreeSixtyController::index)
   *   /platform/stores/1      `ADM-002`'s Store 360 detail      (::show; `1` is the fixture store)
   *   /platform/feature-control  `CTRL-001`/`002`
   *   /platform/maintenance      `CTRL-003`
   *   /platform/support-access   `SUPPORT-004`(b)/`SUPPORT-005`'s operator queue
   *
   * `ADM-002`'s requirement row names the consequence exactly: its gap (a) is *"the two screens
   * have had no four-combination (AR/EN x light/dark) visual capture and the contrast harness was
   * not run"*, and THIS IS WHY -- the screens were built, gated, tested and navigable, and the
   * instrument that would have measured them did not know they existed.
   *
   * AND THE FAILURE MODE WAS SILENT, WHICH IS THE REAL FINDING. `--surfaces /platform/stores`
   * against the old list filtered to the EMPTY SET and the run printed
   * `surfaces requested 0 / measured 0 of 0 / contrast findings 0` and then **PASS**. Measured, on
   * this fixture, before these lines existed. A harness that passes while measuring nothing is the
   * first failure mode CLAUDE.md names, so `--surfaces` now REFUSES a name this list does not
   * carry instead of silently measuring nothing -- see the guard below `SURFACES`.
   *
   * `/platform/stores/1` IS PARAMETERISED AND THAT IS DELIBERATE HERE, unlike in
   * `OperatorPlatformNavigationTest`, which excludes parameterised uris because they have no
   * standalone address to put in a sidebar. A contrast harness has the opposite need: the detail
   * screen is where the data actually renders, and the roster alone would measure a table of
   * links. `1` is the fixture's only store (`seed-p2dev.php`: store=1).
   */
  ['/platform/stores', 'resources/views/superadmin/store_360_index.blade.php'],
  ['/platform/stores/1', 'resources/views/superadmin/store_360.blade.php'],
  ['/platform/feature-control', 'resources/views/platform/feature_control.blade.php'],
  ['/platform/maintenance', 'resources/views/platform/maintenance.blade.php'],
  ['/platform/support-access', 'resources/views/superadmin/support_access_queue.blade.php'],

  /*
   * ADDED 2026-12-06, AND IT WAS FOUND BY THE HAZARD THIS LIST'S OWN 2026-12-01 NOTE NAMED.
   *
   * `IAM-001`'s operator-access screen shipped on 2026-12-06 and was not here. The note above
   * records FIVE surfaces accumulating unmeasured on 2026-12-01 and FOUR before that, says this
   * hand-typed list is the reason, and stops at naming it because a `.cjs` needing a browser
   * cannot be a PHPUnit ratchet. **The missing direction CAN be**: nothing about comparing this
   * list with the booted route table needs a browser, only reading this file as text. So
   * `tests/Unit/Ui/OperatorContrastSurfacesStayMeasuredTest::test_every_operator_page_route_is_on_the_harnesss_surface_list`
   * now computes the operator-gated page GETs from the router and fails naming any that is not
   * here or declared not-a-page with a reason -- the same mechanism
   * `OperatorPlatformNavigationTest` uses for the sidebar, which is why a new screen joins THAT
   * census by itself. The first run of it named this very screen, from the slice that built it.
   */
  ['/platform/operator-access', 'resources/views/iam/operator-access.blade.php'],
  /*
   * TWO MORE, AND THESE WERE NOT FOUND BY HAND. `OperatorContrastSurfaceCensusTest` computes the
   * operator-gated GET set from the booted route table and compares it with THIS LIST, so it
   * reported them by itself the first time it ran:
   *
   *   /platform/incidents/{incident}            SuperAdminIncidentsController::show
   *                                             -> view('superadmin.platform_incidents.show')
   *
   * A THIRD WAS FOUND AND IS DELIBERATELY NOT HERE: `/platform/documentation/{category}/{article}`
   * (`DocumentationEditorialController::preview`). It renders `platform.docs.article` in the
   * PUBLIC platform layout, not the admin chrome -- MEASURED: `data-ss-theme="auto"`, which
   * follows `prefers-color-scheme` rather than the `cust_darklayout` SETTING this harness drives,
   * so both dark combinations fail this harness's own theme premise and both light ones report a
   * gradient-background false positive. It is declared in
   * `OperatorContrastSurfaceCensusTest::NOT_THE_ADMIN_CHROME` with that measurement, rather than
   * left on this list to fail forever -- a harness that always fails is a harness somebody
   * switches off.
   *
   * BOTH ARE DETAIL PAGES WHOSE INDEX WAS ALREADY ON THIS LIST, which is the shape to watch for:
   * `/platform/incidents` and `/platform/documentation` were both here, so the list LOOKED complete
   * for those two features while the screen where the data actually renders was unmeasured. An
   * index is a table of links; the detail page is the content.
   *
   * THE IDS ARE THE FIXTURE'S. `seed-p2dev.php` seeds `platform_incidents=1` (its own comment:
   * "+history, so platform/incidents renders a row"), and the documentation article is the first
   * published one in `resources/docs/{en,ar}/01-getting-started/`. A wrong id does not read as a
   * clean surface here: the harness compares the landed url with the requested one and counts a
   * mismatch as a premise failure, which is what `redirect()->back()` on an unresolvable row would
   * produce.
   */
  ['/platform/incidents/1', 'resources/views/superadmin/platform_incidents/show.blade.php'],
  /*
   * NAV-004. FOUR SURFACES THAT MET THIS LIST'S OWN DERIVATION RULE AND WERE NOT ON IT.
   *
   * Every one is a parameterless GET carrying `App\Http\Middleware\PlatformOperatorOnly` that
   * renders a page -- the exact filter the comment above describes -- so their absence was drift,
   * not a judgement. The list is a frozen snapshot of a route-table query and the route table
   * moved: `platform/operations` (OPS-001), `platform/incidents` (OPS-003), `platform/approvals`
   * and `platform/verification` (the KYC review queue) all shipped after it was taken, and all
   * four shipped with no navigation entry either, which is what NAV-004 closed.
   *
   * `/platform/stores` (Store 360, ADM-002) is the FIFTH of that shape and is deliberately still
   * absent: it belongs to another workstream's slice and adding it here would take its contrast
   * baseline without its author. Recorded so the next reader sees a stated gap rather than a
   * complete-looking list. The same drift will happen again -- this list cannot be derived at
   * runtime without a booted application, and a harness that boots one is a different tool.
   */
  ['/platform/verification', 'resources/views/kyc/queue.blade.php'],
  ['/platform/approvals', 'resources/views/platform/approvals.blade.php'],
  ['/platform/incidents', 'resources/views/superadmin/platform_incidents/index.blade.php'],
  ['/platform/operations', 'resources/views/superadmin/platform_operations.blade.php'],
  /*
   * `J46` -- THE THIRD TIME, AND THE CENSUS CAUGHT IT THIS TIME INSTEAD OF AN ACCIDENT.
   *
   * `/platform/release-notes` (`PlatformReleaseNotesController::index`) is a `PlatformOperatorOnly`
   * page-rendering GET in the admin chrome: a form the operator writes a note in and a table of
   * every note with whether merchants can read it. It meets this list's own derivation rule and
   * arrived on 2026-12-02 without being added -- the eleventh screen to do so across eight
   * workstreams -- and `OperatorContrastSurfaceCensusTest` named it unprompted, which is exactly
   * what that census was built for after the first nine were found by accident.
   *
   * NEITHER EXEMPTION WOULD HAVE BEEN TRUE, so there was no cheaper honest answer than this line:
   * `NOT_A_SURFACE` means *there is nothing to look at* and this screen is a form and a table, and
   * `NOT_THE_ADMIN_CHROME` means *it is drawn in another layout* and this one extends
   * `layouts/app.blade.php` like every surface above it.
   *
   * THE CAPTURE HAS NOT BEEN TAKEN. This slice is the navigation and recognition repair; it
   * declares the surface so the instrument knows it exists, and the four-combination
   * (AR/EN x light/dark) run against it is the contrast workstream's, unrun as of 2026-12-02. A
   * declared surface with no capture is a known gap; an undeclared one is an invisible one, which
   * is the whole argument of the note above.
   */
  ['/platform/release-notes', 'resources/views/platform/release_notes.blade.php'],
  /*
   * `IAM-001` -- THE TWELFTH, AND THE CENSUS CAUGHT IT TOO, WHICH IS NOW THE SECOND IN A ROW.
   *
   * `/platform/staff` (`PlatformStaffController::index`) is a `PlatformOperatorOnly` page-rendering
   * GET in the admin chrome: one card per Super Admin staff member, each with a capability
   * checklist, role-template buttons and the two access-withdrawal forms. It meets this list's
   * derivation rule and arrived with `18846e008` without being added here.
   *
   * NEITHER EXEMPTION IS TRUE: it is not `NOT_A_SURFACE` -- it is the densest operator form on
   * this list, and the one whose checkbox groups and quiet-danger buttons are most likely to carry
   * a contrast finding -- and it is not `NOT_THE_ADMIN_CHROME`, because it `@extends`
   * `layouts/app.blade.php` like every surface above it.
   *
   * THE CAPTURE HAS NOT BEEN TAKEN, on the same terms as `/platform/release-notes` above: this
   * declaration makes the instrument aware of the surface, and the four-combination
   * (AR/EN x light/dark) run is the contrast workstream's. A declared surface with no capture is a
   * known gap; an undeclared one is invisible, which is the argument of both notes above.
   */
  ['/platform/staff', 'resources/views/superadmin/operator_staff.blade.php'],
  /*
   * `P01-LEDGER-SEC-32` AND `P01-F7` -- THE THIRTEENTH AND FOURTEENTH, AND THE CENSUS CAUGHT BOTH
   * AT A MERGE, WHICH IS A THIRD WAY FOR THIS TO HAPPEN AND THE ONE THE NOTES ABOVE DO NOT COVER.
   *
   * The twelve before these arrived on a branch that forgot this file. These two did not: they
   * arrived on a branch that forgot it AND the branch that carried the census was a different one,
   * so neither branch was red on its own and the pair only reddened once both were in one tree.
   * That is worth writing down because the lesson everybody drew from the first twelve -- *run the
   * census in your slice* -- would not have caught it. Nothing but the merge could.
   *
   *   /platform/host-claims   `SuperAdminHostClaimsController::index` -> superadmin.host_claims
   *   /platform/security-log  `SuperAdminSecurityLogController::index` -> superadmin.security_log
   *
   * NEITHER EXEMPTION IS TRUE FOR EITHER, and both were checked rather than assumed.
   * `NOT_A_SURFACE` means *there is nothing to look at*: the host-claims screen is a table of
   * claims with a release form per row, and the security-log screen is a filter form and a line
   * table. `NOT_THE_ADMIN_CHROME` means *drawn in another layout*: both `@extends`
   * `layouts/app.blade.php`, like every surface above them and unlike the documentation preview.
   *
   * THE CAPTURE HAS NOT BEEN TAKEN, on the same terms as the two notes above. Both screens are
   * worth a real look rather than a formality: the host-claims table carries a `certificate` glyph
   * beside rows that are deliberately NOT a verified state, and the security-log table renders
   * refusal lines whose severity colouring is the first thing a contrast run would question --
   * which is lane H's measured `btn-outline-*`-on-dark family, one screen along.
   */
  ['/platform/host-claims', 'resources/views/superadmin/host_claims.blade.php'],
  ['/platform/security-log', 'resources/views/superadmin/security_log.blade.php'],

  /*
   * `J35` -- THE OPERATOR DECISION QUEUE, DECLARED BY THE SLICE THAT ADDED IT (2026-12-06).
   *
   * `/platform/decisions` (`OperatorDecisionQueueController::index`) is a `PlatformOperatorOnly`
   * page-rendering GET in the admin chrome: a summary block, one card per waiting source and a
   * table of everything awaiting an operator decision. It meets this list's own derivation rule,
   * so neither exemption is available -- `NOT_A_SURFACE` means there is nothing to look at and
   * this is a table, `NOT_THE_ADMIN_CHROME` means it is drawn elsewhere and it
   * `@extends('layouts.app')`.
   *
   * ADDED IN THE SAME COMMIT AS THE SCREEN, which is the point: eleven screens before it arrived
   * undeclared across eight workstreams, and `OperatorContrastSurfaceCensusTest` named this one in
   * the slice's own run rather than weeks later. It uses only design-system components already
   * measured on other surfaces (`ss.page-header` via the layout's sections, `ss.card`,
   * `ss.attention`, `ss.chip`, `ss.empty`, `.ss-table-wrap`, `.ss-deflist`) and introduces no new
   * colour pair -- but that is an argument about its inputs, NOT a measurement of the rendered
   * page. **THE CAPTURE HAS NOT BEEN TAKEN**: the four-combination (AR/EN x light/dark) run is the
   * contrast workstream's and is unrun as of 2026-12-06. A declared surface with no capture is a
   * known gap; an undeclared one is invisible.
   *
   * ITS GRID IS EMPTY ON A STOCK FIXTURE, which §15 of `PHASE-06-SUPER-ADMIN-UX.md` records as the
   * way a defect hides identically to a missing list entry: with no pending approval, KYC record,
   * plan request or module review, the screen renders its `ss.empty` state and the table that
   * carries the colour is never drawn. Whoever takes the capture must seed one waiting item of at
   * least one source first, or the run measures the empty state and reports it clean.
   */
  ['/platform/decisions', 'resources/views/superadmin/decisions.blade.php'],
  /*
   * `SUPPORT-004`'s FOURTH CLAUSE, 2026-12-13 -- THE SCOPED SUPPORT CONSOLE, FOUR SURFACES.
   *
   * The index plus one page per served slice, because the three slice pages are three DIFFERENT
   * tables: orders, products and customers each carry their own columns, their own badges and, in
   * the orders case, an amount with the order's own recorded currency beside it. Measuring one and
   * declaring the feature covered is the index-is-a-table-of-links mistake the note above records
   * for `/platform/incidents`, one level down.
   *
   * THE IDS AND SLICES ARE THE FIXTURE'S, AND THE FIXTURE WAS EXTENDED IN THE SAME CHANGE.
   * `seed-p2dev.php` had NO support-access grant at all, which is why `/platform/support-access`
   * above has been on this list since `SUPPORT-004` (b) shipped while measuring only its three
   * empty states -- the `platform/approvals` and `plan-coupon/edit` finding a fifth time. It now
   * seeds three live, consented grants through the real writers, one per served scope:
   * `1 => orders`, `2 => catalogue`, `3 => customers`. A wrong id does not read as a clean surface
   * here: every refusal in `SupportAccessConsoleController` is a redirect to the console index, and
   * the harness counts a landed-url mismatch as a premise failure.
   *
   * THE GRANTS EXPIRE, which no other entry on this list does, so RE-SEED BEFORE MEASURING. The
   * fixture stamps `now + ceiling` and `SupportAccessGate::grantIsActive()` re-asks expiry on every
   * hit, so a stale fixture renders the console's empty state and the three slice pages become
   * premise failures rather than quietly-clean surfaces. That is the mechanism working.
   */
  ['/platform/support-console', 'resources/views/superadmin/support_access_console.blade.php'],
  ['/platform/support-console/1/orders', 'resources/views/superadmin/support_access_console_slice.blade.php'],
  ['/platform/support-console/2/catalogue', 'resources/views/superadmin/support_access_console_slice.blade.php'],
  ['/platform/support-console/3/customers', 'resources/views/superadmin/support_access_console_slice.blade.php'],
];

const TIER_B = [
  ['/dashboard', 'resources/views/superadmin/dashboard.blade.php'],
  ['/plan', 'resources/views/plans/index.blade.php'],
  ['/plan/create', 'resources/views/plans/create.blade.php'],
  /* GAP-179 slice 2. `plans/edit.blade.php` was NOT in slice 1's list and that was an omission,
     not a judgement: comment-stripped, it carries the SAME five offending elements as
     `plans/create.blade.php` (four `.text-danger` notes and one `.input-group-text`) and differs
     from it only in indentation and quote style. Fixing one of a byte-similar pair and measuring
     only that one is how a defect survives its own repair, so the edit form is a surface now.
     The id is the dev fixture's only plan (`plans.id = 1`, "P2 Dev Plan"). */
  ['/plan/1/edit', 'resources/views/plans/edit.blade.php'],
  ['/plan-request', 'resources/views/plan_request/index.blade.php'],
  ['/stores', 'resources/views/store/index.blade.php'],
  ['/stores/create', 'resources/views/store/create.blade.php'],
  ['/users', 'resources/views/users/index.blade.php'],
  ['/setting', 'resources/views/setting/index.blade.php'],
  ['/countries', 'resources/views/country/index.blade.php'],
  ['/currency', 'resources/views/currency/index.blade.php'],
  ['/modules/list', 'resources/views/module/index.blade.php'],
  ['/modules/add', 'resources/views/module/add.blade.php'],
  ['/profile', 'resources/views/users/profile.blade.php'],
];

/*
 * TIER C -- MODAL FRAGMENTS, AND THEY CANNOT BE MEASURED BY NAVIGATING TO THEM.
 *
 * MEASURED: a direct GET of `/users/create`, `/plan-coupon/create` or `/stores/user/create`
 * answers HTTP 200 with a form and NO DOCUMENT CHROME AT ALL -- `data-ss-theme` null, body
 * background `rgba(0,0,0,0)`, `#main-style-link` absent, `lang` and `dir` null. They are
 * `@extends`-less partials that `data-ajax-popup="true"` loads into a Bootstrap modal, so a
 * standalone navigation renders them against the browser's defaults: black on white, in both
 * "themes", in both directions.
 *
 * ON THE FIRST BASELINE RUN THAT PRODUCED TWELVE PREMISE FAILURES -- three surfaces x four
 * combinations -- AND THAT IS THE CORRECT OUTCOME FOR A NAVIGATION. It is the wrong QUESTION.
 * The fragment's real contrast is whatever it measures inside the dialog on its parent screen,
 * so it is opened there: click the trigger, wait for the dialog, scan. The parent screen supplies
 * the theme, so the premise is asserted on the parent before the dialog opens.
 */
const TIER_C = [
  ['/users#create', 'resources/views/users/create.blade.php', '/users', 'a[data-ajax-popup="true"][data-url*="users/create"]'],
  ['/plan-coupon#create', 'resources/views/plan-coupon/create.blade.php', '/plan-coupon', '[data-url*="plan-coupon/create"]'],
  /* GAP-179 slice 3, AND IT IS THE SLICE-2 FINDING A THIRD TIME.
     `plan-coupon/edit.blade.php` is `create.blade.php` with `Form::model` instead of `Form::open`
     and `Update` instead of `Create`. Comment-stripped, the two differ in six lines. It was NOT a
     surface, for two compounding reasons: the Tier C list was written from the three
     `data-ajax-popup` triggers that are visible on an EMPTY grid, and the edit trigger lives in
     `plan-coupon/action.blade.php`, which only renders once a coupon ROW exists -- and
     `seed-p2dev.php` created none. So the screen was unmeasurable, not clean, and it carried BOTH
     the 2.58:1 `btn-badge btn-primary` that slice 1 existed to close and the 3.07:1
     `btn-outline-primary` that slice 1 recorded on its twin. Adding it RAISED the measured
     baseline before anything was repaired, which is the only honest way for it to appear. */
  ['/plan-coupon#edit', 'resources/views/plan-coupon/edit.blade.php', '/plan-coupon', '[data-url*="plan-coupon/1/edit"]'],
  ['/stores#user-create', 'resources/views/store/user-create.blade.php', '/stores', '[data-url*="stores/user/create"]'],
];

const ALL = [...TIER_A.map(([u, v]) => ({ uri: u, view: v, tier: 'A' })),
             ...TIER_B.map(([u, v]) => ({ uri: u, view: v, tier: 'B' })),
             ...TIER_C.map(([u, v, parent, trigger]) => ({ uri: u, view: v, tier: 'C', parent, trigger }))];

const surfaceFilter = arg('surfaces', null);
const SURFACES = surfaceFilter
  ? ALL.filter(s => surfaceFilter.split(',').map(x => x.trim()).includes(s.uri))
  : ALL;

/*
 * AN UNKNOWN `--surfaces` NAME IS A HARD FAILURE, NOT AN EMPTY RUN.
 *
 * MEASURED 2026-12-01, and it is the reason the five surfaces above were found:
 * `--surfaces /platform/stores` against a list that did not carry it filtered to the EMPTY SET,
 * and this harness printed `surfaces requested 0`, `measured 0 of 0`, `contrast findings 0` and
 * then **PASS**, exit 0. Every assertion downstream is trivially satisfied by an empty set --
 * CLAUDE.md's first named failure mode, and the same shape as `mutate.py`'s "the filter matched NO
 * TEST, so this run proves nothing" guard, which exists because six mutations in a row once
 * reported SURVIVED against code that had not been mutated.
 *
 * A caller naming a surface this list does not carry has either mistyped it or is asking for a
 * screen nobody has added, and in both cases the honest answer is to say so and stop. The names
 * are printed, because the useful question when this fires is "which spelling does the list use".
 */
if (surfaceFilter) {
  const known = new Set(ALL.map(s => s.uri));
  const unknown = surfaceFilter.split(',').map(x => x.trim()).filter(Boolean).filter(u => !known.has(u));

  if (unknown.length) {
    console.error('\n!! --surfaces names ' + unknown.length + ' surface(s) this harness does not carry:');
    unknown.forEach(u => console.error('     ' + u));
    console.error('\n   A filter that matches nothing makes every assertion below vacuous and this');
    console.error('   run would print PASS having measured nothing. Add the surface to TIER_A/B/C');
    console.error('   if it meets the list\'s derivation rule, or correct the spelling. Known:');
    ALL.forEach(s => console.error('     ' + s.uri));
    process.exit(2);
  }
}

const COMBOS = arg('combos', 'light-en,dark-en,light-ar,dark-ar')
  .split(',').map(s => s.trim()).filter(Boolean)
  .map(name => {
    const [theme, lang] = name.split('-');
    return { name, theme, lang, dir: lang === 'ar' || lang === 'he' ? 'rtl' : 'ltr' };
  });

/* MEASURED, not chosen: the dark host sheet sets this on <body> and every operator screen that
   really renders dark reports it. Asserting it is what separates a dark capture from a light one
   wearing a dark label. */
const DARK_BODY_BG = 'rgb(34, 36, 44)';

const phpEnv = {
  ...process.env,
  APP_ENV: 'local',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: path.join(REPO, 'database/p2dev.sqlite'),
  CACHE_STORE: 'file',
};

function setState(combo) {
  if (SKIP_STATE) {
    return '(--skip-state: NOTHING WAS WRITTEN; this run is deliberately mislabelled)';
  }

  return execFileSync('php', [STATE_TOOL, '1', combo.theme, combo.dir, combo.lang, OPERATOR],
    { env: phpEnv, encoding: 'utf8' }).trim();
}

/* ------------------------------------------------------------------------------------------------
 * The in-page walk. The compositing and WCAG parts are Phase 2.5's
 * (docs/development/phase-2.5/tools/census-low-contrast-text.cjs), reused verbatim in substance so
 * that a number measured here is the same KIND of number as one measured there. What is added is
 * the control census: the defect this slice exists for is a BUTTON, and a button whose label is an
 * icon carries no text node at all, so a text-node walk alone cannot see it.
 * ---------------------------------------------------------------------------------------------- */
/*
 * ---------------------------------------------------------------------------------------
 *  SETTLE: WAIT UNTIL THE MEASURABLE POPULATION STOPS MOVING, AND REFUSE THE CELL IF IT
 *  NEVER DOES. THIS REPLACES TWO FIXED `waitForTimeout` SLEEPS.
 * ---------------------------------------------------------------------------------------
 *
 * WHY, MEASURED. `/setting` reported `control-fail=0/15 .ss-btn--primary=2` twice and
 * `0/13 .ss-btn--primary=1` on the third run OF THE SAME ENGINE. A two-engine diff had
 * first offered the comfortable explanation -- Playwright's Chromium against system Chrome
 * disagreed on exactly that one cell of 148 -- and it was wrong: the page is
 * non-deterministic, not the browser. `resources/views/setting/index.blade.php` carries
 * EIGHT `ajax`/`.load(`/`setTimeout` sites, the navigation waits `domcontentloaded`, which
 * waits for no ajax at all, and the old code then slept a flat 900 ms.
 *
 * THE FAILURE MODE IS WORSE THAN A FLAKY FAILURE, which is why this is fixed before any
 * gate is wired. The VERDICT was stable -- every run reported 0 findings -- while the
 * COVERAGE swung by two controls. So a run could examine less and still print PASS: not
 * "passed having measured nothing" but PASSED HAVING MEASURED LESS, UNDETECTABLY. A flaky
 * failure gets investigated; this gets filed as green.
 *
 * A LONGER SLEEP IS NOT THE FIX. It makes the symptom rarer and the measurement no sounder
 * -- the same shape as subtracting a constant for the debug bar instead of turning
 * `APP_DEBUG` off. So the wait is on EVIDENCE: poll a signature of the population `SCAN`
 * will walk, and proceed only once it has been IDENTICAL `SETTLE_STABLE_READS` times in a
 * row.
 *
 * THE SIGNATURE IS A FAITHFUL SUPERSET OF WHAT `SCAN` COUNTS, not a guess at it. `SCAN`
 * iterates `root.querySelectorAll('*')` and takes `.btn-primary`, `.ss-btn--primary` and
 * `.ss-btn` straight off selectors, so if the element count, those three counts and the
 * visible text length are all still, the set `SCAN` examines is still too.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FLOOR, AND WHY IT IS HERE DESPITE CHANGING NO READING
 * -------------------------------------------------------------------------------------------------
 *
 * `STABILITY IS NOT COMPLETION. A QUIESCENCE TEST WITH NO FLOOR MEASURES THE QUIET BEFORE THE
 * WORK.` That sentence is the premium lane's, from hitting the same race in
 * `measure-merchant-admin-sweep.cjs`, and it is the one correction this settler needed. Their
 * surface was worse than `/setting`: `/customer` read 16, 37, 16 controls across three identical
 * runs -- two of three measured an EMPTY GRID, the 21 missing controls being the ajax table's
 * whole payload. In a before/after inventory that reports a 21-control capability loss that does
 * not exist.
 *
 * AND THEIR FIRST REPAIR WAS STRUCTURALLY THIS ONE -- "unchanged across two consecutive samples"
 * -- AND MADE THINGS WORSE: it took `/setting` from a stable 28 to a stable 25, because the
 * condition was satisfied before the ajax even started and returned sooner than the sleep it
 * replaced. A quiet window measured from the last change cannot distinguish "finished" from "not
 * begun".
 *
 * MEASURED HERE BEFORE ADDING IT, and the measurement is a NEGATIVE: with a 900 ms floor and
 * without it, `/setting`, `/users`, `/stores`, `/countries` and `/currency` read identically over
 * THREE samples each (30 runs), and the whole 148-cell list came back byte-identical. Cost is
 * within run-to-run variance on this container -- 295 s with the floor, 332 s without, 238 s for
 * the original fixed sleep.
 *
 * SO WHY KEEP IT. Because that negative is OBSERVATIONAL -- a property of what today's pages do,
 * not of the instrument -- and the mechanism is not covered without it. The four-sample
 * requirement is 600 ms of CONTINUOUS QUIET measured from the last change, so an ajax that STARTS
 * more than 600 ms after `domcontentloaded` completes the streak before it begins. That is exactly
 * the failure the premium lane measured, on `/setting`, which is on THIS harness's list and is the
 * same eight-ajax-site view. The floor is what makes "nothing has happened yet" and "nothing is
 * happening any more" different answers.
 *
 * NOT AN ENV FLAG. It was one while the measurement above was taken and is now a constant: a floor
 * somebody can switch off is a floor that will be switched off on the run that needed it.
 *
 * AND THE IN-FLIGHT-REQUEST ARM IS DELIBERATELY NOT COPIED. The premium lane's condition also
 * counts `xhr`/`fetch` in flight, and they report that arm INERT on all eight of their surfaces --
 * disabling it alone changes no reading -- keeping it only for an XHR slower than 750 ms. Adding
 * machinery here that its own authors measured as inert, on surfaces where this floor plus 600 ms
 * of quiet already spans the window, would read as load-bearing while asserting nothing. Recorded
 * as a known gap instead: an XHR that starts after 900 ms AND takes longer than the remaining
 * quiet window would still be missed, and the honest fix for that is their in-flight count, not a
 * bigger number here.
 *
 * AND IT REFUSES RATHER THAN GUESSING. If the signature is still moving at the deadline the
 * caller pushes a PREMISE FAILURE and does not measure the cell. A moving page measured
 * anyway is the thing this exists to prevent, so "measure it and hope" is not an option
 * here -- `premiseFailures` counts toward the exit code.
 */
const SETTLE_FLOOR_MS = 900;        /* see THE FLOOR below -- not optional, and not an env flag */
const SETTLE_POLL_MS = 150;
const SETTLE_STABLE_READS = 4;      /* 4 identical reads = 600 ms of quiet, cf. the old 900 ms */
const SETTLE_TIMEOUT_MS = 12000;

const makeSettler = (page) => async (rootSelector) => {
  const signature = () => page.evaluate((sel) => {
    const root = sel ? document.querySelector(sel) : document;
    if (!root) return 'no-root';
    const text = (root === document ? document.body : root);
    return [
      root.querySelectorAll('*').length,
      root.querySelectorAll('.btn-primary').length,
      root.querySelectorAll('.ss-btn--primary').length,
      root.querySelectorAll('.ss-btn').length,
      ((text && text.innerText) || '').replace(/\s+/g, ' ').trim().length,
    ].join('/');
  }, rootSelector);

  const floorUntil = Date.now() + SETTLE_FLOOR_MS;
  const deadline = Date.now() + SETTLE_TIMEOUT_MS;
  const seen = [];
  let last = null;
  let repeats = 0;

  while (Date.now() < deadline) {
    const now = await signature();
    seen.push(now);
    repeats = now === last ? repeats + 1 : 0;
    last = now;

    if (repeats >= SETTLE_STABLE_READS - 1 && Date.now() >= floorUntil) {
      return { settled: true, signature: now, polls: seen.length };
    }

    await page.waitForTimeout(SETTLE_POLL_MS);
  }

  return { settled: false, signature: last, polls: seen.length, tail: seen.slice(-6) };
};


const SCAN = (rootSelector) => {
  /* A Tier C fragment is scanned INSIDE ITS DIALOG, not across the whole document: the parent
     screen is still behind the backdrop, and scanning it too would file the parent's findings
     against the fragment and count every one of them twice. */
  const root = rootSelector ? document.querySelector(rootSelector) : document;
  if (!root) return { premise: { missingRoot: rootSelector }, findings: [], controls: [], counts: {} };
  const parse = s => (s.match(/[\d.]+/g) || []).map(Number);

  const paintedBg = (el) => {
    const L = [];
    for (let e = el; e; e = e.parentElement) {
      const c = parse(getComputedStyle(e).backgroundColor);
      if (c.length < 3) continue;
      const a = c[3] === undefined ? 1 : c[3];
      if (a <= 0) continue;
      L.push([c[0], c[1], c[2], a]);
      if (a >= 1) break;
    }
    if (!L.length) return [255, 255, 255];
    let out = L[L.length - 1][3] >= 1 ? L[L.length - 1].slice(0, 3) : [255, 255, 255];
    for (let i = L.length - 1; i >= 0; i--) {
      const [r, g, b, a] = L[i];
      if (a >= 1) { out = [r, g, b]; continue; }
      out = [r * a + out[0] * (1 - a), g * a + out[1] * (1 - a), b * a + out[2] * (1 - a)];
    }
    return out.map(Math.round);
  };

  const lum = c => {
    const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  };
  const ratio = (a, b) => {
    const x = lum(a), y = lum(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  };

  /* Clipped-away text is not on the screen, and a size check alone does not find it: a container
     can override the 1px while `clip: rect(0,0,0,0)` still paints nothing. Phase 2.5's note. */
  const clippedAway = cs => cs.clip === 'rect(0px, 0px, 0px, 0px)'
    || /inset\(\s*50%/.test(cs.clipPath || '')
    || (cs.clipPath || '') === 'circle(0px)';

  const signature = (el) => {
    const cls = (el.className || '').toString().trim().replace(/\s+/g, '.');
    return el.tagName.toLowerCase() + (cls ? '.' + cls.slice(0, 60) : '');
  };

  const visible = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) <= 0.05) return false;
    if (clippedAway(cs)) return false;
    if (el.closest('.visually-hidden, .sr-only, .ss-visually-hidden')) return false;

    /* THE DEBUGBAR IS NOT IN THE PRODUCT, AND IT MEASURES AS A FINDING.
       CLAUDE.md records it: with APP_DEBUG on, a contrast harness reads
       `span.phpdebugbar-badge` at 3.89:1 and files FOUR findings per theme that no operator can
       see -- eight per surface across the two themes. The control is APP_DEBUG=false, and every
       run recorded for this slice used it (`.env` APP_DEBUG=false plus DEBUGBAR_ENABLED=false,
       and `grep -c phpdebugbar` over a served page is 0). This exclusion is the SECOND line of
       defence, so that a run taken on a debug-on instance cannot quietly inflate the inventory.
       BY ANCESTOR, not by the element's own class: the badge is a descendant of the bar, and the
       bar's own panels carry neither class. Proved a no-op on this instance by re-running the
       complete 25-surface baseline with and without it: 24 findings in 2 groups, both times. */
    if (el.closest('.phpdebugbar, #phpdebugbar, .phpdebugbar-openhandler')) return false;

    return true;
  };

  const findings = [];
  const controls = [];
  const icons = [];

  for (const el of root.querySelectorAll('*')) {
    const cs = getComputedStyle(el);

    /* A BUTTON WITH A BARE TEXT LABEL QUALIFIES FOR BOTH WALKS, AND COUNTING IT TWICE INFLATES
       EVERY TOTAL BELOW IT. `<a class="btn btn-primary">Add Coupon</a>` has its own text node, so
       the text walk takes it, and it is interactive with a label, so the control walk takes it
       again -- the same pixel reported as two findings. The control walk is the better reading of
       a control (it is the one that survives an icon-only label), so the text walk yields it. */
    const isControlElement = (/^(button|a|input)$/i.test(el.tagName) || el.getAttribute('role') === 'button')
      && /(^|\s)(btn|ss-btn)(\s|-|$)/.test((el.className || '').toString());

    /* --- the text walk --- */
    const ownText = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
    if (ownText && !isControlElement && visible(el)) {
      const fg = parse(cs.color).slice(0, 3);
      if (fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        if (n < floor) {
          findings.push({
            kind: 'text',
            fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor,
            sig: signature(el),
            sample: el.textContent.trim().replace(/\s+/g, ' ').slice(0, 40),
          });
        }
      }
    }

    /* --- the control census ---
       A filled control's LABEL contrast is what the operator actually reads, and the text walk
       above can miss it: a `<button>` whose words live in a child element has no text node of its
       own, so the walk steps over the control and measures the child against the child's own
       background instead of against the fill.

       THE FILTER IS DELIBERATELY NARROW, AND IT WAS WIDER ON THE FIRST RUN. Matching anything
       whose class contains `btn` reported 141 "failing controls" across six surfaces in one
       combination -- and every one of them was either a CONTAINER (`div.btn-group.card-option`,
       `div.dataTable-botton`, the stores screen's `all-button-box` wrapper: `\bbtn\b` matches
       inside `btn-group` because the hyphen is a word boundary) or an ICON-ONLY control
       (`button.btn.p-0`), whose inherited `color` paints nothing because the glyph is a child
       with its own colour. Neither is a text-contrast finding. An icon's legibility is a
       different requirement (3:1, non-text) and is not what this slice measures, so counting it
       here would have inflated the inventory it is supposed to establish.

       So a control is: a real interactive ELEMENT (button / a / input / role=button), carrying a
       button class, WITH its own rendered text. `value` counts, because that is where an
       `<input type=submit>` keeps its label. */
    if (isControlElement && visible(el)) {
      const label = (
        el.tagName.toLowerCase() === 'input'
          ? (el.value || '')
          : (el.innerText || '')
      ).trim().replace(/\s+/g, ' ');

      const fg = parse(cs.color).slice(0, 3);

      if (label && fg.length === 3) {
        const bg = paintedBg(el);
        const size = parseFloat(cs.fontSize);
        const floor = (size >= 24 || (parseInt(cs.fontWeight, 10) >= 700 && size >= 18.66)) ? 3 : 4.5;
        const n = ratio(fg, bg);
        controls.push({
          sig: signature(el),
          fg: `rgb(${fg.join(',')})`, bg: `rgb(${bg.join(',')})`,
          ratio: Number(n.toFixed(2)), floor,
          label: label.slice(0, 40),
          pass: n >= floor,
        });
      }

      /* --- ICON-ONLY CONTROLS, AND THEY ARE THE COMMONEST SHAPE ON THIS SURFACE ---
         A control whose whole content is `<i class="ti ti-plus">` has no text node and no
         innerText, so BOTH walks above step over it -- and on the operator's screens that is
         what most primary actions are: Add Coupon, Add Currency, Sub Domain, List View, Add New
         User are all a glyph in a filled pill. The glyph inherits the button's `color`, so it is
         painted in exactly the ink the two walks above would have measured, against exactly the
         same fill. Omitting it would have let the named defect hide on the screens where it is
         most visible.
         THE FLOOR IS 3:1, NOT 4.5:1 -- WCAG 2.1 1.4.11 non-text contrast, which is the right
         requirement for a glyph and is a WEAKER test than the one applied to labels. It is not a
         relaxation chosen to make a number pass: 2.58:1 fails it too. */
      if (!label && fg.length === 3) {
        const glyph = el.querySelector('i[class], svg, span[class*="icon"]');
        if (glyph) {
          const gcs = getComputedStyle(glyph);
          const gfg = parse(gcs.color).slice(0, 3);
          const use = gfg.length === 3 ? gfg : fg;
          const bg = paintedBg(el);
          const n = ratio(use, bg);
          icons.push({
            sig: signature(el),
            fg: `rgb(${use.join(',')})`, bg: `rgb(${bg.join(',')})`,
            ratio: Number(n.toFixed(2)), floor: 3,
            label: (el.getAttribute('aria-label') || el.getAttribute('title')
              || el.getAttribute('data-bs-original-title') || '(unnamed)').trim().slice(0, 40),
            pass: n >= 3,
          });
        }
      }
    }
  }

  const cs = getComputedStyle(document.body);
  const mainStyle = document.getElementById('main-style-link');

  return {
    premise: {
      dataSsTheme: document.documentElement.getAttribute('data-ss-theme'),
      htmlDir: document.documentElement.getAttribute('dir'),
      htmlLang: document.documentElement.getAttribute('lang'),
      bodyBg: cs.backgroundColor,
      mainStyleHref: mainStyle ? (mainStyle.getAttribute('href') || '') : null,
    },
    findings,
    controls,
    icons,
    counts: {
      btnPrimary: root.querySelectorAll('.btn-primary').length,
      ssBtnPrimary: root.querySelectorAll('.ss-btn--primary').length,
      ssBtn: root.querySelectorAll('.ss-btn').length,
    },
  };
};

/* ---------------------------------------------------------------------------------------------- */


if (require.main === module) {
(async () => {
  if (OUT) fs.mkdirSync(OUT, { recursive: true });

  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const rows = [];
  const premiseFailures = [];
  const reachFailures = [];
  const shots = [];
  const offOriginTallies = [];

  for (const combo of COMBOS) {
    const written = setState(combo);
    console.log(`\n=== ${combo.name}  (theme=${combo.theme} dir=${combo.dir} lang=${combo.lang}) ===`);
    console.log(`    state: ${written}`);

    /* A FRESH CONTEXT PER COMBINATION. `users.language` drives the admin layout's direction, and a
       session that logged in before the write keeps the old chrome until something reloads it;
       logging in again after the write removes that whole class of doubt. */
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });

    /* NO EGRESS. Everything this harness measures is served by the dev instance; a request to any
       other host is either a font/CDN reference that would make the run depend on the network, or
       a telemetry call. Both are refused here rather than relied on to fail.
       MEASURED on this instance before this block existed: zero off-origin requests on all 25
       surfaces, which is why adding it is a no-op on the numbers -- `blockedOffOrigin` below
       prints the count so a future reader can see whether that is still true rather than assume
       it. If it ever becomes non-zero, the aborted resource may change font metrics and therefore
       the large-text floor, and the baseline must be retaken. */
    const blockedOffOrigin = new Map();
    const baseOrigin = new URL(BASE).origin;
    await ctx.route('**/*', (route) => {
      let origin = null;
      try { origin = new URL(route.request().url()).origin; } catch (e) { origin = null; }
      if (origin && origin !== baseOrigin) {
        blockedOffOrigin.set(origin, (blockedOffOrigin.get(origin) || 0) + 1);
        return route.abort();
      }
      return route.continue();
    });
    offOriginTallies.push([combo.name, blockedOffOrigin]);

    const page = await ctx.newPage();
    await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', OPERATOR);
    await page.fill('input[name="password"]', OPERATOR_PASSWORD);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }).catch(() => null),
      page.click('button[type="submit"]'),
    ]);

    const settle = makeSettler(page);

    for (const surface of SURFACES) {
      const want = surface.uri;
      const navTo = surface.tier === 'C' ? surface.parent : want;
      let resp = null;
      try {
        resp = await page.goto(BASE + navTo, { waitUntil: 'domcontentloaded', timeout: 30000 });
      } catch (e) {
        reachFailures.push(`${combo.name} ${want}: navigation threw -- ${e.message.slice(0, 80)}`);
        continue;
      }
      const status = resp ? resp.status() : 0;
      const finalPath = new URL(page.url()).pathname;

      if (status !== 200) {
        reachFailures.push(`${combo.name} ${want}: HTTP ${status}`);
        console.log(`  ${want.padEnd(36)} HTTP ${status}  -- NOT MEASURED`);
        continue;
      }
      if (finalPath !== navTo) {
        /* redirect()->back(): 200, a whole page, and it is the PREVIOUS screen. */
        reachFailures.push(`${combo.name} ${want}: HTTP 200 but final URL ${finalPath} `
          + `-- redirect()->back(); the page measured is not the page requested`);
        console.log(`  ${want.padEnd(36)} 200 -> ${finalPath}  -- NOT MEASURED (back())`);
        continue;
      }

      {
        const st = await settle(null);

        if (!st.settled) {
          premiseFailures.push(`${combo.name} ${want}: the page never stopped changing -- `
            + `${st.polls} polls over ${SETTLE_TIMEOUT_MS}ms, last signatures `
            + `[${st.tail.join(' -> ')}]. Measuring a moving page records whatever happened to `
            + `have rendered, which is how this surface once reported 15 controls twice and 13 `
            + `on the third run. NOT MEASURED -- do not lengthen the wait to make this pass.`);
          console.log(`  ${want.padEnd(36)} UNSETTLED after ${st.polls} polls  -- NOT MEASURED`);
          continue;
        }
      }

      /* A Tier C fragment is opened where it really renders. The dialog must actually appear and
         actually carry the fragment's fields -- an empty `.modal-body` is the vacuous pass this
         repository has recorded four separate times, so its emptiness is a failure. */
      if (surface.tier === 'C') {
        const trigger = await page.$(surface.trigger);
        if (!trigger) {
          reachFailures.push(`${combo.name} ${want}: no trigger matching ${surface.trigger} on ${navTo}`);
          console.log(`  ${want.padEnd(36)} NO TRIGGER on ${navTo}  -- NOT MEASURED`);
          continue;
        }
        await trigger.click();
        const ok = await page.waitForFunction(() => {
          const m = document.querySelector('.modal.show .modal-body, .modal.show .modal-content');
          return !!m && (m.innerText || '').trim().length > 10 && m.querySelectorAll('input,select,textarea,button').length > 0;
        }, null, { timeout: 15000 }).then(() => true).catch(() => false);
        if (!ok) {
          reachFailures.push(`${combo.name} ${want}: dialog did not open with content from ${surface.trigger}`);
          console.log(`  ${want.padEnd(36)} DIALOG EMPTY/ABSENT  -- NOT MEASURED`);
          continue;
        }
        /* THE DIALOG SETTLES TOO, and on its own root. `waitForFunction` above proves the
           modal OPENED with content; it does not prove the content stopped arriving, and a
           modal is the likeliest place for a late ajax field. */
        const stModal = await settle('.modal.show .modal-content');

        if (!stModal.settled) {
          premiseFailures.push(`${combo.name} ${want}: the dialog never stopped changing -- `
            + `${stModal.polls} polls, last signatures [${stModal.tail.join(' -> ')}]. NOT MEASURED.`);
          console.log(`  ${want.padEnd(36)} DIALOG UNSETTLED  -- NOT MEASURED`);
          continue;
        }
      }

      const r = await page.evaluate(SCAN, surface.tier === 'C' ? '.modal.show .modal-content' : null);

      /* --- the premise, asserted, never assumed --- */
      const wantDark = combo.theme === 'dark';
      const p = r.premise;
      const problems = [];
      if (wantDark) {
        if (p.dataSsTheme !== 'dark') problems.push(`data-ss-theme=${JSON.stringify(p.dataSsTheme)} expected "dark"`);
        if (p.bodyBg !== DARK_BODY_BG) problems.push(`body background ${p.bodyBg} expected ${DARK_BODY_BG}`);
        if (!/style-dark\.css/.test(p.mainStyleHref || '')) problems.push(`main stylesheet ${p.mainStyleHref} is not a dark sheet`);
      } else {
        if (p.dataSsTheme === 'dark') problems.push('data-ss-theme="dark" on a LIGHT pass');
        if (p.bodyBg === DARK_BODY_BG) problems.push(`body background ${p.bodyBg} is the DARK value on a LIGHT pass`);
        if (/style-dark\.css/.test(p.mainStyleHref || '')) problems.push(`main stylesheet ${p.mainStyleHref} is a dark sheet on a LIGHT pass`);
      }
      if ((p.htmlDir || 'ltr') !== combo.dir) problems.push(`dir=${JSON.stringify(p.htmlDir)} expected ${combo.dir}`);
      if (p.htmlLang !== combo.lang) problems.push(`lang=${JSON.stringify(p.htmlLang)} expected ${combo.lang}`);

      if (problems.length) {
        premiseFailures.push(`${combo.name} ${want}: ${problems.join('; ')}`);
        console.log(`  ${want.padEnd(36)} PREMISE FAILED -- ${problems.join('; ')}`);
        continue;
      }

      const failingControls = r.controls.filter(c => !c.pass);
      const failingIcons = (r.icons || []).filter(c => !c.pass);
      rows.push({ combo: combo.name, surface, premise: p, ...r, failingControls, failingIcons });

      console.log(`  ${want.padEnd(36)} theme=${p.dataSsTheme || 'light'} bg=${p.bodyBg} dir=${p.htmlDir} `
        + `| text-fail=${r.findings.length} control-fail=${failingControls.length}/${r.controls.length} `
        + `icon-fail=${failingIcons.length}/${(r.icons || []).length} `
        + `| .btn-primary=${r.counts.btnPrimary} .ss-btn--primary=${r.counts.ssBtnPrimary}`);

      for (const f of r.findings.slice(0, 6)) {
        console.log(`        TEXT  ${f.ratio}:1 (needs ${f.floor})  ${f.fg} on ${f.bg}  ${f.sig}  "${f.sample}"`);
      }
      if (r.findings.length > 6) console.log(`        ... and ${r.findings.length - 6} more text findings`);
      for (const c of failingControls.slice(0, 6)) {
        console.log(`        CTRL  ${c.ratio}:1 (needs ${c.floor})  ${c.fg} on ${c.bg}  ${c.sig}  "${c.label}"`);
      }
      if (failingControls.length > 6) console.log(`        ... and ${failingControls.length - 6} more control findings`);
      for (const c of failingIcons.slice(0, 6)) {
        console.log(`        ICON  ${c.ratio}:1 (needs ${c.floor})  ${c.fg} on ${c.bg}  ${c.sig}  "${c.label}"`);
      }
      if (failingIcons.length > 6) console.log(`        ... and ${failingIcons.length - 6} more icon findings`);

      if (SHOTS && OUT) {
        const safe = want.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'root';
        const file = path.join(OUT, `${safe}__${combo.name}.png`);
        await page.screenshot({ path: file, fullPage: true });
        const sha = crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex').slice(0, 16);
        shots.push({ surface: want, combo: combo.name, file, sha });
      }
    }

    await ctx.close();
  }

  /* leave the fixture light/en, as every Phase 2.5 harness does, so the next run starts level */
  setState({ theme: 'light', dir: 'ltr', lang: 'en' });
  await browser.close();

  /* ---------------- the census ---------------- */
  console.log('\n\n================ GROUPED CENSUS (colour, background, theme) ================');
  const census = new Map();
  for (const row of rows) {
    const theme = row.combo.startsWith('dark') ? 'dark' : 'light';
    for (const f of [...row.findings,
                     ...row.failingControls.map(c => ({ ...c, kind: 'control', sample: c.label })),
                     ...row.failingIcons.map(c => ({ ...c, kind: 'icon', sample: c.label }))]) {
      const key = `${theme}|${f.kind || 'text'}|${f.fg}|${f.bg}`;
      if (!census.has(key)) census.set(key, { theme, kind: f.kind || 'text', fg: f.fg, bg: f.bg, ratio: f.ratio, floor: f.floor, n: 0, sigs: new Set(), surfaces: new Set(), samples: new Set() });
      const c = census.get(key);
      c.n++; c.sigs.add(f.sig); c.surfaces.add(row.surface.uri);
      if (c.samples.size < 4 && f.sample) c.samples.add(f.sample);
    }
  }
  const groups = [...census.values()].sort((a, b) => b.n - a.n);
  for (const g of groups) {
    console.log(`\n${g.theme.toUpperCase().padEnd(5)} ${g.kind.toUpperCase().padEnd(7)} ${g.fg} on ${g.bg}  ${g.ratio}:1 (needs ${g.floor})  x${g.n} on ${g.surfaces.size} surfaces`);
    console.log(`      surfaces: ${[...g.surfaces].join(' ')}`);
    console.log(`      selectors: ${[...g.sigs].slice(0, 6).join(' | ')}`);
    if (g.samples.size) console.log(`      e.g.: ${[...g.samples].map(s => '"' + s + '"').join(' ')}`);
  }

  /* ---------------- per-surface summary ---------------- */
  console.log('\n\n================ PER-SURFACE SUMMARY ================');
  const bySurface = new Map();
  for (const row of rows) {
    if (!bySurface.has(row.surface.uri)) bySurface.set(row.surface.uri, { tier: row.surface.tier, view: row.surface.view, combos: {} });
    bySurface.get(row.surface.uri).combos[row.combo] = {
      text: row.findings.length, ctrl: row.failingControls.length, controls: row.controls.length,
      icon: row.failingIcons.length, icons: row.icons.length,
      btnPrimary: row.counts.btnPrimary, ssBtnPrimary: row.counts.ssBtnPrimary,
    };
  }
  const header = ['surface (t=text c=control-label i=icon)', ...COMBOS.map(c => c.name)];
  console.log(header.map((h, i) => i === 0 ? h.padEnd(36) : h.padEnd(15)).join(''));
  let grand = 0;
  for (const [uri, info] of bySurface) {
    const cells = COMBOS.map(c => {
      const v = info.combos[c.name];
      if (!v) return 'n/m'.padEnd(15);
      grand += v.text + v.ctrl + v.icon;
      return `${v.text}t/${v.ctrl}c/${v.icon}i`.padEnd(15);
    });
    console.log(`${(info.tier + ' ' + uri).padEnd(36)}${cells.join('')}`);
  }

  if (shots.length) {
    console.log('\n================ CAPTURES (sha256 prefix -- four must differ) ================');
    for (const s of shots) console.log(`  ${s.sha}  ${s.combo.padEnd(10)} ${s.surface}`);
    const byS = new Map();
    for (const s of shots) { if (!byS.has(s.surface)) byS.set(s.surface, new Set()); byS.get(s.surface).add(s.sha); }
    for (const [uri, set] of byS) {
      if (set.size < Math.min(COMBOS.length, shots.filter(s => s.surface === uri).length)) {
        console.log(`  !! ${uri}: only ${set.size} distinct captures -- identical renders are a harness fault, not a finding`);
      }
    }
  }

  console.log('\n================ RESULT ================');
  console.log(`surfaces requested      ${SURFACES.length}`);
  console.log(`combinations            ${COMBOS.length} (${COMBOS.map(c => c.name).join(', ')})`);
  console.log(`measured (surface x combo) ${rows.length} of ${SURFACES.length * COMBOS.length}`);
  console.log(`premise failures        ${premiseFailures.length}`);
  premiseFailures.forEach(f => console.log(`   ! ${f}`));
  console.log(`unreachable             ${reachFailures.length}`);
  reachFailures.forEach(f => console.log(`   ! ${f}`));
  console.log(`contrast findings       ${grand} in ${groups.length} groups`);

  const offOriginTotal = offOriginTallies.reduce((n, [, m]) => n + [...m.values()].reduce((a, b) => a + b, 0), 0);
  console.log(`off-origin requests aborted ${offOriginTotal}`);
  if (offOriginTotal) {
    for (const [combo, m] of offOriginTallies) {
      for (const [origin, n] of m) console.log(`   ! ${combo} ${origin} x${n} -- ABORTED; a measurement that depended on it is not safe`);
    }
  }

  /*
   * ---------------------------------------------------------------------------------------------
   *  THE VACUITY PREMISE: EVERY CELL WAS MEASURED, OR THIS RUN IS NOT EVIDENCE.
   * ---------------------------------------------------------------------------------------------
   *
   * THIS CLOSES TWO HOLES, ONE OF WHICH THIS HARNESS HAS ALREADY FALLEN INTO.
   *
   *   1. `--surfaces /platform/stores` against a list that did not carry it filtered to the EMPTY
   *      SET, and this harness printed `surfaces requested 0`, `measured 0 of 0`,
   *      `contrast findings 0` and then PASS, exit 0 -- measured, 2026-12-01. An unknown
   *      `--surfaces` name now exits 2, which closes the empty-FILTER half; it does not close the
   *      empty-RESULT half, because every assertion below is still trivially satisfied by a run
   *      that measured nothing for any other reason.
   *
   *   2. `reachFailures` WAS NOT IN `bad`. A surface that stopped being reachable -- an HTTP
   *      status, or `redirect()->back()` landing on the previous screen -- printed `! ...` under
   *      `unreachable` and the run still exited 0. So the one failure mode this harness documents
   *      most carefully, measuring the wrong page, could be reported and passed in the same breath.
   *
   * ONE ASSERTION COVERS BOTH, AND EVERY FUTURE `continue` IN THE LOOP ABOVE: the number of
   * measured cells must equal surfaces x combinations. Any path that skips a cell -- unreachable,
   * unsettled, no trigger, empty dialog, or something nobody has thought of yet -- now fails the
   * run instead of shrinking the evidence silently. It is the same rule as
   * `mutate.py`'s "the filter matched NO TEST, so this run proves nothing", and the same rule the
   * capture gate states as "checked nothing is never a pass".
   *
   * DELIBERATELY NOT A FLOOR. A `>=` would let a surface drop out quietly; the count is exact, and
   * a surface that genuinely must not be measured belongs OFF the list with its reason, where
   * `OperatorContrastSurfaceCensusTest`'s declared sets can be read.
   */
  const expectedCells = SURFACES.length * COMBOS.length;
  const vacuity = [];

  if (rows.length !== expectedCells) {
    vacuity.push(`measured ${rows.length} of ${expectedCells} cells. A run that did not measure `
      + `every surface in every combination is not evidence about the ones it skipped -- see the `
      + `unreachable and premise lines above for which, and do NOT narrow --surfaces to make this `
      + `pass.`);
  }

  if (expectedCells === 0) {
    vacuity.push('zero cells were requested, so every assertion in this run is vacuous.');
  }

  vacuity.forEach(v => console.log(`   ! VACUITY: ${v}`));

  const bad = premiseFailures.length + grand + reachFailures.length + vacuity.length;
  console.log(bad === 0
    ? '\nPASS'
    : `\nFAIL (${premiseFailures.length} premise, ${grand} contrast, `
      + `${reachFailures.length} unreachable, ${vacuity.length} vacuity)`);
  process.exit(bad === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(2); });
}

/*
 * RUN ONLY WHEN RUN, so the settler can be required and driven by
 * `verify-contrast-harness-settles.cjs` without launching a browser or touching a dev server.
 */
module.exports = { makeSettler };
