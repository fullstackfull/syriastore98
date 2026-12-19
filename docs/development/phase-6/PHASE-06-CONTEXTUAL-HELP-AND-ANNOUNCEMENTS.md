# Phase 06 — `SUPPORT-002`: contextual help and announcements, web and Flutter

**Status: engineering complete on `ws/support2`. Not merged, not released, not accepted.**
**Two owner decisions are open and named in §6; one is content, one is a migration.**

---

## 1. The requirement, verbatim

`docs/development/master-plan/DECISION-ID-REGISTER.md` §2, the SUPPORT table, row 2:

> | id | recovered decision (verbatim) | English label |
> |---|---|---|
> | `SUPPORT-002` | مساعدة سياقية وإعلانات للويب وFlutter. | Contextual help and announcements, for web and Flutter |

`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` recorded it **NOT IMPLEMENTED**, on both clauses and both
clients, with the next action: *"Scope the announcement and contextual-help surfaces with the owner,
web and Flutter together, and note that Flutter parity needs API endpoints that do not exist yet."*

The register's own caveat applies and is not waived here: the id-to-bullet pairing inside the SUPPORT
family is the register's **ordered reading** of an unnumbered bullet list, not a stated mapping.

---

## 2. What was re-measured, and what one measurement had gone stale

The traceability row's evidence was re-checked rather than taken on report.

| Claim in the row | Re-measured | Verdict |
|---|---|---|
| `routes/api.php` has zero routes matching `ticket\|help\|announce\|faq` | `grep -icE` over the file | **was true** — 0 before this change |
| `flutter-endpoints.json` holds 92 entries, none support-related | the committed manifest | **was true** — 92 |
| the Flutter repo has no ticket/support/help screen | `lib/view/screen/` listed | **true** — none existed |
| "no announcement migration, model or route" | **refuted** | **STALE** — see below |

**The stale one is the load-bearing one.** `CTRL-003` shipped platform maintenance announcements on
branch `ws/p6-ctrl`, which is **not yet merged into `int/checkpoint`**:

- `database/migrations/2026_11_26_000300_create_platform_maintenance_announcements_table.php`
- `app/Models/PlatformMaintenanceAnnouncement.php`
- `app/Support/Control/MaintenanceAnnouncements.php`
- `resources/views/platform/maintenance.blade.php` (the operator's screen, `platform/maintenance`)
- `resources/views/components/ss/maintenance-notice.blade.php`, included from
  `resources/views/layouts/app.blade.php`

So an announcement **store**, a **writer** and a **web banner** already exist. `SUPPORT-002` is
therefore not "build an announcement system"; it is **contextual help** plus **delivery of the
existing announcements to the merchant on both clients**.

---

## 3. How this composes with `CTRL-003` rather than colliding with it

`ARCH-002` forbids a parallel engine. The division of ownership, stated once and repeated in every
file's docblock:

| | `CTRL-003` | `SUPPORT-002` (this change) |
|---|---|---|
| the table | **owns** `platform_maintenance_announcements` | reads it; adds no table |
| the operator's writes | **owns** `platform/maintenance` | none; no write path at all |
| the transient banner | **owns** `<x-ss.maintenance-notice />` | untouched |
| the merchant's durable list | — | **owns** `merchant-announcements` |
| the Flutter client | — | **owns** `api/admin/announcements` |
| contextual help | — | **owns** `merchant-help`, `api/admin/help-topics` |

**No audience was invented, and that is a reading of the decision rather than a shortcut.**
`CTRL-003`'s migration docblock declined to add plan/store/pilot targeting because *"إعلانات صيانة"*
names no audience, and records "announce to the pilot group first" as an open question instead.
**`SUPPORT-002`'s text names no audience either** — it names the two **clients** («للويب وFlutter»),
not a segment. Building targeting here would be inventing the same requirement twice. It stays an
owner question (§6).

### 3.1 The one file taken from `CTRL-003`, and why it merges cleanly

`database/migrations/2026_11_26_000300_create_platform_maintenance_announcements_table.php` is on
this branch **byte-for-byte identical** to `ws/p6-ctrl`'s copy (`sha256`
`960b5a8b14d6f970e15ac034fe249f8e7f112c88559ed1a0c6578cc0053d239d` on both). It is **`CTRL-003`'s
file; `SUPPORT-002` does not own that table.**

It is here because a reader needs a table to be a reader of, and a test needs one to be a test of.
Taking it verbatim rather than writing a second `create` migration means the integration is an
**add/add of identical blobs**, which git resolves with no conflict and which leaves **exactly one**
migration for that table. Its only dependency, `App\Support\Database\ThemeSchemaGuard`, is already on
`int/checkpoint`.

