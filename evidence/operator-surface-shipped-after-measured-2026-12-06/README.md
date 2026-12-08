# Which operator screens shipped after the last run that measured them — 2026-12-06

A targeting pass, not an audit. The question is **not** "what does a row say is missing" but
**"which operator screens changed after the last contrast run that measured them"**, because a row
records what somebody asked about, and nobody asks about a screen that shipped *after* the evidence.

`SUPPORT-004` is why the question exists: its operator queue shipped 2026-12-05, the 2026-12-01
control-views run covered `feature-control` and `maintenance` only, and **no bullet in either
SUPPORT row said so**. Both halves were individually correct, so no census could see it.

## Method

* surfaces: every entry in `tests/Support/bin/measure-superadmin-premium-live.cjs`'s list (34 views
  plus the vendored Lynomia entry).
* *last measured*: the most recent evidence directory in which the surface appears **as a result** —
  a result-table row, a `surface theme=…` line, or a measured cell in a `measurements.json`.
  Appearing only in prose does **not** count, which is the distinction that keeps
  `/platform/support-access` honest: it was added to the harness list on 2026-12-01 and named in
  that run's README, and **not measured by it** (`--surfaces /platform/stores,/platform/stores/1`).
* *view changed*: `git log -1 --date=short` on the view the harness names.
* a surface is named when it was never measured, or when its view changed afterwards.

**The recogniser was wrong on its first pass and the correction is worth recording.** It accepted
only two result shapes and read `/platform/feature-control` and `/platform/maintenance` as NEVER
MEASURED, because `evidence/control-views-contrast-2026-12-01/` stores cells in
`measurements.json` rather than in a Markdown table. That is CLAUDE.md's dangerous-spellings
failure arriving in the instrument built to avoid it: a list of recognised result shapes is always
short by the one nobody thought of.

## What it named

**Never measured (4):** `/platform/support-access`, `/platform/incidents/1`,
`/platform/release-notes`, `/platform/decisions`.

**Shipped after its measurement (9):** `/platform/stores/1`, `/platform/feature-control`,
`/platform/maintenance`, `/platform/verification`, `/platform/incidents`, `/dashboard`,
`/plan/create`, `/plan/1/edit`, `/setting`.

**Not on the list at all (1):** `/platform/operator-access` — `IAM-001`'s screen, shipped
2026-12-06 by the slice that then built this instrument. The harness's own 2026-12-01 note records
five surfaces accumulating unmeasured, and four before that, and stops at naming the cause because
a `.cjs` needing a browser cannot be a PHPUnit ratchet. **The missing direction can be**: comparing
the list with the booted route table needs no browser.
`OperatorContrastSurfacesStayMeasuredTest::test_every_operator_page_route_is_on_the_harnesss_surface_list`
now does it, with the action and export GETs declared not-a-page each with a reason. Its first run
named this screen.

## The measurements

All fourteen, four combinations each, `APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`, docroot confirmed
through `/proc/<pid>/cwd` on a port no other worktree was using before any figure was read.

```
measured (surface x combo) 56 of 56
premise failures        0
unreachable             0
contrast findings       0 in 0 groups      <- after the one fix below
off-origin requests aborted 180            <- 9 per cell, the vendored chrome's CDN refs
                                              (leaflet, nprogress, pickadate); none paints text
PASS
```

### One live defect, fixed

`/platform/decisions` — never measured — failed **6 of 6 controls** in dark mode in both
languages: the `Open` link on every queued decision, `rgb(108,117,125)` on `rgb(38,43,51)`,
**3.03:1** against a 4.5 floor. That is the whole action column of an operator screen, illegible in
dark mode, on a surface no instrument had ever looked at.

The ink is Bootstrap's `btn-outline-secondary`, a fixed grey: legible on a light card, not on a dark
one — so a light-only reading calls the screen clean. Replaced with `.ss-btn--secondary`, whose
`var(--ss-fg)` flips with the theme and which is what `platform/feature_control.blade.php` uses on
the equivalent control, the surface that measured clean. `btn` and `btn-sm` are kept; only the pure
colour utility was replaced. Re-measured: 6 controls per cell, 0 failures, all four combinations.

Pinned by `OperatorContrastSurfacesStayMeasuredTest::test_the_decisions_queue_action_does_not_use_the_fixed_outline_ink`,
with comments stripped — the fix's own Blade comment names the utility while explaining its removal.

