# Capture matrix — `D-25` + `P05-16`, 2026-11-30

Every capture in this directory, what it is, and the reading taken in that cell. **`APP_DEBUG=false`
on every run**, asserted per cell rather than assumed: both harnesses count `.phpdebugbar` /
`#phpdebugbar` roots in the document and treat a non-zero count as a **premise failure**, so a run
taken on a debug-on instance cannot quietly add findings. Every cell reported `debugbar=0`.

**This directory now holds TWO arms of the same decision.** The first is `D-25` in **dark** mode plus
the three `P05-16` tap targets (§2, §3). The second, added later the same day on the owner's
instruction *"Extend the re-point to light mode now"*, is `D-25` in **light** mode (§2A). §2A also
records where that instruction's own figures and this directory's measurements disagree, and why. They are
kept in one directory because they repair one defect through one mechanism; §2A says exactly which
captures belong to which arm.

> **OWNER VISUAL ACCEPTANCE HAS NOT OCCURRED.** This file says what each capture is. It records no
> acceptance of any of them. That is true of both arms.

---

## 1. How to read a pair

Every capture is named `<subject>__<combination>.png`, and the four combinations are the product of
**two locales × two themes**:

| combination | `users.language` | `dir` | `cust_darklayout` | `<html data-ss-theme>` | `body` background |
|---|---|---|---|---|---|
| `light-en` | `en` | `ltr` | off | *absent* | `rgb(249, 250, 251)` |
| `dark-en` | `en` | `ltr` | on | `dark` | `rgb(34, 36, 44)` |
| `light-ar` | `ar` | `rtl` | off | *absent* | `rgb(249, 250, 251)` |
| `dark-ar` | `ar` | `rtl` | on | `dark` | `rgb(34, 36, 44)` |

**The theme is a SETTING, not `prefers-color-scheme`.** Playwright's colour-scheme emulation changes
nothing here, so a "dark" capture can silently be a light one — a failure already recorded twice in
this repository. Every cell therefore asserts `data-ss-theme`, the dark host sheet in
`#main-style-link`, the exact body background and the document `dir` **before** it is written; a
cell whose premise fails is reported and **no image is produced**. All cells passed.

`before/` is the committed tree with no change applied. `after/` is the same invocation with the
five edits of §5 of `README.md` in place. A `before` and an `after` of the same name differ only by
those edits.

---

## 2. The close-up set — `before/closeups/` and `after/closeups/`, 40 frames each

**This is the set a person reads.** `deviceScaleFactor: 2`, viewport 1440×900, cropped to the
element that changed rather than the whole page, because the subject is 13px type and a control that
moves from 30px to 44px.

**2 principals × 2 surfaces each × 3 regions × 4 combinations**, less the 8 cells where the region
is absent (a merchant dashboard and order list render no tab rail — reported as `ABSENT` in
`READINGS.txt`, not silently skipped) = **40 frames**.

| principal | surface | why this surface |
|---|---|---|
| `merchant@example.test` | `/dashboard` | the only surface rendering **all three** `.btn-primary` shapes beside the chrome, plus an active sidebar item and a three-link breadcrumb trail |
| `merchant@example.test` | `/order` | an active sidebar item, a one-link trail, and a `.ss-btn--primary` on the cyan fill that must **not** move |
| `operator@example.test` | `/setting` | the operator's own chrome branch (`getSuperAdminAllSetting()`), with an active sidebar item |
| `operator@example.test` | `/profile` | the **only** surface carrying the settings tab rail — the second of `D-25`'s two selectors |