*If `ws/p6-ctrl` edits that file before integration, the add/add becomes a conflict whose resolution
is "take theirs".*

### 3.2 What was deliberately NOT taken, and the test that forbids it

`CTRL-003`'s **model** (`app/Models/PlatformMaintenanceAnnouncement.php`) and **service**
(`MaintenanceAnnouncements`) are **not** on this branch.

`tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` re-measures the file count and the `Cachable`
exception list of `app/Models/` against CLAUDE.md's prose on **every run**. A workstream that may not
edit `CLAUDE.md` therefore may not add a file to `app/Models/` either — in either direction, cached
or not. The service cannot come without the model, because its reads call
`PlatformMaintenanceAnnouncement::query()`.

So `App\Support\Help\MerchantAnnouncements` reads the table through the **query builder**, in exactly
**one** `DB::table()` statement, because `RawQueryTenancyInventoryTest` counts them.

**The cost of that, named rather than hidden:** after integration the live-window predicate will exist
in **two** places — `MaintenanceAnnouncements::live()` (the banner) and `MerchantAnnouncements::rows()`
(the list and the API). They are written to agree and both are tested, but two copies of one predicate
is a drift risk. **The integration action is to point `CTRL-003`'s banner at
`MerchantAnnouncements::live()` and delete the duplicate**, or the reverse once the model census
question is settled with the owner. It is recorded here rather than left for somebody to notice.

---

## 4. What was built

### 4.1 Contextual help — over the existing documentation centre, not a second corpus

`App\Support\Help\ContextualHelp` is a **map** from a surface key to documentation article ids, and
nothing else:

```
surface key  ->  ['category/slug', ...]   resolved through App\Support\Docs\DocumentationLibrary
```

**Reusing `DocumentationLibrary` is the load-bearing decision.** It is already the owner's bilingual
documentation centre: 16 articles per locale under `resources/docs/{en,ar}/`, a published/draft
state, a locale fallback that is deliberately visible rather than silent, and a cached index. Its own
docblock records why the prose is in the repository — reviewable in a diff, searchable in an editor,
assertable by a test, and a bilingual pair visible as two files side by side. Every one of those
reasons applies at least as strongly to contextual help, which is the *same prose read from a
different entry point*. A second store of help text would be a second thing to keep bilingual, a
second thing to review, a second thing to migrate, and the `ARCH-002` shape.

**So the map is the only new content, and no help prose was written.** Seven surfaces, all of which
the shipped corpus can already answer: `overview`, `products`, `orders`, `storefront`, `staff`,
`plan`, `account`. Eight route segments reach them — `users` and `roles` both map to `staff`, because
`users.*` is who the staff are and `roles.*` is what they may do, and both reach the same two guides. Surfaces the corpus cannot answer — customers, coupons, reports, the wallet — are
**absent rather than present-and-empty**: a help affordance that opens on nothing is worse than one
not offered, and adding them means writing articles, which is owner copy.

Three design points each have a test that failed first:

- **The surface vocabulary is client-neutral.** The web resolves a surface from the Laravel route
  name; the Flutter app has no route names and sends the key itself. Keys that *were* route names
  would couple the shipped app's contract to this repository's routing table.
  `surface_keys_are_not_laravel_route_names` **caught `dashboard`** — a real registered route name —
  and it is now `overview`.
- **The route match is on the whole first dot-segment, never `str_starts_with`.**
  `plan-coupon.index` is the platform **operator's** screen and a prefix match claims it.
- **`is_fallback` compares against the language the reader ASKED for**, not the one the centre could
  be asked for. The first draft compared against the normalised locale, so a French reader was served
  English with the flag **false**; `an_unshipped_locale_falls_back_and_says_so` caught it.

### 4.2 The merchant's announcement list — what a banner cannot be

`CTRL-003`'s banner shows what is live, on the page the merchant happens to be on, while the window
is open. **A merchant who was not signed in on Thursday night has no other way to learn what the
platform said about Thursday night.** That is the whole reason this screen exists beside it.

`CTRL-003` keeps the operator's intent (`is_published`) apart from the window, which yields four
states. The list decides about all four, and every one is driven in both directions:

| state | banner | the list and the API |
|---|---|---|
| `draft` | no | **never** — a half-typed notice must not reach anybody |
| `scheduled` | no | **never** — the state exists so a notice can be written Monday and appear Thursday |
| `live` | yes | yes, flagged `is_live: true` |
| `ended` | no | **yes**, flagged `is_live: false` — the only reason the list exists |

