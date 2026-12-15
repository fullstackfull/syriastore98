# `D-25`-adjacent text contrast on the merchant shared chrome — measured, not repaired

**`D-25` reserves the shared chrome every merchant sees, and that boundary is respected here: this
is a measurement and a hand-over. Nothing in the shared chrome was changed, and as it turns out
nothing needed to be.**

## The run

**`APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`.** Stated as the setting because it is the control:
with the bar on, a contrast pass measures `span.phpdebugbar-badge` at 3.89:1, and the badge COUNT
varies per surface — four on one, three on the operator's plan-coupon screens — so a harness that
subtracts a constant is wrong on the next screen. The census now asserts `.phpdebugbar` is absent
per leg and fails the premise if it is there, rather than excluding it arithmetically.

**Docroot confirmed through `/proc/<pid>/cwd`** before any figure was read: the `php artisan serve`
process on port 8217 reported `/home/user/wt/j-modroutes`. Fixture as in
`f02-menu-editor-grid-2026-12-06/README.md`.

**8 merchant surfaces × light/dark × LTR/RTL = 32 legs, and all 32 rendered.** That count is printed
and checked by the tool, because the headline figure here is a ZERO and a zero is also what a
harness that measured nothing prints.

| | |
|---|---|
| surfaces | `/dashboard`, `/menus`, `/menus/1/edit`, `/product`, `/order`, `/profile`, `/customer`, `/coupon` |
| legs measured | **32 of 32 expected** |
| **failing text nodes** | **0** |
| distinct failing (colour, background, theme/dir) groups | **0** |

Each leg records the stylesheet the server chose, and the four sets really are four different sets —
which is the point, since the layout picks them server-side and a `data-` attribute flipped in the
browser is not dark mode:

* light/ltr — `plugins/style.css`, `css/style.css`
* light/rtl — `plugins/style.css`, `css/style-rtl.css`, `css/rtl-custom.css`, `css/rtl-loader.css`
* dark/ltr — `plugins/style.css`, `css/style-dark.css`
* dark/rtl — `plugins/style.css`, **`css/rtl-style-dark.css`**, `css/rtl-custom.css`, `css/rtl-loader.css`

## The zero was falsified before it was believed

A `#b9bcc2`-on-white span was injected into a surface in the set, with `view:clear` either side. The
same harness, same surface, same run conditions, reported it exactly: **`rgb(185,188,194)` on
`rgb(255,255,255)` 1.9:1 (needs 4.5), x1 on 1 screen**, `1 failing text node in 1 group`. The
injection was reverted and `git status` for the view is clean. So the zero above is a reading from
an instrument proved live on the same surfaces, not an instrument that had stopped looking.

## Two defects in the instrument, found on the way, and the second is the finding

**1. `rtl-style-dark.css` had never been measured by this census, in its whole life.** The call to
`set-admin-preview-state.php` hardcoded `'ltr', 'en'`, so every previous run measured half the
product — and the RTL sheets are **different files**, not a mirrored transform of the LTR ones, so a
clean census over `style-dark.css` said nothing whatever about the dark page an Arabic-speaking
merchant sees. `--dirs` now exists; the default is unchanged at `ltr`, so no existing caller's
behaviour moved.

**2. A hardcoded checkout path, which is a KNOWN and partly-ratcheted hazard rather than a
discovery — and my first figure for it was wrong.** `const REPO = '/home/user/syriastore98'` — one
checkout's absolute path, committed — so from any worktree a harness drives the preview-state tool
out of a DIFFERENT tree against a database that does not exist there.

**Counted properly, because the first count was taken over three directories and then written as a
different scope — the duplicated-figure hazard arriving inside the paragraph reporting it.** Excluding
`vendor/` and `node_modules/`: **134 files mention the path**, and **80 carry a hardcoded root
assignment**, which is the portability defect itself (81 before this run; the census fixed here was
one). They are 45 in `phase-2.5/tools`, 29 in `phase-2/tools`, and 6 in evidence directories, docs
and one test.

**It is already known, named and tested for one harness.** `audit-merchant-screens.cjs` was fixed
under `P05-06` and `tests/Unit/Ci/MerchantScreenAuditIsRunnableFromAWorktreeTest` holds it fixed, so
the fix applied here is **that harness's resolution order copied verbatim** — `--repo`, then
`AUDIT_REPO`, then `__dirname` — not a second design.

**The first reading of the hazard was wrong, in the direction that matters, and the correction is
the useful part.** It looks like the silent-wrong-state trap: the state write fails, the theme never
switches, and the harness measures the light page in every leg — the *"a leg that fails to switch
measures the light page twice"* hazard institutionalised across 80 instruments. Measured instead of
assumed: `set-admin-preview-state.php` **refuses** to create a missing database — *"a missing path
means the path is wrong, and creating it silently is how a tool reports success having written
nowhere"* — and exits **1**, so `execFileSync` throws and the harness dies. That refusal is doing
real work, and it converts a correctness trap into a portability limitation.

So **only the one harness this run needed was changed**, and the other 79 are recorded here rather
than swept: a sweep of 79 committed tools, nearly none with test coverage, is not a by-product of a
contrast measurement.

**3. ONE THING THE FIX DELIBERATELY DID NOT BRING ACROSS, AND IT IS THE HALF WITH TEETH: THE LOCK.**
`set-admin-preview-state.php` is not a read — it rewrites the principal's theme, direction and
language and flushes the cache, **once per leg** — so a run mutates a fixture every other concurrent
lane reads. That is why `audit-merchant-screens.cjs` holds a lock beside the fixture, never steals a
stale one, and refuses with the command to clear it. Those helpers are ~45 lines and **are not
exported**, and a second copy of a mechanism is the hazard this project records as having shipped
wrong AND passing. So the lock was **not** duplicated. The remedy is to extract it into a module
both harnesses require; until then this census must not be run concurrently with another lane
against a shared fixture. Resolving the root to the calling worktree, as it now does, is what makes
the fixture this run touched **its own** — that is the property that made this run safe, not the
absence of a collision.

## What this does NOT say

* **Text nodes only.** Non-text contrast — control borders, focus rings, icon glyphs, disabled
  states — is a different axis with its own instruments (`census-focus-visibility.cjs`,
  `census-focus-pixels.cjs`, `census-nameless-controls.cjs`), none of them run here.
* **Merchant surfaces only.** `D-25`'s own 22 open findings and §15's further 22 are operator-side
  and are not touched or re-measured by this.
* **Eight surfaces, not the 61.** A zero across these eight is evidence about these eight.
* **No linguistic or visual acceptance.** The Arabic legs render in Arabic in RTL with the
  stylesheet the server chose. Whether the wording and the visual result are right for a reader of
  Arabic is a human judgement, and it is outstanding.
