# Capture matrix — `D-25` + `P05-16`, 2026-11-30

Every capture in this directory, what it is, and the reading taken in that cell. **`APP_DEBUG=false`
on every run**, asserted per cell rather than assumed: both harnesses count `.phpdebugbar` /
`#phpdebugbar` roots in the document and treat a non-zero count as a **premise failure**, so a run
taken on a debug-on instance cannot quietly add findings. Every cell reported `debugbar=0`.

> **OWNER VISUAL ACCEPTANCE HAS NOT OCCURRED.** This file says what each capture is. It records no
> acceptance of any of them.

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

logs/operator-before.txt     Instrument A, 124 cells, unmodified tree
logs/operator-after.txt      Instrument A, 124 cells, fix applied
logs/merchant-before.txt     Instrument B, 40 cells, unmodified tree
logs/merchant-after.txt      Instrument B, 40 cells, fix applied
logs/falsification.txt       both fix files reverted with `git checkout --`; the two Unit files re-run
logs/mutation-d25.txt        ONLY the D-25 override removed; which tests redden and which do not
logs/mutation-p0516.txt      ONLY the three target rules reverted; same
logs/restored.sha256         the restore, byte-for-byte

before/operator/   124 png   after/operator/   124 png     26 MB each
before/merchant/    40 png   after/merchant/    40 png      9 MB each
before/closeups/    40 png   after/closeups/    40 png      2 MB each, + READINGS.txt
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