### 4.3 The API — the Flutter half

```
GET api/admin/announcements   ?lang=&limit=
GET api/admin/help-topics     ?lang=&surface=
```

Both inside `Route::prefix('admin')`, both carrying `['custom.auth','AdminApiLog']` like every other
route in that group, both read-only.

- **`custom.auth` is not an audience check.** It logs a token's owner into the guard matching the
  **tokenable class**, so a shopper's and a driver's token both pass it. Each handler derives its
  principal with `auth('web')->user()` and an `instanceof User` test. Nothing reads an identifier from
  the request — there is none to read.
- **The refusal is HTTP 200 with `status: 0`, never a 401.** The shipped app force-logs-out on any
  401. This is pinned as a **contract** property, not an implementation detail.
- **`surface` and `lang` are caller-supplied and are not predicates over data.** `surface` is a key
  lookup in a class constant; `lang` selects between two repository locales. Hostile shapes —
  `../../etc/passwd`, `products/../orders`, `?surface[]=x` — are driven through the real routes.
- **Isolation is asserted as an equality, not a filter.** The table has no `store_id`, so the honest
  check is that two merchants of two different stores receive **byte-identical** payloads: where every
  principal gets the same answer there is no per-tenant channel to confuse, and `null_tenant => 'open'`
  cannot apply to a query with no tenant predicate to lose.

### 4.4 Files

| | |
|---|---|
| `app/Support/Help/ContextualHelp.php` | the surface map, the route map, locale resolution |
| `app/Support/Help/MerchantAnnouncements.php` | the merchant-facing reader both clients go through |
| `app/Http/Controllers/Api/MerchantHelpController.php` | `announcements()`, `helpTopics()` |
| `app/Http/Controllers/MerchantAnnouncementController.php` | `merchant-announcements` |
| `app/Http/Controllers/ContextualHelpController.php` | `merchant-help` |
| `resources/views/announcements/index.blade.php` | the list |
| `resources/views/help/index.blade.php` | the help screen |
| `resources/views/components/ss/contextual-help-link.blade.php` | the header control |
| `resources/views/partision/header.blade.php` | one line, and the component carries the rest |
| `routes/api.php`, `routes/web.php` | four declarations |
| `resources/lang/{en,ar}.json` | 21 keys each |

**The header control is a LINK, not a dropdown**, which is this partial's own precedent: the
notification bell beside it records in full that a dropdown is a second surface with its own focus
trap, its own RTL placement and its own dark-mode contrast to verify. It is also why the component
went into `partision/header.blade.php` rather than `layouts/app.blade.php` — `CTRL-003` inserts its
banner immediately before `@yield('content')`, and a second insertion at the same anchor is a merge
conflict.

---

## 5. Verification

| suite | result |
|---|---|
| `--testsuite=Unit` | **7,210 passed, 1 skipped, 0 failed** (the 1 accepted skip) |
| `--testsuite=Contract` | **64 passed** (58 before; 6 added) |
| `tests/Feature/{Security,Tenancy,Ui,Documentation}` | **7,910 passed, 1 skipped, 0 failed** on Security + Tenancy + Support. Ui and Documentation carry **one pre-existing failure**, `HostUtilityCensusPopulationTest::test_the_old_population_still_reproduces_the_registers_own_figure` (26 vs 19), **measured on a clean `int/checkpoint` worktree as well** and therefore not this branch's |
| `tests/Feature/Support` + `tests/Unit/Support` | 3,999 passed |
| `tests/Support/ApiContract/bin/check-contract.php` | OK, 94 app endpoints, **0 unresolved** |
| `tests/Support/bin/mutate-support002.py` | **21 mutations, 21 CAUGHT, 0 survivors** |

**The neighbour run is in the table for the reason the tenancy skill gives as trap 8:** a fix can be
pinned by a *neighbouring* test that nobody thought to run, and running only the new file is what
hides it.

**The Flutter suite was NOT run.** There is no Flutter or Dart SDK in this environment, so
`flutter analyze` and `flutter test` could not be executed and are **not claimed**. Repo B's half was
verified by reading: every colour, text style and widget signature checked against its declaration,
brace balance on every changed file, and each `lib/`-wide census in `test/` read and checked by hand.
Two defects were found that way — `AppColor.cWarning`/`cSuccess`/`cError` do **not exist** and were
replaced with palette entries that do, and a `growable: false` list assigned into an `RxList` the
controller later `.clear()`s would have thrown `UnsupportedError` on the second open of the help
sheet. **The suite must still be run before the app half is relied on.**

