# Phase 03 `03-C` Official Website — the four rows, separated

**Date:** 2026-12-01 · **Branch:** `wk/store` · **Rows:** `P03-C-01`, `P03-C-02`, `P03-C-03`,
`P03-C-05`

All four were previously handed back as *"escalated"*. That word was doing the work of **three
different answers**, which is why this file exists: a row blocked on a **decision**, a row blocked
on a **piece of content**, and a row blocked on **engineering** need three different things from
three different people, and only one of them was ever mine.

## The separation, in one table

| row | what actually blocks it | who unblocks it | state after this change |
|---|---|---|---|
| `P03-C-01` | a **decision** — approve or reject an architectural deviation already built and documented | **the owner** | unchanged; the question is below in §1, answerable yes/no |
| `P03-C-02` | **engineering**, and it was not what the row said | **done, in this change** | the owner's choice is now expressible; **the choice itself is still theirs and nothing moved by default** |
| `P03-C-03` | **content** — published contact details, approved legal text | **the owner** | unchanged. **No copy was written.** §3 lists exactly what is owed |
| `P03-C-05` | **engineering was already done** (2026-11-26); **three decisions** remain | **the owner** | unchanged; §4 states the three |

**So: one row is engineering and is now closed on the engineering half; three are waiting on the
owner, and §5 puts all of their questions in one place so they can be answered in one sitting.**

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
| 2 | `C-02` | Should `/` serve the official Store Syria site? (It is now a switch — see §2.1.) | `/` keeps serving the vendored WorkDo landing page, and the official site stays reachable only by URL or by an operator-configured nav link |
| 3 | `C-03` | Supply published contact details, ar + en. | the contact page keeps saying details are being confirmed |
| 4 | `C-03` | Supply approved legal text for the five documents, ar + en. | five legal pages keep saying they are not published |
| 5 | `C-05` | Accept official-site content living outside git with no audit trail? May editing be delegated to a non-operator? | the editor ships with its capability unconfirmed |
| 6 | `C-05` | Require an audit trail before the legal documents land? | — |

**Questions 2 and 6 are the two where engineering has a recommendation and the owner has the
decision.** Questions 3 and 4 are the two where **engineering must not act**, and has not.

---

## 6. What this change touched

| file | why |
|---|---|
| `app/Http/Controllers/HomeController.php` | the front-door branch, default-preserving |
| `app/Http/Controllers/SettingController.php` | persist the choice, including the unchecked case |
| `resources/views/setting/brand_setting.blade.php` | the operator's switch, super-admin gated |
| `resources/lang/{en,ar}.json` | one new label, both locales |
| `tests/Feature/Platform/PlatformFrontDoorTest.php` | 7 cases |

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
