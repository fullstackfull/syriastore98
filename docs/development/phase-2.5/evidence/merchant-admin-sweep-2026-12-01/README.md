# The merchant admin, swept in four combinations — 2026-12-01

`tools/measure-merchant-admin-sweep.cjs`, **61 surfaces × 4 combinations = 244 of 244 cells
measured**, 0 premise failures, 0 renderer crashes. This directory is the evidence for three
Phase 2.5 rows whose remaining limb was a measurement — `P2.5-F-04`, `P2.5-B-02` and the
cross-phase accessibility obligation — and the full disposition is
[`../../PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md`](../../PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md).

## What the run was

| | |
|---|---|
| `APP_DEBUG` | **off**, and asserted per cell: `debugbarRoots` must be 0 or the cell fails its premise |
| principal | `merchant@example.test`, `users.type = admin`, store 1 |
| combinations | `light-en`, `dark-en`, `light-ar`, `dark-ar` — the theme and the direction are written SERVER-SIDE by `phase-2/tools/set-admin-preview-state.php`, because the admin theme is a setting and Playwright's `colorScheme` emulation changes nothing |
| port | **8931**, not the default 8899. A lane once measured 8899 and got another worktree's server; `serve-dev.sh` now takes `PORT` and prints the document root it serves |
| document root | verified before the run: `/assets/css/style.css` 5602 rules, `style-dark.css` 5615, `rtl-style-dark.css` 5610, `/css/store-syria-ds.css` 817 — all `200 text/css`. With the wrong root every sheet answers 200 as `text/html` and parses to ZERO rules, and a completely unstyled page reports "0 contrast failures" |
| instrument | the compositing text-node walk, reused in substance from `measure-shared-chrome.cjs` ← `measure-superadmin-premium-live.cjs` ← `census-low-contrast-text.cjs`. `.phpdebugbar` is excluded **by ancestor** as a second line of defence |

## Results

| | before (2026-11-02) | after (2026-12-01) |
|---|---:|---:|
| cells measured | 46 of 244 | **244 of 244** |
| premise failures | 198 | **0** |
| renderer crashes | 0 | 0 |
| contrast findings | **266**, in 25 colour-pair groups | **0** |
| nameless-control findings | 167 | **0** |
| small-target findings (44px floor) | 1036 | 4293 |

The before figures are over 46 cells and the after figures over 244, so only the contrast column
is a like-for-like verdict — 266 findings against 0 is a verdict either way, since a clean run over
FOUR times as many cells cannot be an artefact of coverage. The nameless and small-target columns
are counts of findings, not rates, and are reported as such rather than normalised.

**The before run measured only its `light-en` pass, and that is a fact about the 2026-11-02 tree,
not a harness failure.** Its 198 premise failures are three populations, each reported by name in
`before/run.log`:

- every **dark** cell failed with `data-ss-theme=null`, a light `bodyBg` and
  `mainStyle=…/style.css`: the merchant admin had **no server-side dark theme at all** at that
  commit;
- every **Arabic** cell failed with `dir=ltr`: that layout did not derive the direction from the
  user's language, which the current one does;
- 15 surfaces answered 404, 500 or a redirect because they **did not exist yet**.

The harness refused to measure a cell it had mislabelled rather than reporting a "dark" reading of
a light page — which is the failure mode `--skip-state` exists to demonstrate.

**`/deliveryboy` failed `empty content landmark (innerText 0, textContent 0)` on the before side**,
in its own right. That is the blank screen this lane fixed on 2026-11-30, measured independently at
the earlier commit and absent after.

## P2.5-F-04 — the control inventory

`control-inventory-per-surface.md` is the per-surface table: controls before, controls after,
visible before, visible after, lost, added. Exact counts, every surface, no percentage and no
sample. `control-inventory-diff.txt` adds the named losses; `control-inventory-all-levels.txt`
adds the two reported-but-not-gated levels.

    surfaces on both sides     46
    surfaces only in before    0
    surfaces only in after     15
    controls before (total)    1802
    controls after  (total)    1881
    surfaces that lost one     7   (CAPABILITY level -- the gate)

All seven are dispositioned from source and from live renders in the report; none is a lost
merchant capability. `diff-control-inventory.py` gained the three key levels during this work
because the exact key is the right measurement and the wrong comparator: it called 38 of 46 shared
surfaces "lost a control", and not one was.

## P2.5-B-02 — the per-capture assertions

`after/*.assert.json` — **244 sidecars**, one per capture, each holding the landed route, the HTTP
status, the document title, the `h1`, the content landmark's selector, both text lengths, the first
140 characters of what it actually said, the theme/direction/language the page reported, the body
background, the stylesheet that painted it, and the `.phpdebugbar` root count.

    php docs/development/phase-2.5/tools/verify-capture-assertions.php <dir>
    captures found 244   sidecars found 244   sidecars judged 244   with findings 0   PASS

**The 244 PNGs are not committed.** They are 42 MB of full-page screenshots and they regenerate
from one command; the sidecars are the artefact the row asked for and they are 976 KB. Say so
rather than commit 42 MB without the owner's word — and the gate above was run over the PNGs and
the sidecars together, in this session, before the PNGs were dropped.

## Reproducing

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh      # leave running; prints its docroot
node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
     --discover --base http://127.0.0.1:8931 --out <dir>      # -> surfaces.json
node docs/development/phase-2.5/tools/measure-merchant-admin-sweep.cjs \
     --base http://127.0.0.1:8931 --surfaces-file <dir>/surfaces.json --out <dir> --label after
php  docs/development/phase-2.5/tools/verify-capture-assertions.php <dir>
python3 docs/development/phase-2.5/tools/diff-control-inventory.py <before>/measurements.json <after>/measurements.json
```

The **before** side is the read-only historical checkout at `/home/user/wt/prem-before`
(`20c3ad1fc`, 2026-11-02), served on its own port with `--repo` still pointing at this tree so the
same state tool and the same fixture database drive both sides.

## What this run does NOT answer

- **4293 small-target findings against the 44px floor, in 121 distinct signatures.** 656 of them,
  in **15** signatures, are under WCAG 2.5.8's 24px AA floor as well; the rest sit between 24 and
  44px. The largest are row-selection checkboxes (`input.select-row`, 152 on 11 surfaces) and
  inline links (`a.ss-link`, 92 on 5). Raising 15 signatures is a table-density decision, not a
  defect fix, and it is reported rather than silently fixed or dropped.
- **An async table body is not in the DOM at `load`.** The sweep waits for `load` and DataTables
  fetches its rows afterwards, so a status badge inside a DataTable column is not measured here.
  That is exactly what `shoot-fragments.cjs` covers, and it is where the two dark-mode contrast
  defects of 2026-12-01 were found — see `../frag-unfiltered-2026-12-01/`.