New test files: `tests/Unit/Support/ContextualHelpTest.php` (11), 
`tests/Unit/Support/MerchantAnnouncementFeedTest.php` (17), 
`tests/Feature/Support/MerchantHelpApiTest.php` (16), 
`tests/Feature/Support/MerchantAnnouncementScreenTest.php` (10), 
`tests/Feature/Support/ContextualHelpScreenTest.php` (12), 
`tests/Contract/SupportHelpEndpointContractTest.php` (6).

**Ratchets moved, with the delta stated in each — and the three the Feature run NAMED were found by
running it, not by remembering them:**

| ratchet | moved | why |
|---|---|---|
| `FlutterEndpointManifestTest` | 92 → 94 endpoints, new pinned hash | the two new app endpoints |
| `flutter-endpoints.json`, `server-api-routes.json` | 208 → 210 routes | **regenerated, not edited** |
| `RawQueryTenancyInventoryTest` | `app` 253 → 254, total 298 → 299 | the one `DB::table()` read |
| `BuilderRawQueryVisibilityTest` | its premise figure, in step | it reproduces the census's totals |
| `SecurityLogInventoryTest` | one inventory row, `warning` 284 → 285 | the feed's one `Log::warning` |

The per-table exposure map did **not** move, and that is a fact rather than an omission: the read
names its table through `self::TABLE`, so like `ModuleTrust`'s two it joins the census's
unattributable remainder. The table has no `store_id` and could not — the announcement is the
platform's — which is the argument the inventory's note now carries beside the count.

**Three things the tests caught in themselves**, recorded because each is a way a green run lies:

1. **A page-wide string assertion.** `assertDontSee('Help for this screen')` was true on every
   merchant page — the header control carries that phrase as its `aria-label`. Two cases went red and
   now key on a scoped marker. This is CLAUDE.md's census trap met rather than read about.
2. **A screen that does not render.** `product.index` answers **302** for a freshly made merchant in
   the suite (as do `order.index`, `plan.index` and `users.index`) — the module-gate redirect
   CLAUDE.md records. Of the mapped segments, `dashboard`, `theme.index` and `profile` answer 200, and
   the header-control case drives two of them with **different** surfaces.
3. **A cap that nothing measured.** Mutation 7 survived the first run: both the Unit and the Feature
   case asked for a limit above the row count, so they returned the same number with and without
   `min()`. `a_caller_asking_for_everything_is_capped_at_a_hundred` writes 105 rows and asserts 100.

**And one failure that was the WORKTREE, not the change, recorded so the figures can be read.** The
first Unit run reported 2 failed, both in `Phase05BilingualAppearanceGateTest`, which reads 40
evidence screenshots under `docs/development/phase-5/evidence/`. This branch's worktree was created
with a sparse checkout excluding `docs/development/**/*.png`, because the disk was at 98% and a full
checkout had already failed with "no space left on device". The PNGs are in git at HEAD and were
simply not materialised — the gate was refusing an absence it was right to refuse. The checkout was
widened (only `packages/workdo/Marketing/src/resources/assets`, 530 MB of pure theme artwork that no
PHP reads, stays out), the gate file re-run green, and every figure in the table above is from a run
against the complete tree. **No test was changed for it**, which is the only acceptable resolution:
the alternative — declaring it in `.github/known-test-outcomes.json` — would have parked a green
test as a known failure.

---

## 6. Owner decisions — open, and not deferred by engineering

1. **The announcement COPY is the owner's.** This change ships the mechanism and **no announcement
   text**. Every word a merchant reads in an announcement comes out of the table, written by the
   operator on `CTRL-003`'s screen.
2. **The migration is not applied to production.** It is `CTRL-003`'s table and carries `CTRL-003`'s
   authorisation: approved for development and isolated database testing only. CLAUDE.md §2 reserves
   a persistent migration to the owner.
3. **Audience targeting.** Neither `CTRL-003`'s text nor `SUPPORT-002`'s names an audience, so none
   was built. "Announce to one plan, or to the pilot group, first" is a real thing an operator might
   want and is **not** what either decision asks for.
4. **Which surfaces get help next.** Customers, coupons, reports and the wallet have no article in the
   corpus. Adding a surface is one line; writing the article is owner copy, and
   `every_declared_article_resolves_in_both_languages` refuses a surface whose article does not exist
   in **both** languages.
