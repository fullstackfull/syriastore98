# The fragment harness, run UNFILTERED — 2026-12-01 (`P2.5-G-03`)

`tools/shoot-fragments.cjs` with **no `--only`**, which is what `P2.5-G-03` asked for:

> Run the fragment harness unfiltered once and commit the full measurements.json, or restate those
> 23 rows' evidence as captures-only.

**It is reproducible, and this is the full record.** 27 of 29 declared surfaces, **107 captures,
107 sidecars, 0 capture-assertion findings**, and a `measurements.json` that records all 27 — not
one, which is what `../web-closure-frag-2026-11-10/after/measurements.json` holds.

    FRAGMENTS CAPTURED: 27 of 29
    FINDINGS: 43  {"premise":9,"latin":34}

    php docs/development/phase-2.5/tools/verify-capture-assertions.php <this dir>
    captures found 107   sidecars found 107   sidecars judged 107   with findings 0   PASS

## The two surfaces that are NOT captured, by name and by reading

Neither is a harness failure; both are reported with the measurement that caused them, four times
each (once per combination), in `measurements.json` and in `run.log`:

| surface | the reading |
|---|---|
| `customer-status-guest` | `container #customer-table td:has(.ss-badge__dot) is not in the DOM` — the fixture holds no guest-customer row carrying that badge |
| `flash-sale-status-cell` | `landed on /customer, asked for /flash-sale` — the FlashSale module is not activated for this merchant, and CLAUDE.md records that an unactivated module's gate answers a redirect at HTTP 200 |

So the honest disposition for the 2026-11-10 directory's 29 surfaces is: **27 evidenced by a
machine-readable record, 2 captures-only with a named reason** — not "6 evidenced and 23 attested".

The ninth premise finding is one refused screenshot on `variant-panels-rebuild`
(`Clipped area is either empty or outside the resulting image`), which the harness correctly
records as a premise failure and does NOT count as a captured combination — the fix that made a
refused screenshot visible instead of silent is recorded in the 2026-11-10 README §3.

## The 34 `latin` findings are the fixture's own product data

`Soaps`, `Homeware`, `Linen Tea Towel Set`, `S-Natural`, `M-Indigo`, `Indigo`, `Probe account` —
Latin-script words in the Arabic UI because that is what the fixture's categories, products and
variant options are called. The 2026-11-10 README already dispositions these; nothing here changes
that reading.

## What the unfiltered run FOUND that no filtered run had

Four contrast findings, in dark mode, on two surfaces, in both languages:

    order-note-author / en-ltr-dark   1.8:1 needs 4.5   button.btn-badge…  "Status : Pending"
    order-note-author / ar-rtl-dark   1.8:1 needs 4.5   button.btn-badge…  "الوضع : معلق"
    order-view-modal  / en-ltr-dark   2.5:1 needs 4.5   a.btn.btn-sm.btn-success  "Edit Order"
    order-view-modal  / ar-rtl-dark   2.5:1 needs 4.5   a.btn.btn-sm.btn-success  "تعديل الطلب"

Both are fixed, and the captures in this directory are from the run AFTER the fix, which reads 0
contrast findings. The analysis — two Phase-2.5 repairs colliding, with the winning rule read from
the browser's own cascade rather than inferred — is in
[`../../PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md`](../../PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md)
and pinned by `tests/Unit/Ui/OrderStatusBadgeOwnsItsColourPairTest.php`.

That is the argument for the unfiltered run on its own: the 23 surfaces whose record had been
overwritten were not merely unrecorded, they were unmeasured against the CURRENT code, and two of
them were failing.

## A FRAGMENT BEFORE/AFTER, added 2026-12-01 — `before/`

The `P2.5-F-04` row's next action asked whether a before/after inventory of the FRAGMENT surfaces
was wanted as well. **It is possible, it is here, and the expectation going in was wrong.** The
guess was that most container selectors would not exist on the 2026-11-02 tree because Phase 2.5
added them. Measured: **26 of 29 fragment surfaces capture on that tree**, because the containers
are mostly host and Bootstrap selectors rather than Phase-2.5 additions. Running it was cheaper
than reasoning about it, and the reasoning was wrong.

| | before (`20c3ad1fc`, 2026-11-02) | after (this branch) |
|---|---:|---:|
| surfaces captured | **26** of 29 | **27** of 29 |
| contrast findings | **84** | **0** |
| nameless-control findings | **168** | **0** |
| `latin` findings (fixture product data) | 244 | 34 |
| premise findings | 12 | 9 |

The before side's contrast findings cluster just under the floor — `4.46:1`, `4.41:1` on the
finance alert boxes, `4.26:1` on three `.btn-danger` submits, `4.13:1` on the preview panel's
definition terms — which is the family a reviewer's eye passes and a harness does not.

**THIS IS NOT A CONTROL INVENTORY.** `shoot-fragments.cjs` records findings, not `controlKeys`, so
there is no before/after count of controls per fragment and none is claimed. What this is: an
accessibility and contrast before/after over 26 fragment surfaces.

### AND IT IS THE BEST DEMONSTRATION SO FAR THAT `P2.5-B-02` WORKS ON REAL EVIDENCE

The first before run produced all four combinations — 104 captures — and the capture-assertion gate
**refused 78 of them**, with the reason:

    52  theme-mismatch: claims dark, data-ss-theme read null
    52  lang-mismatch:  claims ar, the document read en
    52  dir-mismatch:   claims rtl, the document read ltr

The 2026-11-02 tree has no server-side dark theme and does not derive direction from the user's
language, so three of its four "combinations" are the same light LTR English render under three
other filenames. **A matrix whose gate is file existence would have accepted all 104 as
four-combination proof** — which is exactly the failure `P2.5-B-02` was built for, caught here on
evidence nobody had suspected.

So `before/` keeps the **26** captures that are what they say they are, and the 78 refusals are
recorded here and in `before/run.log` rather than in the directory. `measurements.json` is the full
unfiltered record of all four passes either way.

## Reproducing

```bash
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh      # leave running
node docs/development/phase-2.5/tools/shoot-fragments.cjs --base http://127.0.0.1:8931 --out <dir>
php  docs/development/phase-2.5/tools/verify-capture-assertions.php <dir>

# the BEFORE side, against the read-only 2026-11-02 checkout on its own port
node docs/development/phase-2.5/tools/shoot-fragments.cjs \
     --base http://127.0.0.1:8932 --repo /home/user/wt/prem --out before
```

The two seeding scripts the 2026-11-10 README names were **not** re-run: the fixture already holds
their rows (`store_order_financials` 62, `store_withdrawals` 3, `order_notes` 59,
`store_wallets` 1, all read from `database/p2dev.sqlite` before the run), and re-running them would
have added duplicates rather than restored a state.

`shoot-fragments.cjs` needed one fix before it could run at all: it boots the framework through
`php -r` to encrypt a fixture order id, there is no `.env` in this repository, and the first
unfiltered attempt died with `MissingAppKeyException` and then reported "no fixture order
resolved" — which reads like a fixture with no orders rather than a harness with no key. It now
passes `APP_KEY` from the tracked `.env.testing`, whose value is an all-zeros placeholder.
