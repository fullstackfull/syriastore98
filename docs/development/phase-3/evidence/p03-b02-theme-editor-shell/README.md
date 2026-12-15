# The theme editor shell, on the design system — and the first capture that shows it

`P03-B-02` (`GAP-098`) · `P03-E-01` (`GAP-111`) · `P03-E-03` (`GAP-113`) · measured 2026-11-30

`PHASE-03-THEME-EDITOR-SHELL-DISPOSITION.md` §4 asked the owner one question and kept `GAP-098`
open on its second branch: *"should `customize.blade.php`'s generated form controls move onto the
design system … or does the shell stay on the host's Bootstrap now that its measured contrast
failures are closed?"* **This directory is the work that branch names, done.** The shell is
converted in all five views, the generated form included, and captured in twenty cells.

---

## 1. What the shell was on, and what it is on — both measured

Design-system share of the shell's `class` attributes, comment-stripped, counted by
`ThemeEditorShellDesignSystemTest::classTokens()` over the five views the row names:

| | class tokens | `ss-` tokens | share |
|---|---|---|---|
| before this slice (`git show HEAD:`) | 568 | 50 | **8.8%** |
| after (the working tree) | 383 | 273 | **71.3%** |

**Both figures are read with the SAME tokeniser**, this test's own, and from git rather than from
the working tree for the "before" — a census of a file you have just edited measures the edit, not
the baseline, which is a mistake the disposition document records making. The disposition's own
figures for the same question were 544 / 46 / 8.5%; the 24-token difference is extraction, not
drift (its census did not read the `'class' => '…'` form inside the `Form::` helper calls, which is
how 23 of this view's fields are rendered). The direction and the size of the change are the same
either way.

The remaining 110 are Bootstrap's **grid and spacing** (`row`, `col-xxl-8`, `mb-3`, `d-flex`) and
behaviour hooks, both of which the design system deliberately does not own — see
`ThemeEditorShellDesignSystemTest::LAYOUT_TOKENS`, where every pattern is listed with its reason.
**Not one host COMPONENT class remains**, and that is asserted by an INVERTED census: the safe set
is enumerated and anything outside it fails, so a host class nobody thought of is caught by
default. A list of forbidden spellings would have missed `bg-whight` (sic), `fs-5`,
`rounded-circle`, `flex-1` and `input-group-text`, all of which were really there.

Per view, after:

| view | before | after | what changed |
|---|---|---|---|
| `index.blade.php` | 4 / 47 (8.5%) | 19 / 26 (**73.1%**) | theme cards, the live badge, an empty state, a dead tab scaffold removed |
| `pages.blade.php` | 3 / 60 (5.0%) | 20 / 26 (**76.9%**) | 25 one-item dropdowns became direct links; 25 copies of a 30-line decorative SVG removed |
| `customize.blade.php` | 10 / 326 (3.1%) | 156 / 234 (**66.7%**) | the generated form: 23 field types, the two rails, the repeaters |
| `order.blade.php` | 21 / 77 (27.3%) | 45 / 57 (**78.9%**) | `.ss-sort-list` / `.ss-sort-item`, which already knew about jQuery UI |
| `_version-panel.blade.php` | 12 / 58 (20.7%) | 33 / 40 (**82.5%**) | the card, the history table, the Restore control |

`ThemeEditorShellDesignSystemTest::test_the_design_system_share_of_the_shell_is_ratcheted` holds a
floor of **65%** against the measured 71.3%, as a share rather than a count so that unrelated
markup changes do not make it noisy enough to be deleted. The INVERTED census above is what proves
no component class remains; this is the blunt instrument that says the conversion was not achieved
by deleting markup.

`store-syria-ds.css` is **byte-unchanged**. One additive sheet was added,
`public/css/store-syria-theme-editor.css`, for the three things genuinely absent from the design
system (a fixed-ratio theme thumbnail, a VERTICAL navigation rail, and the four rules that were a
pushed `<style>` block). It is token-only and
`test_premise_the_editor_stylesheet_exists_and_is_additive_over_the_design_system` fails on any
literal colour or any token the design system does not declare.

---

## 2. The capture — 20 cells, 0 premise failures, `APP_DEBUG=false`

Five screens × `light-en`, `dark-en`, `light-ar`, `dark-ar`, driven as an authenticated merchant
holding `Manage Themes`, at `deviceScaleFactor: 2`.

| screen | route | file stem |
|---|---|---|
| index | `/theme-customize` | `theme-customize` |
| pages | `/theme-customize/stylique/pages` | `theme-customize-stylique-pages` |
| section editor (+ version panel) | `/theme-customize/stylique/page/header` | `theme-customize-stylique-page-header` |
| section editor, the GENERATED form | `/theme-customize/stylique/page/footer` | `theme-customize-stylique-page-footer` |
| order screen | `/theme-customize/stylique/pages/order/home` | `theme-customize-stylique-pages-order-home` |

**`/…/page/footer` IS THE FIFTH SURFACE AND IT IS THE POINT.** `GAP-113`'s four screens reach the
editor's chrome; `footer` is the only one of stylique's pages that renders an `image` upload, a
`slider` repeater with four live items, an `icon` field and a `summernote` textarea at once — the
301-token generated form the disposition said was the whole remaining question. A capture of the
chrome alone could not have shown it.

### Each capture's assertion

Every cell carries four premises, all enforced by the harness and all of which fail the run rather
than being reported:

1. **the landed path** — the final URL equals the requested one;
2. **the `h1`** — present, and `--forbid-h1 Dashboard,لوحة` never triggered. The earlier evidence
   for this surface (`phase-2.5/evidence/web-blocked-2026-11-10/after/`) is four pictures of the
   **dashboard**, each row carrying `h1` "Dashboard" against a request for `/theme-customize`;
3. **the appearance** — `data-ss-theme` and the dark sheet's own `body` background
   `rgb(34,36,44)`, so a dark capture cannot be a light one wearing a dark label;
4. **the direction** — `dir` on `<html>`, which follows the USER'S language and not the store's
   `SITE_RTL`. The headings read *Themes* / *Theme Customize* in English and *الموضوعات* /
   *تخصيص المواضيع* in Arabic, so the Arabic pages are Arabic pages.

### Contrast, with the setting stated

**`APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`**, in `.env`, for every run in this directory. The
harness excludes `.phpdebugbar` by ancestor and prints how many elements it skipped, so a run made
with debug on says so; none of these did.

| | findings | groups |
|---|---|---|
| before (`measure-before.txt`) | **10** | 3 |
| after (`measure-after.txt`) | **2** | 1 |

The 8 that closed are all one element: **`button.btn.btn-sm.btn-outline-danger`, "Restore this
version", rgb(255,58,110) on rgb(255,255,255) = 3.45:1 LIGHT and on rgb(41,42,51) = 4.13:1 DARK**
against a 4.5:1 floor — on two surfaces, in all four combinations.

**That finding was invisible to the previous 16-cell run of this surface, and the reason is the
fixture rather than the code.** `_version-panel.blade.php` builds the Restore control only for a
publication-history row whose version is not the live one; the earlier fixture had a draft but no
published version and no history, so the control was never built and measured as nothing. It is a
**failure in BOTH themes**, which none of `GAP-113`'s original 14 findings was.
`tests/Support/bin/grant-dev-theme-merchant.php` now creates the state that reaches it.

The 2 that remain are `span.dash-mtext` at 2.58:1 dark — the shared sidebar's active item. That is
`D-25`, an owner scope decision, excluded on purpose and asserted as a negative by
`ThemeEditorShellLegibilityTest::test_the_shared_chrome_finding_is_left_for_the_owner`.

---

## 3. What a capture of a first paint still cannot see, said plainly

The icon picker's dropdown is closed on first paint, so no cell in either run contains it. It built
a **`bg-white`** panel with seven inline `style` declarations — a fixed white surface under a
server-side dark theme. Measured directly instead, by opening it in a real browser in both
appearances:

| | light | dark |
|---|---|---|
| `.icon-dropdown` computed `background-color` | `rgb(255,255,255)` | `rgb(38,43,51)` |
| `.icon-item__name` contrast on it | 6.42:1 | 6.17:1 |
| `.icon-item__name` computed `font-size` | 12px (was a 10px inline style) | 12px |
| tiles rendered / keyboard-focusable | 24 / 24 | 24 / 24 |

So the conversion is **not inert** — the surface really follows the theme, which is the measurement
three earlier conversions in this project could not produce.

---

## 4. Reproducing every number here

```bash
# APP_DEBUG=false and DEBUGBAR_ENABLED=false in .env FIRST
rm -f database/p2dev.sqlite && touch database/p2dev.sqlite
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite php artisan migrate --force
for f in database/seed-p2dev.php database/enable-p2dev-modules.php; do
  DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('$f');"
done

# THE EDITOR'S OWN PRECONDITIONS. Without it `/theme-customize` is a BLANK BAR with the right
# heading, and the version panel is its empty state — both of which pass every capture premise.
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file \
  APP_ENV=local php artisan tinker --execute="require 'tests/Support/bin/grant-dev-theme-merchant.php';"
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file php artisan cache:clear
php -r '$d=new PDO("sqlite:database/p2dev.sqlite");
        $d->exec("delete from settings where name in (\"cust_darklayout\",\"SITE_RTL\")");'

touch storage/installed

# A PORT OF YOUR OWN. `serve-dev.sh` hard-codes 8899 and this container runs several worktrees;
# a run against another worktree's server reports that worktree's code. Confirm the listener:
#   for pid in $(pgrep -f 'artisan serve'); do echo "$pid -> $(readlink /proc/$pid/cwd)"; done
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file \
  php artisan serve --host=127.0.0.1 --port=8921 &

node tests/Support/bin/measure-lynomia-merchant-live.cjs --base http://127.0.0.1:8921 --dpr 2 \
  --surfaces /theme-customize,/theme-customize/stylique/pages,/theme-customize/stylique/page/header,/theme-customize/stylique/page/footer,/theme-customize/stylique/pages/order/home \
  --forbid-h1 Dashboard,لوحة \
  --shots docs/development/phase-3/evidence/p03-b02-theme-editor-shell
```

**The harness was extended, not replaced**, and by one flag: `--dpr`, defaulting to **1**, so every
invocation written before it exists produces byte-identical behaviour and the Lynomia evidence it
was built for is not silently re-rendered. The measurement itself is resolution-independent —
contrast comes from `getComputedStyle`, not from pixels — but a PNG a person is asked to look at is
not, and the admin's 14px body text is unreadable at scale factor 1.

### The ratchets CI holds instead

The harness needs a dev server and a seeded fixture, so it cannot run in CI. Three test files carry
the same questions:

```bash
php artisan test tests/Unit/Ui/ThemeEditorShellDesignSystemTest.php \
                 tests/Unit/Ui/ThemeEditorShellLegibilityTest.php \
                 tests/Feature/Theme/ThemeEditorShellRendersTest.php     # 32 passed
python3 tests/Support/bin/mutate-p03-b02-theme-editor-shell.py           # 13 mutations, ALL CAUGHT
```

### The revert proof

The five views were restored from a scratchpad copy and the editor stylesheet deleted — **not
`git stash`, which is shared with every other worktree in this container** — with
`php artisan view:clear` on the way in and out, because a stale compiled Blade serves the previous
version and has reversed a result in this repository in both directions.

| | reverted | restored |
|---|---|---|
| the three test files | **20 failed, 12 passed** | **32 passed** (419 assertions) |
| the harness, same invocation | **10 findings in 3 groups** | **2 findings in 1 group** |

The 12 that stayed green on the reverted tree are the ones that should: three premises that
describe the environment rather than the repair, the `D-25` negative, the two assertions the
earlier contrast slice already satisfied, and the routing premises.

**A NOTE ON WHICH SERVER THESE NUMBERS CAME FROM, because it nearly cost a false reading.**
`serve-dev.sh` hard-codes `127.0.0.1:8899`, and this container runs several worktrees. A probe run
after the port had been taken over by a different worktree's server reported the editor rendering
its PRE-conversion markup — the conversion looked undone. It was the wrong application.
Both runs recorded here were taken against this worktree's own server on `--base
http://127.0.0.1:8921`, confirmed by reading `/proc/<pid>/cwd` of the listener. **Check the
listener's working directory before trusting a live measurement in this container.**

---

## 5. Two defects this work introduced and caught before committing, recorded because the SECOND
   one is invisible to every census over markup

**The conversion broke the icon picker, in silence.** `customize-script.blade.php` walks the DOM
with `closest('.form-group')` in eight places and `closest('.input-group')` in one — a control, up
to its field wrapper, back down to the preview, the label or the input. The design system's
wrappers are `.ss-field` and `.ss-input-group`, so the moment `customize.blade.php` stopped
rendering the host names all nine resolved to an **empty jQuery set**, and every one failed with no
console error and no page error, because `.append()`, `.val()` and `.attr()` on an empty set are
no-ops. Measured in a real browser: clicking the trigger produced `.icon-dropdown` count **0**.

**A class census over markup cannot see this**, because the class that went missing is named in a
SCRIPT. `ThemeEditorShellDesignSystemTest::test_every_class_the_shell_scripts_select_on_exists_in
_the_shell` now asks the reverse question, and the pair is what catches a rename.

**And that test's first version was wrong in the way this project keeps recording.** It asked
`/\binput-group\b/` of the markup and PASSED against `class="ss-input-group"` — `-` is a non-word
character, so `\b` sits happily inside a longer class name. Mutation 11 SURVIVED it. The markup
side is tokenised now, which is the only form a prefix cannot satisfy.

---

## 6. What is NOT claimed here

- **No human has accepted any of this.** These are measurements and pictures; visual acceptance of
  a merchant-facing redesign is the owner's and is not recorded anywhere in this directory.
- **The Summernote toolbar is untouched.** It is a third-party editor's own chrome injected into
  the textarea, not markup this shell owns, and it is visible in the `footer` captures.
- **`span.dash-mtext` is still 2.58:1 in dark** on every one of these screens. `D-25`.
- **THIRTY OF THE THIRTY-ONE SECTION AND PAGE `detail` STRINGS HAVE NO ARABIC**, and they are
  visible in these captures: *"Header settings such as, site top bar, site menu and so on."* under
  the section editor's card title, and one per card on all 25 page cards. Measured across the three
  shipped themes against `ar.json`. **Not a regression** — the call is `{{ __($page['detail']) }}`
  and `{{ __($theme_json['detail']) }}`, byte-identical before and after this slice — and **not
  something `ArabicUiCoverageTest` can see**, because that census extracts `__()` over STRING
  LITERALS and the whole theme taxonomy is `__()` over a variable. Recorded here rather than fixed:
  thirty merchant-facing sentences deserve the native Arabic review the outstanding list already
  names, and M4-8's *"100% Arabic coverage"* for the theme taxonomy covered titles and labels, not
  these.
- **`ThemeEditorAccess` refuses with `redirect()->back()`, and `StartSession::storeCurrentUrl()`
  stores the previous URL for every GET that resolves a route, with no redirect check.** So a
  refused GET sets the session's previous URL to the URL just refused, and a SECOND GET to it with
  no other GET in between loops for ever. A browser normally breaks that by following the first
  redirect, which is itself a GET, so this is a narrow door — but it hung this slice's own test for
  ten minutes and is recorded as a hazard rather than fixed, because the middleware is outside this
  work's scope.