5. **The knowledge-base boundary was open when this was written and is SETTLED as of
   2026-12-06.** `SUPPORT-001`'s gap (c) recorded that a platform→merchant knowledge base and videos
   **overlap Phase 03's separately scoped Documentation Center**, and that the owner should say which
   phase owns them. This change did **not** settle that — it adds no article and no second corpus,
   and it remains evidence for the question rather than an answer to it. **The answer came from the
   Phase 03 lane that owns the centre: Phase 03 owns both.** The corpus this feature already reads
   IS the platform→merchant knowledge base (the gap had compared against the storefront FAQ, which
   is merchant→shopper), and the videos limb is built inside it as declared walkthroughs rather than
   embeds. So the sentence above about *which surfaces get help next* is unchanged, and the thing
   this item asked the owner for is no longer owed. See `SUPPORT-001`'s 2026-12-06 bullet in
   `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`.

### 5.1 Two refinements the self-review against the tenancy skill produced

- **The page size is parsed with `FILTER_VALIDATE_INT`**, not `is_numeric`. The skill's rule is that
  `is_numeric` accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to 5. There is no
  identifier anywhere in that controller and nothing tenant-scoped to reach, so a loose parse had no
  consequence here — but it is the habit the rule exists to break, and `?limit[]=1` is now rejected
  before the cast rather than at it. `test_a_nonsense_limit_answers_cleanly` drives six shapes.
- **The refusal reuses a message the application already ships.** The first draft added
  `This action is not allowed.` — a 5,201st key one letter of meaning away from four already there.
  It now sends `You do not have permission to perform this action.`, which is the string repo B's
  `network/result.dart` NAMES as what the backend sends when it refuses on permission, and whose
  Arabic was reviewed by somebody other than this workstream. **21** new keys per language, not 22.

## 7. Engineering follow-ups, named rather than silently left

1. **Collapse the duplicated live-window predicate at integration** (§3.2).
2. **`MerchantAnnouncements::SEVERITIES` restates `CTRL-003`'s vocabulary** because the model is not
   on this branch. After integration it should reference
   `PlatformMaintenanceAnnouncement::SEVERITIES`, and a test should assert the two agree.
3. **The Flutter settings entry reuses `envelope.svg`.** A purpose-drawn megaphone is cosmetic.
4. **This branch's citations of `CTRL-003`'s classes are currently UNCHECKED, and become checked at
   integration.** `CitedMethodsExistTest` treats a class as in scope only if `class_exists()`, so
   the docblock citations of `MaintenanceAnnouncements::live()` and
   `PlatformMaintenanceAnnouncement::SEVERITIES` in `app/Support/Help/MerchantAnnouncements.php` are
   skipped here — the classes are on `ws/p6-ctrl`. Both were verified by hand to exist there
   (`git show ws/p6-ctrl:...`), so the merge turns them into asserted citations rather than red ones.
   Worth knowing because it is the one place this branch names code it cannot compile against.
5. **Translation keys will collide at integration, loudly.** Six of this change's keys —
   `Announcements from Store Syria`, `Notice`, `Urgent`, `From :from until :until.`, `Until :until.`,
   `From :from.` — are also added by `CTRL-003`, and both branches append to the end of
   `resources/lang/{en,ar}.json`. The resolution is to keep one copy;
   `TranslationFileIntegrityTest::test_the_file_has_no_duplicate_keys` names any that are missed.
   The Arabic wording is identical on both sides, so the resolution is a deletion, not a judgement.

---

## 8. 2026-12-02 — the audience window, a leak the `J45` fix introduced, and one owner question

§6 item 3 above is superseded: the owner answered audience targeting the other way (`J45`), and the
predicate was added to this reader after an independent review of the platform merge found that it
had been added to `CTRL-003`'s banner **alone**, leaving a notice aimed at one store reaching every
merchant through the panel list and the shipped Flutter app. That is recorded on the merge and in
`App\Support\Control\AnnouncementAudience`'s docblock. The paragraph is left unedited above so a
reader can see the ruling arrive rather than find the reasoning deleted.

**A second review then found a leak channel in the FIX, and this section is that measurement.**

### 8.1 What was wrong

`MerchantAnnouncements::rows()` applied `->limit($limit)` in SQL and `resolve()` then dropped the
rows this reader is not the audience for. **Filtering an already-truncated window**, with two
consequences that are both NEW with the containment — before it nothing was filtered, so neither
could occur:

| | measured |
|---|---|
| **(a) suppression** | 100 published notices aimed at another store, newer than the merchant's own, pushed the merchant's own out of the window. `MerchantAnnouncementController::index()` read with the default page size, which WAS `MAX_LIMIT` — §8.3 records why that default was itself a cost and what it is now (`MerchantAnnouncements::SCREENFUL`); the window the defect needed is the PAGE size, which is still `MAX_LIMIT`, and the case names the constant rather than writing `100` out. The **ended** rows go first — the oldest this surface serves, and the only reason the durable list exists beside the banner. The merchant is told nothing: the list simply ends. |
| **(b) enumeration** | `limit` is caller-supplied. Asking for `N` and receiving `count` told the caller `N − count` = how many of the platform's **newest** published announcements are not theirs, and walking `N` upwards gave each one's recency position. Measured: with three other-tenant notices on top of two of the merchant's own, `?limit=1`, `2` and `3` each served **0** rows. |

Both are driven by
`tests/Feature/Control/TargetedAnnouncementReachesOneReaderPerClientTest::test_a_hundred_other_tenants_notices_do_not_hide_a_merchants_own`
and `::test_the_served_row_count_does_not_count_another_tenants_notices`, each red against the
unfixed reader.

### 8.2 The fix, and why it is a loop rather than a bigger constant

The caller's number is now a **presentation** limit applied to rows that have already been matched;
the read pages through the window (keyset on `id`, `PAGE` rows per execution) until that many
matching rows are found. After it, the only figure a caller can read off a response is
`min(N, their own total)` — monotone, saturating at a number that is their own.

**A hundred is the wrong number for a pre-filter window, which is why raising it would not have been
the fix.** `feed()` is cumulative: every published announcement whose window has OPENED, ended ones
included, and nothing prunes them. Two notices a month passes a hundred inside five years, and
`J45` makes a per-store notice cheaper to write than a platform-wide one. A fixed window over a
globally-ordered set is therefore certain to be exceeded, and (a) would return in a form that is
narrower and harder to see.

**The audience stays matched in PHP.** `2026_12_02_000100`'s own docblock rules out a SQL predicate
on collation grounds — a `whereIn` over pilot slugs groups one way under MySQL's case- and
accent-insensitive collation and another under SQLite's `=` — and a predicate in SQL would be a
SECOND COPY of `AnnouncementAudience::reaches()`, which is the drift that produced the original leak.
So the scan is bounded instead (`MAX_SCAN`, ten pages) and says so in the log rather than in the
payload: telling the MERCHANT that rows were skipped would be channel (b) wearing a message.

### 8.3 `J420` — OWNER QUESTION: should the durable announcement list paginate, or should notices age out?

**This is a product decision and it is not engineering's.** The residual is recorded as `GAP-1301`.

- **What is true now.** A merchant's own announcements are found up to `MAX_SCAN` rows of platform
  history deep. Past that the list is incomplete, the platform is told in the log
  (`MerchantAnnouncements stopped scanning the announcement feed at its ceiling.`, with its
  destination and reader in `docs/security/P01-OBSERVABILITY-INVENTORY.md`), and the merchant is
  not — deliberately.