`PlanCouponScreenLegibilityTest` already pins `btn-outline-primary` at **3.07:1** for the same
reason.

### The generalisation in the sentence above was WRONG, and the narrower truth is more useful

I first wrote that `btn-outline-*` should be treated as a known-bad family on any dark operator
surface. Measured, that is false. **`btn-outline-primary` has carried a dark-mode override since an
earlier slice measured it failing** — `html[data-ss-theme="dark"] body .btn-outline-primary` in
`public/css/custom.css`, one of four selectors that arm names as *"the ones that measured failing,
not a sweep"* — and **`btn-outline-secondary` has no such arm**. That asymmetry, not the prefix, is
what distinguishes a screen that fails from one that does not.

Which also dissolves the lead below before anyone spends a slice on it: the three views still
carrying `btn-outline-primary` measure clean **with their controls really rendered** — 1 control on
`/platform/analytics`, 5 on `/stores`, **73** on `/modules/list`, 0 failing, four combinations each.
Not an absent element after all. The guess that it must be one was reasonable and wrong, and
checking cost one run.

And the right fix for `-secondary` is **not** to add it to that arm: the arm paints BRAND ink, which
is correct for a primary control and wrong for a neutral one. Per-site conversion to
`.ss-btn--secondary` is the fix, which is what both defects got. The asymmetry is pinned by
`OperatorContrastSurfacesStayMeasuredTest::test_premise_the_primary_outline_utility_has_a_dark_override_and_the_secondary_does_not`,
so if the override is ever removed the three clean readings stop being explained and somebody
re-measures instead of trusting them.

### A SECOND live defect, on the merchant's own billing screen, and it fails in LIGHT mode too

Censusing `btn-outline-secondary` across every view found three more carrying it. Two are
`SAAS-001`/`SAAS-002` merchant screens, which is this lane's own subject. Measured on
`subscription/index.blade.php`'s footer — *Change plan* and *Ask for a custom plan*, the two
controls a merchant uses to act on their own billing:

```
light  4.08:1  rgb(108,117,125) on rgb(238,239,241)      8 of 8 controls below the 4.5 floor
dark   3.36:1  rgb(108,117,125) on rgb(31,35,42)         both labels, both languages
after  16.88:1 light / 11.81:1 dark
```

**Worse than the operator instance for two reasons:** it is merchant-facing and on a billing
screen, and it fails in **light** mode as well, so it is not a dark-mode-only defect that a daytime
reading would excuse.

**WHY NO INSTRUMENT HAD SEEN IT — this is the finding, not the ratio.** `/subscription` needs the
`Manage Plan` permission; the dev fixture merchant did not hold it; and
`SubscriptionController::index()` answers a **redirect**. So anything pointed at `/subscription`
rendered `/dashboard` with HTTP 200 and reported it clean — and the dashboard carries four
`.ss-btn--secondary` controls of its own at 11.81:1, so the substituted reading looked like a
healthy measurement of a healthy screen. Only printing the FINAL URL exposed it. That is the same
`redirect()->back()` control the operator harness applies, needed one layer out: **a missing
PERMISSION substitutes a different page just as silently as a missing row substitutes an empty
state.** Granting the fixture merchant `Manage Plan` is what made the control exist to be measured —
the fixture WAS the slice, exactly as scoped.

`subscription/invoice.blade.php` is converted with it and deliberately **not** claimed as measured:
reaching it needs an issued `plan_invoices` row, and the operator-side read passes
`$issueMissing = false` so that no instrument creates a financial document as a side effect of
looking. The conversion is safe in both directions; the measurement for that surface stays owed.

The third site, `marketplace/pricing.blade.php`, is **untouched** -- and the reason given here
first ("marketplace is owner-deferred, so it is reported rather than fixed") was the WEAKER of the
two reasons and nearly the wrong one. See *The marketplace pricing control is owed, not clean*
below: the page is HTTP 500 for every caller, so the repair could not have been verified at all.

### The lead this file first recorded, now closed by measurement