| region | element captured | what it shows |
|---|---|---|
| `sidebar` | `.dash-sidebar .navbar-content` | the active item's label (`D-25`), the search field and the rail toggle (two of the three `P05-16` targets) in one frame |
| `header` | `.dash-content .page-header` | the breadcrumb trail — the third `P05-16` target — with the page title above it |
| `tabrail` | `.dash-content .list-group` | the settings tab rail (`D-25`'s second selector); absent on the two merchant surfaces |

### The readings, measured per cell

`READINGS.txt` beside each set carries one block per cell. The figures, identical across every cell
of a given theme in both languages and for both principals:

| | `before` | `after` |
|---|---|---|
| active nav label — ink on fill, **dark** | `rgb(4, 34, 42)` on `rgb(51, 93, 168)` → **2.58:1** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** |
| active nav label — ink on fill, **light** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** |
| settings tab rail — ink on fill, **dark** | `rgb(4, 34, 42)` on `rgb(51, 93, 168)` → **2.58:1** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** |
| settings tab rail — ink on fill, **light** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** | `rgb(255, 255, 255)` on `rgb(51, 93, 168)` → **6.42:1** |
| `#sideBarsearch` | **188×39** (`light-en`) / **189×39** | **174×44** (`light-en`) / **175×44** |
| `#vertical-nav-toggle` | **30×30** | **44×44** |
| `a.ss-breadcrumb__link` | **34.97×19.5** (`/order`, `/setting`, `/profile`) · **38.86×22.09** (`/dashboard`) · **31.48–64.23 × 19** in Arabic | **44×44**, and ≥44 wide where the label is longer |

**Light mode is measured unchanged, not assumed.** Both `READINGS.txt` files record the same ink and
the same fill in all 20 light cells. The only light-mode difference in any capture is the three
raised targets, which the owner's decision asks for in both themes.

> **AND "UNCHANGED" WAS NOT THE SAME THING AS "CORRECT", WHICH IS WHY THERE IS A §2A.** These twenty
> light cells are all on the platform default `#335da8`, where the ink is white at 6.42:1 — so the
> light figures above are right about this fixture and say nothing about a merchant on another brand.
> Light chrome painted a flat `#ffffff` on **whatever** brand the merchant chose, which is 2.19:1 on
> `theme-2`. The first arm recorded that as a finding and did not fix it; §2A is the fix and its
> evidence.

---

## 2A. The light-mode arm — `before/light-extension/` and `after/light-extension/`, 24 frames each

**THE SECOND ARM, AND ITS CAPTURES ARE SUPPOSED TO BE IDENTICAL.** The fixture's merchant is on the
platform default `#335da8`, where white already wins, so the owner's third condition is that this
brand does **not** move. All **24 frames are byte-identical between `before/` and `after/`** —
verified with `cmp`, 24 identical, 0 differing. A pair that looks the same is the evidence **for**
that condition, not a failed demonstration of the repair.

**SO THE REPAIR ITSELF IS SHOWN BY A PROBE, NOT BY A PICTURE.** `verify-light-repoint.cjs` reads each
family's ink and the `--ss-on-brand` it resolves, then sets `--ss-onbrand` on `<html>` to a sentinel
`rgb(1, 2, 3)` and asks whether the ink **follows**. A family that follows is wired to the
per-merchant ink; one that does not is painting a literal, which is the defect. This is the only part
of a non-default merchant's screen this project can observe rather than compute.

| arm | light cells following `--ss-onbrand` | dark cells following | family readings | cells refused |
|---|---|---|---|---|
| `before` (tree at `d93525831`) | **0 of 22** | 22 of 22 | 44 | 0 |
| `after` | **22 of 22** | 22 of 22 | 44 | 0 |

In the `before` arm every light reading says *"and the re-point did NOT reach this element"* — the
probe distinguishes "the re-point did not reach" from "the ink does not read the token", because they
are different defects. In the `after` arm all 44 follow.

**Ink and fill, every cell, both arms, both appearances:** `rgb(255, 255, 255)` on `rgb(51, 93, 168)`
→ **6.42:1**. Unchanged, which is conditions 2, 3 and 4 measured rather than argued.

| region | element captured |
|---|---|
| `sidebar` | `.dash-sidebar .navbar-content` — the active item's label and icon |
| `tabrail` | `.dash-content .list-group` — the settings tab rail, present on `/profile` only |

2 principals × 2 surfaces × 4 combinations, less the cells where a region is absent = **24 frames**
per arm. The sentinel is never set while a frame is being written, and it is removed before the
readings are saved.

### THE NINE PRESETS THIS SET DOES NOT CONTAIN, said plainly

**Nine of the ten `theme-N` brand presets are covered by ARITHMETIC, not by rendering.** The owner was
offered a wider option that included rendering all ten in a browser and declined it, choosing the
narrow extension. So:

* **Rendered:** one brand — the platform default `#335da8`, which is what this fixture's merchant and
  operator are on. It appears in all 48 frames of this section and in every reading of both arms.
* **Computed:** the ten `theme-N` presets, parsed from `public/assets/css/style.css` by
  `SharedChromeBrandInkContrastTest`, which runs the layout script's own rule over them and measures
  the result. The figures in the table below are that arithmetic.
* **Neither:** a colour a merchant types into the picker. `StoreColour` accepts any CSS colour, so
  the enumerable brands are eleven and the picker is covered by the *rule* rather than by a list —
  which is the reason the repair reads a computed token instead of a lookup table.

Both candidates are shown, because the script's rule is "take the higher" and a reader checking one
column cannot see why a brand was left alone.

| preset | brand | **before**: `#ffffff` | the other candidate `#11181c` | **after**: ink the script picks | ratio | moved? |
|---|---|---|---|---|---|---|
| `theme-1` | `#584ed2` | 6.11:1 | 2.93:1 | `#ffffff` | 6.11:1 | no |
| `theme-2` | `#75c251` | **2.19:1** | 8.19:1 | `#11181c` | **8.19:1** | **repaired** |
| `theme-3` | `#10B77F` | **2.59:1** | 6.92:1 | `#11181c` | **6.92:1** | **repaired** |
| `theme-4` | `#145388` | 8.01:1 | 2.24:1 | `#ffffff` | 8.01:1 | no |
| `theme-5` | `#b9406b` | 5.24:1 | 3.42:1 | `#ffffff` | 5.24:1 | no |
| `theme-6` | `#008ecc` | **3.66:1** | 4.90:1 | `#11181c` | **4.90:1** | **repaired** |
| `theme-7` | `#922c88` | 7.15:1 | 2.51:1 | `#ffffff` | 7.15:1 | no |
| `theme-8` | `#c0a145` | **2.49:1** | 7.19:1 | `#11181c` | **7.19:1** | **repaired** |
| `theme-9` | `#48494b` | 9.01:1 | 1.99:1 | `#ffffff` | 9.01:1 | no |
| `theme-10` | `#0c7785` | 5.26:1 | 3.41:1 | `#ffffff` | 5.26:1 | no |
| platform default | `#335da8` | 6.42:1 | 2.79:1 | `#ffffff` | 6.42:1 | no — **and this is the rendered one** |

Seven unchanged, four repaired, none lowered. **None CAN be lowered**: the two candidate inks are
equal at 4.23:1, below AA, so a brand white already cleared is necessarily on white's side of the
crossover and the script returns white for it. That is a proof rather than eleven measurements and
`test_the_script_rule_cannot_move_a_brand_that_white_already_cleared` is where it lives.

> **THE "AFTER" COLUMN OF THE BRIEF THIS ARM WAS AUTHORISED FROM IS NOT THIS COLUMN, and the
> difference is an ink, not a rounding.** That brief gave the four repaired brands as 7.57:1, 6.65:1,
> 6.39:1 and 4.53:1. Those are exact matches for **`#04222a`** on the same four grounds — the DESIGN
> SYSTEM's dark brand ink, which is the very value this slice exists to stop painting on the host's
> brand fill. The script's near-black is **`#11181c`** (`layouts/app.blade.php`, `var INK = [17, 24,
> 28]`, pinned by `test_premise_the_layout_still_computes_the_ink_by_measured_contrast`), which gives
> 8.19:1, 7.19:1, 6.92:1 and 4.90:1 — and 4.90:1 is the figure the `F9` comment in `custom.css`
> already records as "the worst becomes 4.90:1", from the run that built the mechanism.
>
> The brief therefore **understated** the repair on all four, and no conclusion changes: every brand
> clears AA under either ink. The column above is the measured one, computed from the brands parsed
> out of `public/assets/css/style.css` and the literal the product's own script uses.

### The probe's own instrument was wrong once

The first version of `verify-light-repoint.cjs` mutated `--ss-onbrand` and read
`getComputedStyle(el).color` **in the same JS task**. A custom property recalculates immediately but
a transitioned one does not, and Bootstrap gives `.btn` a `transition: color .15s` — so the probe
reported `.btn-primary` as NOT WIRED on four **dark** cells where the committed `D-25` fix does reach
it, and reads at +120 ms caught it mid-flight at `rgb(27, 28, 29)` and `rgb(203, 203, 204)`: three
wrong answers in two directions. The sidebar label has no transition and followed exactly, which is
what made a broken instrument look like a finding about one family.

The harness now suppresses transitions for the probe, mutates and reads in **separate tasks**, and
carries its **own positive control** — the active sidebar label, which must follow or the cell's
readings are discarded rather than reported. Both arms above ran with 0 cells discarded.

**There was no defect in the committed dark fix.** It reaches all six families, measured.

---

## 3. The systematic sets — "nothing else moved"

Full-page captures at scale 1, one per surface per combination. Near-identical to each other by
design: their job is to show that **no surface changed in a way nobody asked for**, which is a
question about 164 pages and not about four.

| set | principal | surfaces | combinations | frames | harness |
|---|---|---|---|---|---|
| `before/operator/`, `after/operator/` | `operator@example.test` | **31** | 4 | **124** each | `tests/Support/bin/measure-superadmin-premium-live.cjs`, committed and unmodified |
| `before/merchant/`, `after/merchant/` | `merchant@example.test` | **10** | 4 | **40** each | `measure-shared-chrome.cjs`, in this directory |

### Operator surfaces (31)

Tier A — carrying `App\Http\Middleware\PlatformOperatorOnly`, so no merchant can reach them:
`/platform/revenue`, `/platform/resources`, `/platform/analytics`, `/platform/documentation`,
`/platform/site-content`, `/platform/site-content/home`, `/plan-coupon`, `/plan-coupon/1`,
`/super-admin/lynomia-integration`, `/platform/verification`, `/platform/approvals`,
`/platform/incidents`, `/platform/operations`.

Tier B — shared chrome, operator content: `/dashboard`, `/plan`, `/plan/create`, `/plan/1/edit`,
`/plan-request`, `/stores`, `/stores/create`, `/users`, `/setting`, `/countries`, `/currency`,
`/modules/list`, `/modules/add`, `/profile`.

Tier C — modal fragments, opened on their parent screen rather than navigated to, because a direct
GET renders them against the browser's defaults with no chrome at all: `/users#create`,
`/plan-coupon#create`, `/plan-coupon#edit`, `/stores#user-create`.

