# Phase 03 — GAP-108 / GAP-109: the Documentation Centre's freshness label and link control

**Rows:** `P03-D-05` (version / last-reviewed label) and `P03-D-06` (link checking as a standing
control), both in `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`.
**Date:** 2026-11-30. **Branch:** `ws/p9-doccenter`, forked from `3fa8b59ed`.

This document records what was **measured before anything was built**, what the measurement found
already delivered, the two real holes it found, and what each new assertion proves. Nothing here is
a status change: the two status labels are deliberately untouched and §5 says why.

---

## 1. What already existed, measured rather than assumed

The task began by reading and **running** every existing control, because `P03-D-05`'s next action
("add a version or last-reviewed field to front matter, render it, and pin it with a test that every
article carries one") may already have been delivered, and building a second mechanism beside a
working one is worse than building nothing.

| Control | Instrument | Covers | Both locales |
|---|---|---|---|
| `DocumentationArticleFreshnessTest::test_every_article_declares_when_it_was_last_updated` | front matter, read from the files | all 32 files | yes |
| `…::test_the_library_exposes_the_date_on_every_article_it_indexes` | the built index | every **published** article | yes |
| `…::test_the_article_view_renders_the_date_as_a_machine_readable_time_element` | the view's **source** | the template | n/a |
| `DocumentationReleaseLabelTest` | fixtures + the view's **source** | the optional `version` clause | parity asserted |
| `ArticleFreshnessLabelRendersPerLocaleTest` | a real HTTP **page** | **1 of 16** articles | yes, for that one |
| `DocumentationCorpusLinkTest` | the **rendered DOM** of each article's Markdown | every article body | yes |
| `DocumentationLibraryTest::every_related_id_names_a_real_article` | the index | every `related:` id | yes |

Baseline run: 140 passed / 521 assertions across the four files named above, and 44 passed in
`tests/Feature/Documentation/`. **So both rows were largely delivered already**, and `P03-D-06`'s
corpus-wide link assertion was already a standing control in the Unit suite, which
`.github/workflows/ci.yml` runs as *"Unit suite -- BLOCKING"*.

A direct measurement of the rendered product confirmed the date half works everywhere. All 32 pages
(16 articles × 2 locales), driven through the real route:

```
en  …/create-your-account   200  <time datetime="2026-11-25"><bdi>25 Nov 2026</bdi></time>
ar  …/create-your-account   200  <time datetime="2026-11-25"><bdi>25 تشرين الثاني 2026</bdi></time>
```

— one `<time>` per page, correct `datetime`, locale-correct visible text, on every one of the 32.

**The gap was therefore not the behaviour; it was the pin.** The chain read: every file has a date ·
the index carries it · the template would render it · **one page does**. A template assertion cannot
answer "does a reader see it" — a view renders inside a layout, behind a controller, after a locale
resolver, and any of the three can drop a field the template is willing to print.

---

## 2. `P03-D-05` — the rendered label, pinned for every article in both languages

`tests/Feature/Documentation/ArticleFreshnessLabelRendersForEveryArticleTest.php` drives the real
route for all 32 pages and reads each response as a **DOM**, not as a string:

- **exactly one** `<time>` element (zero is the gap itself; more than one means the measurement no
  longer knows which it is reading);
- its `datetime` equals **that article's own** front-matter value;
- its **visible text** equals the date as the product formats it for that reader
  (`App\Support\TimelineMoment::formatDate`, which resolves an `ar*` locale to `ar_SY`);
- on an Arabic page the visible text is **not** the bare ISO string — the one assertion that fails
  if the 2026-11-26 localisation is reverted;
- the reader's own `Last Updated` label is on the page.

Why a DOM and not a substring: `assertStringContainsString('2026-11-25', $html)` passes on a page
where the date appears only in a `<meta>` tag, a JSON blob or a comment, none of which a reader sees.

**Nothing is hard-coded.** All 32 articles carry the same `updated` value today (the day the field
was introduced), so a literal would keep passing for years after the corpus moved on and would fail
for the wrong reason the first time one article was revised. Every expected value is computed from
the file's own front matter.

Result: **34 tests, green at first run** — this records behaviour that was already
correct and can now no longer decay in silence.

### 2.1 The mutations

Applied through `tests/Support/bin/mutate.py`, which asserts each anchor occurs exactly once,
rejects a run whose filter matched no test, and restores the mtime and clears compiled views after a
Blade change. All seven **CAUGHT**:

| Mutation | Result |
|---|---|
| the `<time>` element deleted from the view | 32 failed |
| the localisation reverted to the bare ISO string (the 2026-11-26 defect) | 32 failed |
| `datetime` stops carrying this article's own date | 32 failed |
| the `Last Updated` label dropped | 32 failed |
| `DocumentationLibrary` stops carrying the field | 32 failed |
| **one Arabic article's `updated` line removed** | **1 failed, 31 passed** |
| `TimelineMoment::locale()`'s `ar_SY` replaced by `ar` | 1 failed (premise) |

The sixth is the one that matters most: it proves the census is genuinely per article and genuinely
reaches the Arabic half, rather than passing 32 times on the same page.

The seventh **SURVIVED its first run**, and the reason is worth recording rather than hiding: the
per-article cases compute their expected value *through the product's own formatter*, so when the
formatter's locale rule changed, both sides of the comparison moved together. That is a deliberate
design choice — a second copy of the format inside a test agrees with the product until one of them
changes, and then the test asserts the old product — but the cost is that this file could not see
*which* Arabic locale was in force. It is now pinned **once, independently**, by asking Carbon for
`ar_SY` directly in the premise test. `ar` yields the transliterated Gregorian `نوفمبر`; `ar_SY`
yields the Levantine `تشرين الثاني`, which is what a Syrian merchant writes and the reason
`TimelineMoment` names the variant at all.

### 2.2 A real hole found in the existing census

`DocumentationArticleFreshnessTest` required `updated` to match `^\d{4}-\d{2}-\d{2}$` and nothing
more, while `DocumentationLibrary::isoDate()` **also calls `checkdate`** — for the reason its own
comment gives: "`2026-02-31` matches the pattern and is not a date."

Measured by writing `updated: 2026-02-31` into a real Arabic article:

| Test | Verdict |
|---|---|
| the file-level census (`test_every_article_declares_when_it_was_last_updated`) | **32 passed** — did not notice |
| the library census (`test_the_library_exposes_the_date_on_every_article_it_indexes`) | 1 failed |
| the new DOM census | 1 failed ("the page carries 0 `<time>` elements, expected exactly 1") |

So the defect could not have reached a reader. What *was* wrong is that the census reporting on the
files — the one whose message names the file and tells a writer what to put in it — meant something
different by "valid" than the parser does. **`status: draft` is where the containment ran out**: the
library census reads `articles()`, which is published-only, so an unpublished article with an
impossible date was seen by neither of the other two.

The calendar predicate is now asserted in the file census as well, red-then-green against that same
mutation, with a message naming the file and the reason.

---

## 3. `P03-D-06` — the asset class: a control that refused every file was not checking files

The corpus-wide link assertion already existed, already read the rendered DOM, and already ran in
the blocking Unit suite. Re-measuring it against the validator itself found one class it modelled
wrongly.

**Measured at `3fa8b59ed`, through `problems()`:**

| destination | real? | verdict |
|---|---|---|
| `/css/store-syria-ds.css` | yes, tracked in git | **refused** |
| `/favicon.ico` | yes, tracked | **refused** |
| `/robots.txt` | yes, tracked | **refused** |
| `/images/product-placeholder.png` | yes, tracked | **refused** |
| `/images/no-such-image-xyzzy.png` | no | refused — *same sentence* |

`public/` is this application's document root, so an image or a download is served by the web server
and `Route::getRoutes()` knows nothing about it. Resolving an asset path against the route table
therefore answers "no" for **every asset there has ever been**, and the refusal could not tell a
missing file from a file the router simply does not know about.

The corpus holds no image today (`grep -rn '!\[' resources/docs/` finds nothing), so what this
actually blocked was **the first screenshot anybody adds to a help article** — failing the build
with "matches no static route in this application … if one is genuinely needed it has to be added
to this resolver on purpose", which points the writer at the one place that could not have helped.
That is the cost shape that makes writers route around a control rather than use it.

**And the rejection fixture for it was passing for the wrong reason.** `image with a dead internal
source` expected `matches no static route` and got it — not because the file was missing, but
because no asset path can ever be a route. It would have gone on passing with a file check deleted.
This is the recorded failure shape of `GAP-307`, and of the `#what-you-need` "good link" that
shipped on this very surface naming a heading that does not exist.

### 3.1 What changed

An asset destination — a path whose last segment carries an extension — is resolved against
`public/`:

- **after** the route table and **before** the refusal;
- `realpath`-contained, asserted in **both** the literal (`/images/../../composer.json`) and
  percent-encoded (`%2e%2e`) spellings, because decoding happens before the filesystem is touched
  and a guard on the wrong side of it would pass one and refuse the other;
- `is_file()`, so a directory is not accepted;
- with a reason **disjoint** from the page reason, asserted as disjoint, so neither branch can
  satisfy the other's fixtures;
- a fragment on a file is refused as unverifiable, for the same reason as a fragment on a Blade
  page: `#page=3` on a PDF is real, nothing here can confirm it, and "every link resolves" cannot
  be claimed for a link nobody checked.

**The ordering is measured, not tidy.** Two static GET routes of this application —
`livewire/livewire.js` and `livewire/livewire.min.js.map` — look exactly like files, are served by
the **router**, and have nothing of that name under `public/`. Asking the filesystem first would
refuse them. The paths are read from the route table rather than written into the test, so the
ordering test cannot pass by agreeing with a stale copy of a package's asset route.

The safe set stays **enumerated**, just against the right register: a file is accepted because
`is_file()` found it where the server will look for it, not because a pattern matched. The
extension test is deliberately the *shape* of the path rather than a list of extensions — a list of
the ones a help article might link (`png`, `jpg`, `pdf`, `csv`, …) is the dangerous-spelling census
this repository has been bitten by eight times, and is always short by the one nobody thought of.

Result: **95 tests, 228 assertions** (from 84 / 221).

### 3.2 The mutations

All six **CAUGHT**:

| Mutation | Result |
|---|---|
| the asset branch removed entirely (the pre-change state) | 1 failed |
| a file that is not on disk accepted | 1 failed |
| the `realpath` containment guard deleted | 1 failed |
| every path treated as a file (collapsing the two reasons) | 1 failed |
| the filesystem asked **before** the route table | 1 failed |
| the acceptance fixtures re-pointed at a file that is not there | 1 failed |

The last is the premise that stops a "good link" fixture naming something absent — the failure this
surface already shipped once.

---

## 4. Link shapes the control resolves, and the ones it deliberately does not

**Resolved positively** (each driven by a fixture, each measured against the renderer first):
inline links; reference definitions; angle-bracketed destinations; autolinks; **bare URLs, bare
`www.host` and bare email addresses**, which GFM turns into real anchors a Markdown regex never
sees; links in nested list items at four spaces and at one tab; links in table cells; image
sources; `https`, `mailto` and `tel` by whitelist; docs categories and articles against the real
index; **fragments resolved on the target article in the reader's own language**, because heading
ids come from the heading text and the two locales' copies carry different ones; this application's
static GET paths by enumeration; and, new on 2026-11-30, **files that really exist under
`public/`**.

**Refused, each with its own distinct reason:** a dead docs article or category; too many path
segments; a path matching no static route; a relative or protocol-relative destination; `http://`
(including the one GFM manufactures from a bare `www.host`); an empty destination; a destination
the renderer dropped for being unsafe; any scheme outside the whitelist (`ftp:` is the worked
example — GFM autolinks it, and no list of *dangerous* schemes would have named it); **raw HTML,
which `html_input => strip` removes with no link, no error and nothing for a writer to notice**; a
fragment naming no heading; a file absent from `public/`; and a path climbing out of the document
root.

**Outside it, deliberately, and unchanged:**

- **no network.** An external host is never fetched: CI has no egress, a fetch makes the suite
  depend on somebody else's uptime, and a 200 today says nothing about tomorrow. The assertion is
  on the form of the URL, not its availability.
- **a fragment on a page whose ids live in Blade** is refused rather than trusted — there is no
  corpus to resolve `#plans` against on `/platform/pricing`.
- **a fragment inside a file** (a PDF page anchor) likewise.
- **the browser journey crawl** of the eleven public surfaces remains a manual tool
  (`tools/platform-site-journeys.cjs`). The plan line permits this: *"EITHER run the journey crawl
  in CI OR add a corpus-wide … assertion"*, and the second disjunct is what stands.
- **`_category.md` bodies** are never rendered by `DocumentationLibrary::build()`, which reads only
  `title`, `summary` and `order` from them, so they are not a link class. Article and category
  `summary` values are printed escaped (`{{ }}`); the article body is the only unescaped output on
  the whole platform site.

---

## 5. CI, and why no status label moved

**No CI change was needed and none was made.** `.github/workflows/ci.yml` already runs all three
suites in the required `Tests (REQUIRED …)` job — *"Unit suite -- BLOCKING"*, *"Contract suite --
BLOCKING"* and *"Feature suite -- BLOCKING on the known-outcome SET"*. The link control lives in
`tests/Unit/Ui/` and the rendered-label census in `tests/Feature/Documentation/`, so both are
standing controls as they stand. `.github/known-test-outcomes.json` was **not** touched: it declares
failures and skips, and everything added here passes.

**Both rows are closeable on the evidence above**, with one carve-out that is an owner decision and
not an engineering one:

- **`P03-D-05`** — the requirement reads "a version **or** last-reviewed label". The last-reviewed
  branch is delivered, rendered, localised, and now pinned for every article in both languages. The
  release branch is plumbing only: this application still carries **no release identifier** (no
  `version` in `composer.json`, none in `config/app.php`), re-measured by
  `DocumentationReleaseLabelTest::test_this_application_still_carries_no_release_identifier`, so a
  value would have to be invented — authoritative-looking and meaningless on a help page. That is
  **owner decision I19**, and the `assertSame(0, $withLabel)` in
  `test_the_two_locales_declare_the_same_release_labels` is the standing record of it: the day an
  article declares a release, that assertion says so.
- **`P03-D-06`** — the next action is satisfied by the second of the two routes it offers, and the
  mechanism is standing in a blocking job.

**The status labels are deliberately left where they are.** `P03-D-05` reads `PARTIALLY
IMPLEMENTED` and `P03-D-06` reads `PARTIALLY IMPLEMENTED`; moving either changes the
`| 03 Storefront … | 38 | 14 |` matrix row, and
`MasterPlanTraceabilityCountsTest::test_the_instruction_file_quotes_the_per_phase_figures` asserts
that row against the `**14 of 38** requirements verified` figure quoted in `CLAUDE.md` §4. Both the
matrix row and `CLAUDE.md` are outside this workstream's authorisation, and a label moved without
them would fail a required CI job with no way for this workstream to fix it. It is **one integrator
change to all three at once**, not three changes — the same reasoning the 2026-11-29 note on
`P03-D-06` recorded for itself.

---

## 6. Reproducing the measurements

```bash
# the eight documentation test files plus the Feature directory
php artisan test tests/Unit/Ui/Documentation... tests/Unit/Platform/Documentation... \
                 tests/Feature/Documentation          # 334 passed, 1279 assertions

# the required gates
php artisan test --testsuite=Unit        # 7505 passed, 1 skipped
php artisan test --testsuite=Contract    # 70 passed
php artisan test tests/Unit/Governance   # 47 passed (the traceability ratchets)
php artisan test tests/Feature/Documentation tests/Feature/Security
```

**Assertion counts are not quoted per file, on purpose.** The only per-file figure this document
originally carried (`214` for the new census) went stale inside the same session, when the Levantine
premise assertion was added to a test that already existed — the test COUNT was unchanged and the
assertion count was not. That is the same shape as the eleven docblocks that carried a stale
model-caching figure: a duplicated figure is only safe if something checks it, and nothing checks
these. The combined `334 / 1279` above is a single measured total, re-measurable with one command.

The two mutation lists are not committed: a mutation list is written for one change and is not a
reusable fixture (`tests/Support/bin/mutate.py`'s own docblock says so, and that directory is
outside this workstream's owned paths). Both are reproduced verbatim in §2.1 and §3.2 above, and
each anchor is a single line of the file it names, so either list can be rebuilt from this document
against `mutate.py`'s `Mutation(name, path, old, new, test_file, filter)` tuple.