- **Why there is a bound at all.** Without one a reader walks the whole table one page at a time,
  which is a self-inflicted outage on the merchant panel for a table nobody prunes.
  **This said *"a reader who is the audience for nothing"* and that was wrong in the direction that
  hid a cost** — corrected 2026-12-02 by an independent review of this change. The walk is not
  conditional on matching nothing: the scan stops early only once `$wanted` rows have been KEPT, so
  it happens for ANY reader who is the audience for fewer than `$wanted` of the rows read so far.
  With both doors asking for `MAX_LIMIT` that was the ordinary state of a platform with a hundred
  published announcements and some targeting, not an extreme. **Measured** on a four-page history a
  quarter of it platform-wide: the panel screen read the announcement table FIVE times per visit
  (four its own, one the layout banner's) and `GET api/admin/announcements` twice per call. Both
  doors now ask for `MerchantAnnouncements::SCREENFUL` — the panel reads it twice and the app door
  once — and the ceiling report is throttled to once per process, because past `MAX_SCAN` rows it
  fired once per request per merchant and a line describing the ordinary state is a line nobody
  reads. The residual below is unchanged by that: for a reader who is the audience for NOTHING no
  page size helps, and the ceiling is the only bound.
- **A fourth bound arrived with the fix, and it is the same owner question at a nearer number.** The
  durable list now ends at a screenful, with no pagination and no marker — the silent truncation
  `GAP-1300` closed for the audience case, at a different depth. It is recorded on `GAP-1301` beside
  the `MAX_SCAN` residual rather than as a separate row, because (i) and (ii) below answer both.
  Today the table ships empty, so no merchant has a screenful of their own to lose.
- **And the bound is a coarser version of the channel this change closed, which §8.2 recorded only
  as completeness.** A caller reads `min(N, their own total among the newest MAX_SCAN published
  rows)`. So a merchant who KNOWS a notice was sent to them — they were told out of band, or they
  are reading it in the banner — learns from its absence from the durable list that roughly
  `MAX_SCAN` or more published rows are newer than it. There is a query-count and timing channel
  beside it: the scan runs between one and ten queries depending on how other tenants' rows
  interleave with this reader's. **One bit per notice the reader already knows about, and it is
  recorded rather than fixed** — the fix is the same (ii) retention or a SQL audience predicate, and
  the latter is ruled out above on collation grounds. It is strictly narrower than the channel
  `GAP-1300` closed, which gave a count and an ordering for notices the reader knew nothing about.
- **The three answers, and none of them is ours to pick.** (i) Paginate the durable list, so a
  merchant can page back through their own history — a UI change on a screen that currently shows
  one page. (ii) Give published announcements a retention or archive rule, so the table stops
  growing without bound. (iii) Accept the bound and the log line as the answer, on the ground that a
  platform publishing a hundred notices between one merchant's own is already in a different
  conversation.
- **What engineering recommends, stated so the owner can disagree cheaply:** (ii) then (i). Retention
  is the only one that fixes the cause; pagination makes the symptom navigable.

Reserved for this lane and unused: `J421`–`J429`. **Not added to
`docs/development/OWNER-DECISION-PACKAGE.md`** — that file's `### J<n>` headings are the
integrator's, by this lane's brief, so the question is lodged here and named on the merge.

---

## 9. 2026-12-06 — the coverage question, DECIDED, and the one deferral in the map closed

§6 left the coverage question open and named it as the owner's. It is **decided here**, under the
owner's December 6 directive, which grants this session full decision authority over administrative
workflows and merchant support and says in terms not to stop because an existing document asks for
an owner decision. The decision is recorded in the `SUPPORT-002` row of
`docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` as **COVERAGE DECIDED 2026-12-06**; this
section is the argument behind it.

It is a **session decision and not an owner decision**. CLAUDE.md §4.1's rule — that an engineering
report deferring something is not an owner deferral — cuts both ways, and an owner may amend any
part of what follows.

### 9.1 The decision

1. **The requirement is a rule, not a percentage.** Every screen a merchant can reach must either
   resolve a contextual-help surface through `ContextualHelp::surfaceForRoute()`, or be declared a
   non-screen in `SEGMENTS_WITH_NO_MERCHANT_HELP` with a written reason.
   `ContextualHelpPanelCoverageTest` already enforces exactly that, in both directions.
2. **62.6% is accepted as a measurement and rejected as a target.**
3. **The declared exclusions are accepted as categories with their reasons — except the `lynomia`
   deferral, which is refused.** It is now mapped, and four bilingual articles were written for it.

### 9.2 Why a percentage was the wrong thing to wait for

The 537-route denominator holds payment-provider return URLs that render no page, GETs that act and
redirect, JSON fragments, and the platform's own marketing website. Over that set:

- a target of *n*% is satisfiable by **padding the map** with surfaces that do not answer the
  screen — which `ContextualHelpPanelCoverageTest`'s own failure message already calls *"worse than
  declaring the screen unhelped"*; and
- a target of 100% would require **inventing help prose for a callback URL**.

The mapped-or-declared rule has the property the percentage lacks: a new merchant screen is a **red
test** until somebody answers the question, so coverage cannot drift back to 16% with a green suite.
That is why the rule is the requirement and the figure is an observation.

### 9.3 Why the `lynomia` deferral was refused — and why no census could have found it

Its stated reason was honest about what it was:

> *"DEFERRED, and named as a deferral rather than as a decision: 33 screens, the largest single gap
> left in this map. `lynomia.*` is the first-party chat and campaign module and this requirement's
> documentation corpus has no article about it. Writing one would mean describing a module this
> slice has not driven ... so it is declared, counted, and left for whoever covers that module's
> help."*

Two things are true about it at once. It was the right call at the time — writing filler help is
worse than declaring a screen unhelped, and this file argues that in §4.1. And it was a reason that
**expires on nobody's calendar**: the next slice has the same reason available to it, and the
requirement stays unbuilt while every instrument stays green.

**It really did stay green.** `ContextualHelpPanelCoverageTest` asks *"mapped OR declared"*, and a
declared segment satisfies it. A reason is a string, and nothing in the repository could tell
*"nobody has written it yet"* from *"a merchant never reaches this screen"*. So the census was not
the instrument for this decision and could not have been; it is satisfied by either answer.

The module was therefore read screen by screen, and the four articles were written from its own
copy rather than from a guess about what a chat module does:

| article | what it answers, and where it was read from |
|---|---|
| `connect-your-store` | that there are **two** connections — the workspace and store data — switched on separately, and the five states the overview screen reports (`Connecting`, `Needs attention`, authorization recovery, `Unavailable`, `Not available yet`), each with who has to act |
| `conversations-and-your-team` | the shared inbox's `Everyone / Assigned to me / Unassigned` model, take-before-you-type, and why a chat is not a support ticket |
| `campaigns-audiences-and-templates` | the audience → approved template → campaign order of work, Meta's `Marketing` / `Order updates` categories, that cancelling cannot recall what was sent, and that **Why they were not sent to** is a report about the merchant's own data |
| `consent-and-what-you-may-send` | the order-update/offer distinction, the checkout opt-in, why the policy version does not rewrite consent already given, and the commerce-automation rules |

### 9.4 Two implementation decisions worth defending

**The surface key is `messaging`, not `lynomia`.** The same reason `overview` is not `dashboard`:
the key is compiled into the shipped Flutter app, so it must not be a name this repository's routing
table owns — and it must not be a vendor's name either, because the module could be replaced without
the merchant's question changing.

**One surface covers all 33 routes, including the module's `*.api.*` fragments.**
`surfaceForRoute()` compares the whole first dot segment and every one of these routes is
`lynomia.*`, so the map cannot distinguish the module's screens from its JSON endpoints. Mapping
them together is **inert rather than wrong** — the panel is rendered by a view, and a JSON endpoint
renders none — while teaching the resolver a second segment would change a deliberately asserted
property of that class for no merchant-visible gain.

### 9.5 What is now asserted that was not before

`SEGMENTS_WITH_NO_MERCHANT_HELP` holds **103** entries and **every one is a statement; none is a
deferral**. That is strictly stronger than the claim the list made before, and
`tests/Unit/Support/ContextualHelpLynomiaCoverageTest` ratchets it **in both directions, the
detector included** — because a dangerous-word scan is exactly the shape CLAUDE.md records decaying
into a scan that matches nothing, and this one cannot be inverted into a safe set (a reason is
prose, and has no enumerable form).

### 9.6 Verification

- `ContextualHelpLynomiaCoverageTest` — **6 cases, 45 assertions.**
- `tests/Support/bin/mutate-support002-coverage.py` — **6 mutations, 0 survivors**, each applied
  alone. Mutation 2 is the one that matters: a declared exclusion made to read as a deferral again
  is seen by this new test **and by nothing else in the suite**.
- Re-run green with no change needed: `ContextualHelpPanelCoverageTest`, `ContextualHelpTest`, and
  the seven documentation suites — **520 passed, 2,269 assertions**.
- `ContextualHelpScreenTest` + `SupportHelpEndpointContractTest` + `MerchantHelpApiTest` —
  **39 passed, 328 assertions**. The screen suite **reddened by name first**
  (`every_surface_has_a_heading_on_the_screen`) until the heading was added, which is the
  pre-existing instrument doing the work the new one did not have to.

### 9.7 What this decision does NOT do

- It does not give **Arabic linguistic acceptance** of the four new article pairs or of the one new
  interface label. Engineering cannot supply that; §6 and the row's gap (c) still hold it open.
- It does not produce a **mobile build or device evidence** for the Flutter surfaces.
- It does not re-term the `SUPPORT-002` status or move any per-status total — that belongs to the
  integrator in one place, for `P04-CH-01`'s reason.
- It does not touch §8.3's `J420`, which is a different question (retention versus pagination) and
  remains the owner's.

### 9.8 The four Phase 02 rows this releases

`P02-D9`, `P02-I2`, `P02-I4` and `P02-I5` each carried the identical sentence *"the owner half is
already tracked elsewhere ... the same question `SUPPORT-002`'s next action already asks"*. All four
next actions now point at §9.1 and say the question is answered. **`P02-G5` was named as a fifth and
is not one:** it is not a contextual-help row, and the decision it waits on was already given as
owner ruling `J53` and already built — measured by execution, **22 passed / 78 assertions**. Its
`Next action` has been withdrawn with that measurement; its stale descriptive fields and its status
term are for the integrator.