### Merchant surfaces (10)

`/dashboard`, `/order`, `/product-list`, `/product`, `/customer`, `/finance`, `/product-brand`,
`/profile`, `/setting`, `/stock-reports`.

`/coupons` and `/support-ticket` were on this list and are **not**: both answer HTTP 404 on this
fixture, and a 404 page renders no admin chrome, so they were unmeasurable rather than clean. The
reason is recorded in the harness beside its surface list. `/finance` needed
`grant-dev-finance-permissions.php` before it answered anything but 403.

### What each set measured

| | operator before | operator after | merchant before | merchant after |
|---|---|---|---|---|
| cells measured | 124 / 124 | 124 / 124 | 40 / 40 | 40 / 40 |
| premise failures | 0 | 0 | 0 | 0 |
| unreachable | 0 | 0 | 0 | 0 |
| contrast findings | **48** in 3 groups | **2** in 1 group | **28** in 2 groups | **0** |
| target findings | not measured by this harness | not measured | **128** | **0** |

The 2 that survive the operator run are `a.alert-link` on `/modules/add` at 2.66:1 —
`rgb(120,148,198)` on `rgb(216,244,247)`, a **different** colour pair, present before the change and
out of this decision's scope. §6 of `README.md` records it.

---

## 4. Index

```
CAPTURE-MATRIX.md            this file
README.md                    the decision, the numbers, the change, three findings, how to reproduce
measure-shared-chrome.cjs    Instrument B: merchant contrast + per-control target census
capture-chrome-closeups.cjs  the close-up capture tool
verify-light-repoint.cjs     Instrument C: the light arm -- per-family ink + the --ss-onbrand probe
mutate-light-arm.py          the light arm's seven mutations, one rule body each, refuses on a
                             search string that does not match exactly once

logs/operator-before.txt     Instrument A, 124 cells, unmodified tree
logs/operator-after.txt      Instrument A, 124 cells, fix applied
logs/merchant-before.txt     Instrument B, 40 cells, unmodified tree
logs/merchant-after.txt      Instrument B, 40 cells, fix applied
logs/falsification.txt       both fix files reverted with `git checkout --`; the two Unit files re-run
logs/mutation-d25.txt        ONLY the D-25 override removed; which tests redden and which do not
logs/mutation-p0516.txt      ONLY the three target rules reverted; same
logs/restored.sha256         the restore, byte-for-byte

logs/light-repoint-before.txt  Instrument C, 16 cells / 44 family readings, tree at d93525831
logs/light-repoint-after.txt   Instrument C, 16 cells / 44 family readings, light arm applied
logs/mutation-light.txt        the light arm's seven mutations, each applied and restored
logs/falsification-light.txt   the light arm reverted with `git checkout --`; the Unit file re-run
logs/restored-light.sha256     that restore, byte-for-byte

before/operator/   124 png   after/operator/   124 png     26 MB each
before/merchant/    40 png   after/merchant/    40 png      9 MB each
before/closeups/    40 png   after/closeups/    40 png      2 MB each, + READINGS.txt
before/light-extension/ 24 png   after/light-extension/ 24 png   the light arm; byte-identical pairs
```

