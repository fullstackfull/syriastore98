# P02-XC-02 — the seven web slices that had only text logs

**40 images, captured 2026-12-01** by
[`../../tools/shoot-xc02-missing-slices.cjs`](../../tools/shoot-xc02-missing-slices.cjs) against the
documented preview instance (`seed-p2dev.php`, `enable-p2dev-modules.php`,
`php artisan serve --port=8899`), with `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`.

```bash
node docs/development/phase-2/tools/shoot-xc02-missing-slices.cjs
```

## What was missing, and why it mattered

`P02-XC-02` counted the phase's visual evidence — 16 folders, 421 images — and found **seven slices
with real UI change carrying only text measurement logs**. Those logs are good evidence of
behaviour (`aria-busy` was set, focus advanced through 30 controls, the breadcrumb had 3 items) and
**no evidence at all of what the screen looks like**, which is the distinction the master prompt's
*Mandatory Visual Evidence* section draws.

| slice | what it changed | the log that existed | now captured from |
|---|---|---|---|
| `P2-01-14` | breadcrumbs | `breadcrumb-live-24-configurations.txt` | `/product/create` (3 items) and `/product` (2 items) |
| `P2-01-15` | loading / success states | `favourite-toggle-live-ar-en.txt` | the favourite control **mid-flight** in the palette |
| `P2-01-18` | quick actions | `quick-actions-live-ar-en.txt` | the Ctrl+K surface, open |
| `P2-01-20` | keyboard | `keyboard-focus-live-4-configurations.txt` | a real focus ring after six Tab presses |
| `P2-05-2` | customers | — | `/customer` |
| `P2-05-8` | integrations | — | `/setting` |
| `P2-05-9` | row actions | — | the first row of `/product`, hovered |

Each is captured in **four configurations plus mobile**: `en-light`, `en-dark`, `ar-light`,
`ar-dark`, `ar-light-mobile` (390 × 844). Light/dark and LTR/RTL are set **server-side** by
`set-preview-state.php`, because `layouts/app.blade.php` chooses between four stylesheets on the
server and a browser-side `data-theme` attribute is one nothing consults.

## There is no "before" here, and that is deliberate

The section asks for before-and-after images. **All seven changes are already in `HEAD`**, so a
genuine "before" would mean reverting each slice and rendering it. This harness does not do that
and does not fake it: every file is named for the state it is. The precedent is
`shoot-sidebar-nav.cjs`, whose first image is labelled *"the ZONES-DISABLED rendering, not a
'before'"* because *"labelling it 'before' would have claimed a comparison it does not make"*.

One slice does carry a real comparison rather than a claimed one: `P2-01-14` is captured at **two
items** and at **three items**, which is the breadcrumb's own variation and is visible in the pair.

**So this folder closes the "images exist, in four configurations plus mobile" half of the section
and does not close the "before and after" half for already-merged work.** Said plainly rather than
implied, because an unlabelled "after" filed where a pair is expected is the kind of artefact that
reads as complete at a glance.

## The Flutter limitation, reported explicitly

The section is equally clear that *"if browser testing is unavailable, report the limitation
explicitly"*. For the web slices above it was available and was used. For Flutter, **no screen of
the shipped admin app has been rendered in these containers**, and the cause is recorded on
`P02-K15` as blocker **B4**, measured rather than assumed:

> no device, no emulator; `flutter build web --release` fails inside `firebase_messaging_web 3.5.18`
> under Dart 3.13.7, with zero files under `lib/` in the failure

That is an environment blocker, not a decision, and nothing in this folder changes it. The Flutter
workstream is reported to have produced rendered captures on its own branch since this was written;
**that is not asserted here, because it is not on this branch and this file only claims what it can
see.** Reconcile at integration — if those captures land, `P02-XC-02`'s Flutter half closes with
them and this paragraph should be replaced by a pointer to them.

## Two harness defects worth keeping, because both produced images that looked fine

1. **`Control+K` does not open the palette; `Control+k` does.** The first run captured ten images of
   pages with no palette on them. It reported them only because the harness refuses to file a
   full-viewport shot under a region's name — a silent fallback would have shipped ten
   plausible-looking screenshots of the wrong thing.
2. **`.first()` on `'.ss-command, [role="dialog"]'` matched a hidden Bootstrap modal** earlier in the
   DOM, so with the key fixed the capture still pointed at the wrong element. The `waitFor` had
   already proved the palette was open, and the two facts together said *wrong element*, not
   *closed palette*. The region is now `#ss-command` exactly.
