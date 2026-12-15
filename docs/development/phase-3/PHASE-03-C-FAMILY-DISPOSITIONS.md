# Phase 03 `03-C` Official Website — the four rows, separated

**Date:** 2026-12-01, with a second pass on `P03-C-02` dated 2026-12-03 (§2.4) · **Branch:**
`wk/store`, then `claude/w9-l4-front` · **Rows:** `P03-C-01`, `P03-C-02`, `P03-C-03`, `P03-C-05`

All four were previously handed back as *"escalated"*. That word was doing the work of **three
different answers**, which is why this file exists: a row blocked on a **decision**, a row blocked
on a **piece of content**, and a row blocked on **engineering** need three different things from
three different people, and only one of them was ever mine.

## The separation, in one table

| row | what actually blocks it | who unblocks it | state after this change |
|---|---|---|---|
| `P03-C-01` | a **decision** — approve or reject an architectural deviation already built and documented | **the owner** | unchanged; the question is below in §1, answerable yes/no |
| `P03-C-02` | **engineering** — and the row's TWO branches needed two different answers | **branch B done; see §2.4** | the landing page now links to the official site, so the island is reachable. **Branch A — should `/` *be* the official site — is still the owner's, as one switch** |
| `P03-C-03` | **content** — published contact details, approved legal text | **the owner** | unchanged. **No copy was written.** §3 lists exactly what is owed |
| `P03-C-05` | **engineering was already done** (2026-11-26); **three decisions** remain | **the owner** | unchanged; §4 states the three |

**So: one row is engineering and is now closed on the engineering half; three are waiting on the
owner, and §5 puts all of their questions in one place so they can be answered in one sitting.**

**Amended 2026-12-03 (§2.4):** `P03-C-02`'s engineering half was *not* closed by the first pass.
The pass made the owner's branch expressible and left the row's **other** branch — the link —
unbuilt, having read it as an operator action. That branch is now implemented and the island is
reachable; the owner's question is unchanged and unanswered.

---

## 1. `P03-C-01` — a decision, and the engineering it concerns is finished

**The question for the owner, in one sentence:** *the official site was built as seven first-party
Blade pages rather than as content inside the WorkDo LandingPage module — approve that, or require
it be rebuilt on LandingPage?*

**Why it is a decision and not engineering.** The direction was *"Build on the existing WorkDo
LandingPage foundation … do not create a second unrelated landing-page engine."* Measured against
that, the work splits:

- **Where it complies:** nothing was replaced or duplicated **as an engine**. There is no second
  block system, no second section builder, no second configurable-page mechanism. `/` is still the
  LandingPage module's.
- **Where it deviates:** the seven pages are first-party views served by a first-party controller
  and consume no LandingPage entity, setting or view.