**How to reproduce the light arm**, with the admin served from this worktree at
`127.0.0.1:8899`, `APP_DEBUG=false` and `DEBUGBAR_ENABLED=false`:

```
git checkout -- public/css/store-syria-ds.css      # the `before` tree
node verify-light-repoint.cjs --label before --out before/light-extension
#   re-apply the light arm, then
node verify-light-repoint.cjs --label after  --out after/light-extension
cmp the two directories: 24 identical, 0 differing
```

**408 images, 74 MB, every one of them unaltered.** That is heavier than this repository's other
evidence directories (`phase-3/evidence/m2b-stylique-2026-11-12` is 21 MB,
`phase-6/evidence/gap-179-superadmin-ux` is 11 MB) and it is a deliberate choice rather than an
oversight: this change touches every screen in the product, the owner's decision asks to see the
before and the after, and quantising or down-scaling a capture to save disk would hand a reader an
image that is not what the browser drew. The numbers in this slice are all measured live by the
harnesses and none of them is read off a PNG — but a capture that has been through a lossy
transform is no longer the thing it is evidence of, and this project has enough recorded cases of a
measurement that photographed something other than it claimed.

If the committed size has to come down, the operator full-page pair (52 MB of the 74 MB) is the set
to argue about: it is the least-read artifact, and `logs/operator-before.txt` and
`logs/operator-after.txt` carry its per-surface numbers and a SHA-256 prefix per capture. The 80
close-ups are the set a person actually reads and should be the last to go.