It read: three views still carry `btn-outline-primary`, all three measured clean, *"the consistent
explanation is that the control is conditional and this fixture does not render it"*. **Measured on
2026-12-06: the controls render and they pass** — 1, 5 and 73 of them — because of the dark override
described above. The clean readings were about legible elements, not absent ones. Kept here because
a plausible explanation that turns out to be wrong is worth as much as the measurement that
replaced it: the instinct was the right one (the Store 360 `0/0` really was an absent-element
reading), applied to a case where it did not hold.

### Why controls, not only text

Both Store 360 screens report `0/0` controls — zero measured, not zero failing. `/platform/decisions`
reports `6/6` failing, and the difference is entirely whether the fixture renders the control. The
support-access run was given two invented grants pointed at a **second** operator so the viewer is
not the grantee and the approve/decline/revoke controls exist; without that it would have
photographed an empty queue and passed. Every zero in this file is a zero over something that
rendered.

### Falsification

A `#b9bcc2`-on-white span injected into `support_access_queue.blade.php` was reported at **1.9:1**
with an overall FAIL by the same harness, same surface, same combination; the same probe in
`store_360.blade.php` likewise. Both reverted with `view:clear` either side, per CLAUDE.md's
compiled-Blade mtime trap. The zeros are the screens being legible, not the harness seeing nothing.

No fixture data is real: every row seeded for this pass is invented, per the brief.

## The marketplace pricing control is owed, not clean (added 2026-12-06, after the ruling)

The ruling on this view was *measure first, then act*: is the screen **routed and rendering**
today? If a visitor or a merchant can reach it, a contrast repair is a defect repair and not a
build; if it is unreachable, leave it and record the measurement.

**It is routed and it does not render.** Measured, in this order:

1. `routes/web.php` declares `Route::get('pricing', [HomeController::class, 'Pricing'])`, name
   `apps.pricing`, with **no `auth` middleware** -- so a visitor can reach the handler.
2. `HomeController::Pricing()` redirects an authenticated caller away (`admin` to `plans`,
   anyone else to `dashboard`), so the view is a **guest-only** surface; for a guest it renders
   the `LandingPage` module's own pricing layout when that module is active, and
   `marketplace.pricing` otherwise.
3. A guest `GET /pricing` against a dev fixture (`APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`,
   docroot confirmed through `/proc/<pid>/cwd`) answered **HTTP 500**, the generic error page.
4. The framework log named the cause:
   `Route [guest.module.selection] not defined. (View: resources/views/marketplace/pricing.blade.php)`.
5. That route name is declared by **no route file in this repository**. The only other reference to
   it anywhere outside tests and this evidence is the `LandingPage` module's copy of the same view.

So the answer is a third one the ruling's two branches do not name: **reachable, and painting no
pixels for anybody.** A contrast repair there is unverifiable by construction -- the harness can
never land on the page -- and the only way to verify it would be to make the page render.

