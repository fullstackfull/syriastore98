# `P02-D9` / `P02-I2` / `P02-I5` — the residual guidance, measured in a browser

`live-run-2026-12-01.log` is the output of
`docs/development/phase-2/tools/check-residual-guidance-live.cjs` against the documented preview
instance (`PHASE-02-HANDOFF.md`): **148 cases, 0 failed**.

## What it measures that no PHP test can

| | |
|---|---|
| the ACCESSIBLE DESCRIPTION | `ResidualFormFieldHelpTest` asserts the association in the rendered HTML. It cannot tell whether the browser RESOLVES it — an `aria-describedby` pointing at a `display:none` element, or at an id that two elements carry, is correct markup that reaches assistive technology differently. Here the id chain is resolved in the DOM, the text read back, and the id asserted unique in the document. |
| CONTRAST ON THE REAL SURFACE | all four screens are modal partials, and the host's Bootstrap `.modal-content` stays WHITE in dark mode, so the design system's dark `--ss-fg-muted` (#a7abb2) would render at 2.3:1 on it. `custom.css` / `rtl-custom.css` override it to `--ss-grey-600`; this is what checks the override really wins for the hints THIS slice added. |
| BOTH DIRECTIONS AND BOTH THEMES | set SERVER-SIDE through `set-preview-state.php`, because the admin layout picks between four stylesheets on the server; a browser-side `data-theme` is an attribute nothing consults. |
| THE ARABIC LEG IS REALLY ARABIC | asserted with `\p{Script=Arabic}` on the resolved description, because an undeclared `ar.json` key makes `__()` return the English key and the Arabic screen then reads in English with nothing red. |

## The figure

**6.42:1, `rgb(91, 95, 102)` on `rgb(255, 255, 255)`** — identical in all four combinations
(en/ltr/light, en/ltr/dark, ar/rtl/light, ar/rtl/dark) for all six helped fields across the four
screens, with `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false` and the absence of `.phpdebugbar`
asserted per screen rather than filtered out.

The dark figure being the same as the light one is the point: it is the `.modal-content` override
working. Without it the same element measures **2.3:1** in dark mode.

## Three harness defects found by running it, all of which produced confident wrong output

1. **A SYNTHETIC HOST IS NOT THE HOST.** The first version fetched each partial and injected it
   into a `<div class="modal-content">` of its own making — the CLASS without the ANCESTOR CHAIN —
   so the hint's background composited to the page's dark body and it reported
   `2.41:1 rgb(91, 95, 102) on rgb(34, 36, 44)` in dark mode. That figure was the harness's own
   surface: `--ss-grey-600` IS correct there, and it is correct *because* the real surface is white.
   `CLAUDE.md`'s *"a quick colour probe is NOT the instrument"* in a new shape — it is not only
   about reading one element's declared colour, it is about measuring the surface the thing is
   really drawn on. It now opens the dialog the way a merchant does, and asserts the dialog is
   opaque before quoting any ratio.

2. **A WEAK PREMISE.** `body.length > 200` is satisfied by a REFUSAL page, so three coupon fields
   read *"no control"* while the render case beside them passed. The premise now asserts the
   control itself is in the open dialog. The same version then matched the first
   `a[data-ajax-popup]` on the index — a row action inside a DataTable that had not drawn — and
   timed out on invisibility after passing a check that only asked whether SOME trigger existed.

3. **RTL IS NOT THE LOCALE.** `set-preview-state.php` writes `SITE_RTL`, which chooses the RTL
   STYLESHEET; the language `__()` answers in comes from `users.language`, which `SetLocate`
   re-resolves inside the request. So the Arabic legs of one run measured RTL layout with ENGLISH
   copy and the output labelled them `ar` — the harness lying about what it measured, which is the
   F8 failure `set-preview-state.php`'s own docblock exists to record. The locale is now set per
   leg and the Arabic script asserted.

A fourth, cosmetic but the same family: the first version printed its `detail` on a PASS as well,
so a passing line read `ok … the index offers a visible modal trigger  [no visible
a[data-ajax-popup] on /coupon]` — a line that contradicts its own verdict.

## Preconditions, stated rather than assumed

- The documented preview instance on `127.0.0.1:8899` with `APP_DEBUG=false` and
  `DEBUGBAR_ENABLED=false`. The run asserts the debugbar is absent and fails loudly otherwise.
- **The seeded merchant must hold `Create Coupon`.** `seed-p2dev.php` does not grant it, and
  `coupon/index.blade.php`'s trigger is behind `@permission('Create Coupon')`, so without it the
  coupon leg fails as an unmet premise — correctly, and that is how it was discovered. Granted on
  the throwaway preview database for this run:
  `php artisan tinker --execute="$u = App\Models\User::where('email','merchant@example.test')->first(); $r = App\Models\Role::where('created_by', $u->creatorId())->first(); $r->givePermission(App\Models\Permission::firstOrCreate(['name'=>'Create Coupon'],['display_name'=>'Create Coupon'])); $u->flushCache();"`
- `database/p2dev.sqlite` is gitignored and holds invented data only; nothing from it is committed.

## What this does NOT claim

No before/after images and no screenshots — this is a measurement log, not a capture, and
`P02-XC-02` is where the image obligation lives. The two surfaces `P02-I4` closed or reclassified
on the same day (`AppSetting/index`'s new group, and the `storage_setting` instruction that was
written and then reverted) are not in this run: the first is a full page behind a plan with
`enable_domain` enabled, which this fixture does not have, and the second does not exist.