`PHASE-03-M5-OFFICIAL-WEBSITE.md` §2 gives the measured reason (no PSR-4 entry for `Workdo\`, so
`class_exists` on a LandingPage entity is false until `loadAddons()` runs; and `landing-pages/{slug}`
stores HTML in a row that needs a production seeder). **The reasoning is sound and was recorded in
good faith — but it is engineering deciding a question the direction had already answered, and no
owner decision approving it exists.** That is the whole of the gap. There is nothing to build.

**Engineering's recommendation:** approve the deviation. Rebuilding seven tested pages as database
content would lose the git-diffable, testable property they were chosen for, and would reintroduce
the production-seeder dependency M5 §2 measured. **But this is a recommendation, not a decision, and
`CLAUDE.md` §4.1 is explicit that an engineering report deferring something is not an owner
decision.**

**Note the structural cause, which is `P03-M0-01`:** there is no Phase 03 decision register for such
a ruling to live in, so engineering calls and owner decisions are currently indistinguishable in the
record. That is why this row reads as undocumented rather than as decided.

---

## 2. `P03-C-02` — engineering, and the row was wrong about which engineering

This is the row the brief said *"reads like wiring rather than a decision"*. It is — but not the
wiring the row names. **Both halves of its `Next action` were measured before anything was built,
and both measurements changed the answer.**

### 2.1 The row's first option was a decision nobody could express

`HomeController::Landing()`'s anonymous branch was:

```php
if (display_landing == 'on')  ->  view('landing-page::layouts.landingpage')   // vendored
else                          ->  redirect('login')
```

**Two states, and neither of them is the official Store Syria site.** Turning the landing page off
did not reveal `/platform`; it sent every anonymous visitor to `/login`. `display_landing` is a
binary switch on the operator's Brand Settings screen (*"Enable Landing Page"*, super-admin only),
so the owner's question — *should the official site be the front door?* — **could not be answered in
the product at all. There was no value that meant "yes".**

A decision nobody can express is not a decision that is waiting; it is a decision that is
impossible. **That is the engineering gap, and it is not the same thing as the decision.**

**WHAT WAS BUILT, AND WHAT IT DELIBERATELY DOES NOT DO.** `platform_front_door` defaults to
`landing`; absent or `landing` is byte-for-byte the behaviour above. Only the exact string
`platform` opts in, so a typo or a stale row cannot move what every anonymous visitor sees. It is
independent of `display_landing`, because that flag answers a different question *and* governs the
login fallback — an operator who chose the official site should not have to disable something else
to get it. The operator chooses it on the same screen as the flag beside it, because **a setting
only a developer can write is not a decision the owner can take.**

**THE DECISION IS STILL THE OWNER'S AND NOTHING HAS MOVED.** `/` serves exactly what it served
before this change. What changed is that the answer "yes, the official site" is now a switch rather
than a code change.

### 2.2 The row's second option is an operator action, not engineering — a correction

The row's other option is *"the LandingPage content links to it"*, and it reads as though that needs
code. **It does not, and the module is vendored so it is not ours to edit anyway.** Measured in the
module's own source:

- the landing page's header nav comes from `OwnerMenuSetting`, a database entity the operator
  manages through `landing-page::landingpage.menubar.index`;
- `OwnerMenuController` creates items of type `page` **and of type `custom`**, where a custom item's
  `slug` is the operator's own `$request->url`;
- `layouts/landingpage.blade.php` renders a `page` item as `url('landing-pages/' . $slug)` —
  hard-coded to that prefix — but renders every **other** type as a bare `<a href="{{ $nav->slug }}">`.

**So an operator can add a nav link to `/platform` today, through the product, with no code change.**
The island is unlinked because nobody configured a link, not because a link cannot exist. The row's
*"nothing links to it"* is true as an observation and misleading as a diagnosis — it invited a code
change into vendored views that would have been both forbidden and unnecessary.

### 2.3 A separate finding about the front door, reported not fixed

`layouts/landingpage.blade.php` reads **28** settings keys and guards **12**. The other **16** are
bare subscripts, so **`/` answers HTTP 500 on any installation missing any one of them** —
`Undefined array key "favicon"`, then `"SIGNUP"`, and so on. The production seeder supplies them, so
a real install is fine; but the platform's front door is one missing settings row away from a 500,
and the failure is a white error page rather than a degraded one.

The sixteen: `SIGNUP`, `color`, `favicon`, `footer_text`, `home_banner`, `home_description`,
`home_offer_text`, `home_trusted_by`, `joinus_description`, `joinus_heading`, `joinus_status`,
`plan_description`, `plan_heading`, `site_description`, `site_logo`, `topbar_notification_msg`.

**Not fixed: it is vendored code** (`packages/workdo/`), which this project does not edit. Recorded
here because it is the front door, and because it is why `PlatformFrontDoorTest` has to seed sixteen
rows to assert a 200 — chasing them one 500 at a time is what the enumeration replaced.

### 2.4 THE DECISION, TAKEN: the second branch is implemented (2026-12-03)

**§2.2 above measured the module correctly and then drew the wrong conclusion from it, and this
section is the correction.** That an operator *can* add a `custom` nav item whose slug is
`/platform` is true, re-read in the module's source and unchanged. **It answers a different
question.** The row's gap is *"seven well-built, well-tested pages that **no visitor path
reaches**"* — a statement about what a visitor gets, not about what an operator could arrange. A
capability nobody has configured links to nothing, so after §2's change the island was still
unlinked on every installation, and `P03-D-01`'s only recorded gap — *"nothing outside
`resources/views/platform/` links to `/platform/docs`"* — was still true as well.

So the row stood with **neither** of its two branches realised: the first was a switch nobody had
flipped, the second a capability nobody had used.

**WHY THIS NEEDED NO OWNER DECISION, WHICH IS THE WHOLE REASON IT COULD BE TAKEN HERE.** The row
*names* both branches rather than asking an open question, and they are not equivalent in what they
cost:

| branch | what it changes | whose call |
|---|---|---|
| **A** — `/platform` becomes what `/` serves | **moves the front page of every installation.** `platform_front_door` is seeded nowhere, so flipping its default would replace the operator's configured landing page — 28 settings, a nav tree, a plan section — with no operator action, and would require deleting `test_the_default_is_unchanged_with_no_front_door_setting`, a check that exists precisely to record that nothing moved | **the owner's.** Already filed as question 2 in §5 and as group **A** in `PHASE-03-BLOCKED-DISPOSITIONS.md`. Unchanged by this section |
| **B** — the landing page links to it | **additive and reversible.** `/` serves byte-for-byte what it served before and gains a section with four links | **engineering's**, which is why it is done |

**B is implemented. A is untouched and remains the owner's single switch.** The two compose: if the
owner later answers A with *yes*, the link simply lives on a page that is no longer the front door,
and the official site is the front door instead. Nothing has to be undone either way.

**HOW IT REACHES A VENDORED PAGE WITHOUT EDITING ONE.**
`App\View\Composers\LandingPageOfficialSiteLink` pushes
`resources/views/platform/official_site_link.blade.php` into the `@stack('campaignsPage')` that
`landing-page::layouts.landingpage` already renders in its own content flow, registered by name in
`ViewServiceProvider` beside the two composers that already narrow vendored module views.
`packages/workdo/` is not edited. **This is the surface's native extension point rather than a
trick:** `Workdo\Campaigns\app\Providers\ViewComposer` reaches the same stack the same way from the
module's own provider, and stacks concatenate, so Campaigns' content is unaffected whether or not
that module is installed.

The layout offers exactly **two** host-usable extension points, measured in its own source — that
stack, and `@include('layouts.cookie_consent')`, which is a host view but is a cookie banner. A
verbatim override view under `resources/views/vendor/landing-page/` is the other host route in
principle (P1-SEC-75 uses it for two Helpdesk views) and is the wrong trade here: the layout is
**784 lines** and would duplicate §2.3's **sixteen unguarded settings subscripts** into first-party
code — each of them a 500 on a missing row — in order to add four anchors.

**THE ROUTE GUARD IS NOT DEFENSIVE NOISE.** The composer returns without pushing unless all four
route names resolve. `/` is the front door and §2.3 already records that it is one missing settings
row from a white error page; a composer that threw would add a second way to break it, for every
anonymous visitor at once. The worst case is now that the section is absent, which is the state
this change improves on rather than a new failure.

**WHAT THE SECTION'S STYLES HAD TO ANSWER, because none of it is cosmetic:**

- **The official site's own stylesheets are not loaded on the landing page** — `store-syria-ds.css`
  and `store-syria-platform.css` are linked by `platform.layout`, not by the vendored layout — so
  every `var(--ss-*)` would resolve to nothing. The component carries the design system's measured
  hex values scoped to its own custom properties, each with the contrast figure that was measured
  for it.
- **`style-dark.css` is loaded whenever `cust_darklayout` is on and sets
  `h1,h2,h3,h4,h5,h6,p,span { color: var(--bs-white) !important }` on bare elements.** The two
  colour declarations carry an `!important` to outrank it — a class selector plus `!important` beats
  a bare element selector plus `!important` — and a test asserts they still have it.
  **THIS BULLET SAID THE OVERRIDE ANSWERS THE 1.00:1 WHITE-ON-WHITE FAILURE, AND THE BROWSER RUN
  BELOW REFUTED THAT.** It does not, because the dark block redefines `--ss-ofs-surface` as well as
  the text tokens: the card darkens WITH the text, so the two cannot end up white on white.
  Measured both ways — with the flags removed, Chromium paints the heading and the lede at
  **14.23:1 each** in dark (that is `--bs-white` on the dark card) against **11.81:1** and
  **6.17:1** with them. All four readings clear 4.5, so the override is **not** the difference
  between pass and fail. What it really protects is the HIERARCHY: without it the vendored rule
  flattens the heading and the deliberately muted lede to one identical white, which no contrast
  gate can see — and is why the test asserts the declarations and not a ratio.
- **The landing page's direction comes from the `SITE_RTL` setting, not from the locale**, so an
  Arabic reader can meet either `dir` value. Logical properties only, asserted.
- **No selector styles a bare element**, which is the design system's standing rule and is what
  makes a block loaded inside somebody else's page safe. Asserted per selector.

**THE FOUR COMBINATIONS, AND WHAT KIND OF MEASUREMENT THIS IS.** The landing page's direction and
theme are two SETTINGS, not the reader's locale or OS: `SITE_RTL` chooses `style-rtl.css` over
`style.css`, and `cust_darklayout` adds `style-dark.css` and the `landing-dark` body class. So the
four combinations are `SITE_RTL` × `cust_darklayout`, and the section answers all four from one set
of bytes — logical properties for the two directions, the `.landing-dark` prefix for the two themes.

The figures below were first computed from the declared hex values. **THEY ARE NOW MEASURED IN
CHROMIUM ON THE FOUR RENDERED DOCUMENTS, and every one matched the computation to the hundredth** —
`tests/Support/bin/render-landing-front-door.php` produces the captures and
`tests/Support/bin/measure-landing-front-door-contrast.cjs` reads them: **4 captures, 200 text runs
enumerated, 24 inside `.ss-ofs`, 0 undecidable, 0 pages that would not settle, 0 findings below the
WCAG 1.4.3 floor**, with `APP_DEBUG=false` asserted on every capture before it was written. The
browser capture this section used to say was owed is therefore **discharged**:

| pair | light | dark | threshold |
|---|---|---|---|
| heading on card | 16.88:1 | 11.81:1 | 4.5 |
| lede on card | 6.42:1 | 6.17:1 | 4.5 |
| primary button label on its fill | 6.42:1 | 8.96:1 | 4.5 |
| primary button label, hover fill | 8.08:1 | 8.96:1 | 4.5 |
| quiet button label on card | 8.08:1 | 6.80:1 | 4.5 |
| quiet button BORDER on card | 3.38:1 | 3.68:1 | **3.0** (1.4.11) |

**WHICH ROWS THE BROWSER CONFIRMED, AND WHICH IT CANNOT.** Four of the six are text runs and were
read in Chromium in all four combinations, matching the computed figure exactly: heading
(16.88 / 11.81), lede (6.42 / 6.17), primary button label (6.42 / 8.96), quiet button label
(8.08 / 6.80). The other two are **still computed only, and the instrument is the reason, not an
omission**: the hover row needs a `:hover` state that a static capture does not carry, and the
border row is a NON-TEXT boundary under 1.4.11, which a text-node walk does not enumerate at all.
Saying so matters more than the figures — this project's record is that the dangerous reading is the
one presented as measured when its instrument could not see it.

Worst reading **6.17:1** against the 4.5 text threshold. **The last row is the one that was wrong
first and is worth keeping:** the quiet buttons originally took the card's decorative border
colour, 1.33:1 and 1.26:1 — fine for an edge and **not** fine for the boundary of a control that
WCAG 1.4.11 asks to be identifiable. They now take the design system's `--ss-border-strong`, whose
own comment already carried the dark figure. The card's own edge is still the decorative token and
is deliberately not held to 3:1.

**WHAT CHANGED, AND WHAT DID NOT.** `/` serves the same view, under the same conditions, with the
same two settings deciding it. No migration, no new table, no money or stock path, no public API
change, nothing in `packages/workdo/`, and no change to `platform_front_door`'s default.

**THE ROW'S STATUS IS NOT PROMOTED, and that is deliberate.** Its *Expected behaviour* reads *"a
visitor arriving at the platform's front door **sees** the official Store Syria site"* — which is
branch A, and branch A is the owner's. What closes here is the *Gap*: the pages are no longer
unreachable. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s row is updated to say exactly that and
keeps `PARTIALLY IMPLEMENTED`, so no per-phase figure moves and group **A** in
`PHASE-03-BLOCKED-DISPOSITIONS.md` is still correct: one owner decision remains, and it is the same
one.


---

## 3. `P03-C-03` — content, and none of it was written

**Nothing here is engineering and nothing here was invented.** The pages ship as honest placeholders:
contact links `contactus_url` where set and otherwise states that details are being confirmed; legal
gives five documents a stable address and says that none is published.

**What the owner owes, exactly:**

| | item | where it lands |
|---|---|---|
| 1 | published **contact details** — the four fields the contact page reserves | the contact page |
| 2 | approved text for **five legal documents** | the legal page's five stable addresses |

Both in **Arabic and English**. The owner's own standing restriction reserves *"unapproved changes
to legal or commercial policy"*, and `PHASE-03-M5-OFFICIAL-WEBSITE.md` §6 cites it as the reason the
copy is a placeholder — **a previously approved boundary, correctly applied.** It still applies here:
**an unwritten page that says so is worth more than a plausible one written by an engineer.**

What *is* delivered and tested, so the row is not read as emptier than it is: marketing, product
explanations, onboarding, and pricing read from the canonical `plans` table —
`PlatformSiteController::publishedPlans()` sorts in PHP because `price` is a string column, filters
on the inverted `is_disable` flag, handles `-1` as the unlimited sentinel, and **no price literal
appears in any view.** Bilingual assertions are written as *"English must be ABSENT"*.

---

## 4. `P03-C-05` — the engineering is already done; three decisions remain

**The row's original text is stale and its own header says so.** Advanced 2026-11-26: an
operator-only editor makes **51 fields** across the seven official-site pages editable without a
deploy, stored in the **existing** `settings` table with no migration. `PlatformContentEditorGateTest`
and `PlatformContentPublishingTest` are its evidence. The independent review of that change found a
live defect it made reachable — a storeless merchant could overwrite the published text through two
host settings routes — now closed and carried as `GAP-275`.

**So this row is not "no content management". It is "content management exists; three questions about
it are unanswered":**

1. Content now lives **outside git with no audit trail**. Accept that, or require one?
2. May the operator **delegate** editing to a non-operator?
3. Is an **audit trail required before the five legal documents land**? (This one interacts with
   `P03-C-03`: the legal text is the most consequential copy on the site, and it would be the first
   content published through a path with no history.)

**Engineering's recommendation on the third only:** yes, before the legal documents. The other two
are policy and engineering has no view worth recording.

---

## 5. Everything the owner is being asked, in one place

Six questions, each answerable yes/no or with one short choice. Nothing below needs engineering
first.

| # | row | question | if no answer comes |
|---|---|---|---|
| 1 | `C-01` | Approve the official site being first-party Blade pages rather than LandingPage content? | the row stays `PARTIALLY IMPLEMENTED` on a deviation nobody has ruled on |
| 2 | `C-02` | Should `/` serve the official Store Syria site? (It is now a switch — see §2.1.) | `/` keeps serving the vendored WorkDo landing page, **which since §2.4 links to the official site**, so the pages are reachable in one click either way. The question is only whether they are the front door |
| 3 | `C-03` | Supply published contact details, ar + en. | the contact page keeps saying details are being confirmed |
| 4 | `C-03` | Supply approved legal text for the five documents, ar + en. | five legal pages keep saying they are not published |
| 5 | `C-05` | Accept official-site content living outside git with no audit trail? May editing be delegated to a non-operator? | the editor ships with its capability unconfirmed |
| 6 | `C-05` | Require an audit trail before the legal documents land? | — |

**Questions 2 and 6 are the two where engineering has a recommendation and the owner has the
decision.** Questions 3 and 4 are the two where **engineering must not act**, and has not.

---

## 5A. FOUR OF THE SIX ARE DECIDED — 2026-12-06, under the standing lane authority

The December execution brief grants the lane *"full autonomous decision authority over product
behaviour, UX, navigation, interface design, Arabic/English terminology"* and instructs it not to
stop because an older document says *"owner decision required"*, but to decide, record it, and
continue. **Questions 1, 2, 5 and 6 are decided below. Questions 3 and 4 are NOT, and cannot be:
they are published contact details and approved legal text — owner content, and inventing either
would be fabricating a legal fact.**

### Q1 · `C-01` · The official site stays first-party Blade pages. **APPROVED.**

The direction prohibited *"a second unrelated landing-page **engine**"*, and §1 measures that no
engine was created: no second block system, no second section builder, no second configurable-page
mechanism, and `/` still belongs to the LandingPage module. The deviation is in where the **content**
lives, not in what the platform runs. Complying literally would reintroduce the production-seeder
dependency M5 §2 measured and lose the git-diffable, testable property the pages were chosen for —
so the compliant option is worse against the direction's own purpose, which was to avoid
duplication. Weighed on the brief's tie-break order: the approved feature is complete either way
(1), the merchant-visible result is identical (2), and maintainability favours pages that a diff can
review (7).

**What this does NOT approve:** anything that creates a second page-building mechanism. If the
official site later needs operator-composed layouts, that is the LandingPage module's job and this
decision does not license a parallel one.

### Q2 · `C-02` · `/` keeps serving the vendored landing page. The front door is an OPERATOR CHOICE, and it already is one. **DECIDED: the default does not move.**

§2.1 called branch A *"expressible and … the owner's"*. Re-measured on 2026-12-06, and the picture
is better than the row records: `platform_front_door` is **not a hidden setting**. It is a switch on
the operator's own `setting/brand_setting.blade.php`, written by `SettingController`, read by
`HomeController::Landing()`, and only the exact string `platform` opts in. So an operator who wants
the official site as their front door has a control in the product today, in both languages.

That leaves one question — should the DEFAULT move? **No.**

- Flipping it would replace **every existing installation's configured front page** with no operator
  action, on a deployment that never asked for it. That is the definition of a change the owner
  escalates.
- The owner's standing constraint on this exact family of decisions, recorded on `J112`/`J113`, is
  *"preserve existing shared URLs and use a backward-compatible URL strategy"*. A front-door default
  flip is the least backward-compatible move available on this surface.
- Since §2.4 the vendored landing page **links to** the official site, its features and pricing
  pages and the documentation centre in one click, in both languages. So the pages are reachable at
  the front door either way, and the only thing at stake is which document renders at `/`.

**The capability is therefore COMPLETE, and this row's remaining gap was a default, not a feature.**
Engineering owes nothing further on `C-02`.

### Q5 · `C-05` · Content outside git: **ACCEPTED.** Delegation to a non-operator: **REFUSED, and the distinction is the reason.**

Accepting the first half is the same call as Q1 one layer down: 51 fields in the existing `settings`
table, no migration, and an operator who can fix a headline without a deploy. The alternative —
copy that only a developer can change — is what `C-05` was opened to complain about.

**Refusing the second half is NOT symmetry with the documentation centre, and the difference is
worth stating because the two look alike.** Documentation review **is** delegable, and shipped that
way (`DocumentationEditorialAccess`, `documentation_reviewers`), because what it needs is an
*Arabic-language* skill the platform operator may not personally have — a capability question. The
official site's fields are the platform's **marketing claims, pricing narrative and legal text**:
commercial and legal policy, which `CLAUDE.md` §2 reserves to the owner. And a merchant mints their
own roles, so any permission name is substantially self-assignable — the reason the documentation
gate is a **conjunction** of a permission and an unforgeable delegation row. A delegated
official-site editor would put a change to the platform's own commercial policy behind a role a
tenant can create. **So it stays operator-only, by decision rather than by omission.**

### Q6 · `C-05` · An audit trail is **REQUIRED before the five legal documents land**, and not before.

Scoped deliberately, rather than answered yes or no for all 51 fields. The legal documents are the
only official-site content whose *historical* text can be materially contested — what a merchant
agreed to, on a date. A marketing headline has no such property, and an audit trail over all 51
fields would be a table and a write path built for content that mostly does not need it.

**So: the editor ships now without one, and the trail is a precondition for publishing the legal
fields.** That is a condition grounded in this decision, not a deferral — `CLAUDE.md` §4.1 is
explicit that an engineering report deferring something is not a decision, which is exactly why this
names the trigger (the legal text arriving, Q4) and the scope (the legal fields only) instead of
leaving the question open.

**Recorded so it cannot be lost:** `tests/Unit/Governance/Phase03OfficialSiteDecisionsStayRecordedTest`
asserts all four verdicts in both directions — that this section states each one, and that no
document still describes these four as awaiting an owner.

---

## 6. What this change touched

| file | why |
|---|---|
| `app/Http/Controllers/HomeController.php` | the front-door branch, default-preserving |
| `app/Http/Controllers/SettingController.php` | persist the choice, including the unchecked case |
| `resources/views/setting/brand_setting.blade.php` | the operator's switch, super-admin gated |
| `resources/lang/{en,ar}.json` | one new label, both locales |
| `tests/Feature/Platform/PlatformFrontDoorTest.php` | 7 cases, then 6 more in §2.4's pass — **13** |

Added by §2.4's pass (2026-12-03), all host-side:

| file | why |
|---|---|
| `app/View/Composers/LandingPageOfficialSiteLink.php` | pushes the link into the stack the vendored layout renders |
| `app/Providers/ViewServiceProvider.php` | registers that composer by name, beside the two already there |
| `resources/views/platform/official_site_link.blade.php` | the section itself, with its own scoped styles |
| `resources/lang/ar.json` | four new strings; the fifth key already had a translation |
| `tests/Support/bin/render-landing-front-door.php` | the four captures, every premise asserted before each is written |
| `tests/Support/bin/measure-landing-front-door-contrast.cjs` | the browser half; reads the captures in Chromium |
| `tests/Support/bin/measure-storefront-text-contrast-live.cjs` | **one added line**: `INSTRUMENT` is now exported |

**THE EXPORT IS THE WHOLE POINT OF THAT LAST ROW.** The compositing walk, the `.phpdebugbar`
exclusion by ancestor, the `rendered()` test, the undecidable reasons and the positive control are
`require`d from the storefront harness, not copied — so a change to the walk changes this
measurement too instead of leaving it on a quietly older instrument. `floorFor()` comes from the
same file, `contrast()`/`rgba()` from `check-storefront-keyboard-live.cjs` and `makeSettler()` from
`measure-superadmin-premium-live.cjs`, each for a named reason in the new harness's docblock. The
positive control was driven: **4 of 4 captures report a planted failure**, so a clean result from
this instrument means something. `StorefrontTextContrastFindingsTest`'s ratchet over that file
asserts four limbs are PRESENT; adding an export removes none, and it passes.

**No change to `/`'s behaviour by default, no migration, no new table, no money or stock path, no
public API change, and nothing in `packages/workdo/`.**

`PlatformFrontDoorTest` asserts, in both directions: the premise that the fixture is visible to the
handler's own reader; that the default is unchanged in both of `display_landing`'s states; that the
official site can be made the front door; that the choice is independent of `display_landing`; that
seven unrecognised values change nothing; that the operator can reach the choice; and that the
controller persists the off case. **Three mutations, all caught** — the branch disabled, the exact
match loosened to `!= 'landing'`, and the unchecked-switch default removed.

---

## 7. `P03-MP-01`'s two standing items — assessed, and neither is engineering waiting to be done

Not `03-C`, but assessed in the same pass because both were previously *"flagged and left"* with no
reason recorded. **Measured, they are one decision rather than two tasks, and building either today
would be worse than leaving it.**

### `hreflang` — NOT IMPLEMENTABLE as the site is addressed today

`hreflang` tells a crawler *"the Arabic version of this page is at that URL"*. It needs a **distinct
URL per language variant**. There is none:

- the locale is a **cookie and a session value** — `LanguageController::changeLanquageStore()` does
  `Cookie::queue('LANGUAGE', $lang)` and `Session::put(['LANGUAGE' => $lang])`, and writes no
  setting at all;
- **no storefront route and no platform route carries a locale segment.**

So `/platform/pricing` is the Arabic page *and* the English page, depending on a cookie. **There is
no alternate URL to point `hreflang` at**, and emitting tags whose `href` does not vary by language
is worse than omitting them — it tells a crawler two variants exist at one address.

It is also a crawling problem in its own right, independently of `hreflang`: **a crawler carries no
cookie, so it only ever sees the default language.** The Arabic site is, as addressed today, not
separately indexable at all.

**The question for the owner is therefore not "add hreflang" but "adopt per-locale URLs?"** — e.g.
`/ar/platform/pricing`, or a locale subdomain. That is an architecture decision with a migration
behind it (every internal link, every canonical, the sitemap, and `SetLocate`'s resolution order),
and `hreflang` falls out of it for free once taken. **Engineering offers no recommendation:** the
cost depends on a redirect strategy for existing links, which is a product call.

### `robots.txt` — EXISTS, and the row's claim is stale

`public/robots.txt` is present and reads:

```
User-agent: *
Disallow:
```

— i.e. allow everything. So *"no robots.txt"* is no longer true. What it does **not** carry is a
`Sitemap:` line, and **that cannot be fixed globally**: `StorefrontSitemapRoute::URI` is
`{storeSlug}/sitemap.xml`, so sitemaps are **per tenant**, and one root file cannot enumerate every
store's. A root `robots.txt` with one `Sitemap:` line would advertise one store's sitemap to the
whole platform.

The real options are a **per-store `{storeSlug}/robots.txt`** that references that store's own
sitemap, or leaving discovery to the merchant submitting their sitemap directly. **The first is a new
public route and it shares its premise with the locale question above** — if per-locale URLs are
adopted, a per-store `robots.txt` and the sitemap both change shape with them.

**So both items are one decision: the platform's URL strategy for locales and per-tenant SEO files.**
Taken together it is answerable in one sitting; taken separately each produces work that the other
would redo. That is why neither was built here, and it is a better reason than the one originally
recorded, which was none.