**That is precisely what must not be done here.** This is already registered as `GAP-480`, whose
remediation carries an explicit precondition: `GET /pricing` is the one public route that reaches a
measured cross-tenant settings disclosure (`getAdminAllSetting()`'s last branch, the lowest-id
merchant's rows, no `store_id` predicate), and making the page render converts a **latent**
disclosure into a live one on a public marketing page. The ordering -- helper branch first, dead
route second -- is owner-held, and `Sec26NoPrincipalSettingsBagTest` pins both halves so the
precondition is enforced rather than remembered.

The outcome recorded on the row, and the honest state of the control:

- the view stays **unconverted**, deliberately;
- its one `btn-outline-secondary` control's ratio is **owed, not clean** -- it has never been
  measured, and a sweep that reports "no failures on marketplace pricing" is reporting an
  unreachable page, which is the *empty state* member of the substitution family this lane
  recorded today;
- the debt belongs to `GAP-480`, not to a UI row, because the thing blocking the measurement is
  the dead route and the disclosure behind it.

This run adds one fact `GAP-480` did not have: the 500 was previously established under test, with
`withoutExceptionHandling()`, and its production half was *reasoned* from `module_is_active()`
resolving its principal through `Auth::check()` (so an anonymous visitor never takes the
`LandingPage` branch). It is now **confirmed by execution through the HTTP stack**, with exception
handling on and debug off -- the same 500 a real visitor would get.

**No new pin was added for this, on purpose.** The natural ratchet -- *"the day the route is
defined, say that the legibility is owed"* -- already exists:
`Sec26NoPrincipalSettingsBagTest` asserted both that `guest.module.selection` was undefined and
that the view still called it, so it went red the day either changed. **UPDATE 2026-12-07:** GAP-480
is CLOSED (route-local fix) — the page now renders and that census method was renamed to
`test_the_public_pricing_page_renders_without_disclosing_a_merchants_settings`, which asserts the
page returns 200 and discloses no merchant's settings; the reader it sends to `GAP-480` finds the
closure written on that row. A second test asserting the same two facts would be a duplicated
figure with a different filename, which is the hazard this project records elsewhere, not a control.

## `KYC-001` (c) was not an unclaimed residual — it is another lane's live work (2026-12-06)

This lane proposed `KYC-001` (c) — *the end-to-end KYC path has never run with a real document* — as
the only engineering-closable residual in its families, and the proposal was accepted. **Measured
before starting, and it is overtaken.** The measurements, in the order taken:

1. The brief named two premises to rebase for and one component to drive: `KycAccess::permitsReviewOf()`,
   `kyc.queue` in `OperatorCapabilityMap::OPERATOR_SURFACE`, and the money gate
   `KycWithdrawalRestriction`.
2. **This worktree has none of the three.** `KycAccess` exposes `permitsOwnDocuments`,
   `permitsReview`, `permitsAnyStore`, `ownStore`; no `KycWithdrawalRestriction` exists anywhere in
   `app/`; and `KycStanding`'s own docblock says in terms that *"nothing in the product depends on a
   verification — no payment method, no plan"*.
3. **Neither does the branch the brief named to rebase onto.** `claude/affectionate-mendel-298yrd`
   at `11da53905` carries a `KycAccess` whose public API is identical to this one's, and no
   `KycWithdrawalRestriction` in `app`, `routes` or `tests`.
4. **The work is on `origin/claude/p-i-trust`**, found by searching every remote branch for the
   predicate rather than by trusting or dismissing the brief. That branch has
   `permitsReview($user, $authority)`, `permitsReviewOf($user, $storeId, $authority)`,
   `reviewableAuthorities()`, `app/Services/Kyc/KycWithdrawalRestriction.php`,
   `StoreFinanceController` wired to it, and eight `tests/Feature/Kyc/` files including
   `WithdrawalIsRefusedAfterAVerificationLapsesTest`, `ApprovalCarriesAValidityPeriodTest`,
   `KycReviewerDelegationTest`, `DocumentsAreEncryptedAtRestTest` and
   `KycScreensRenderBilinguallyTest`.
5. **That branch's own `KYC-001` row records the residual as closed**: *"Validity periods, approvers
   and 'what a lapse costs' are all answered and built (`D-29` 2026-12-06) … no engineering limb of
   `J31` is open"*, with the struck sentence being the very one this worktree still carries. What is
   left there is the owner's alone — document kinds for the two empty authorities, which need a
   contracted provider and a known licence regime.

So building the journey here would duplicate live work on the same files and measure a tree nobody
ships. **Stopped, and reported.** It is the same refusal this lane made about grafting another
lane's files, arriving from the opposite direction: that time the stale tree was the one being
offered, this time it was **mine**.

**The part worth carrying.** The row this lane corrected an hour earlier — `KYC-001`'s four stale
dispatch fields — was corrected against *this* worktree, and the authoritative state of the row had
already moved on a branch not in it. The corrections remain true for the premises they state, and
nothing measured disagrees (the KYC lane's `KycDocumentKindsDecisionTest` asserts the same two
filled cells this container measured), but the right resolution on merge is **the KYC lane's text**,
and a precedence note now says so in the row itself. *A measurement of your own worktree is a
measurement of one tree, which is the merge-shaped form of the hazard CLAUDE.md records for a suite
spanning a merge.*

**Not attempted: merging the integration branch here.** It conflicts in **17 files**, three of them
cross-lane censuses (`RawQueryTenancyInventoryTest`, `UnescapedOutputCensusTest`,
`AnalyticsEloquentTenancyCensusTest`) plus both language files and `PlatformOperatorOnly`. Resolving
another lane's census by hand and then testing against the result is how a silent regression gets
blessed, so the merge was aborted rather than arbitrated. Nothing in this lane's work needed it: the
premise that *did* matter — who may review — was avoided instead, since a non-owning **platform
operator** is admitted by both versions of `KycAccess` and is the intersection of their premises.
