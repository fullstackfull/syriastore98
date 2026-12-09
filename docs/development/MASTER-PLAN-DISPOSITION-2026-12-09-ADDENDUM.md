# Master Plan — individual processing of the 109 partials (2026-12-09 addendum)

**Date:** 2026-12-09 · **Prepared by:** engineering (assistant) · **Status:** engineering
disposition from existing evidence plus per-row code verification. **Nothing here is an approval, an
acceptance, or an attestation, and no assistant may record one.** This addendum does not rewrite any
asserted figure; `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and `MasterPlanTraceabilityCountsTest`
remain authoritative (209 verified / 109 partial / 0 not-implemented at this head).

It extends `MASTER-PLAN-DISPOSITION-2026-12-08.md`, whose §3 said the **one** genuinely-buildable
open engineering residual was `GAP-1400`. The owner's directive to *"process ALL 109 partially
implemented requirements individually … do not assume a passing test proves the requirement is
implemented"* was carried out, and it found that §3 undercounted. This addendum records the method,
the finding, and the exact disposition of each buildable residual.

## Method

All 109 `PARTIALLY IMPLEMENTED` rows were read individually — five read-only assessment passes over
the whole set, keyed on each row's own most-recent dated `Next action`/`Gap` bullet, classifying each
residual as buildable-now-by-engineering or blocked (owner decision / human acceptance / production /
data-gate / Flutter). **Every candidate the passes flagged as buildable was then verified against the
actual code**, because a row can go stale — and one had: see CUST-005 below. Owner-reserved
boundaries (CLAUDE.md §2: prices/payments/stock/business-rules, persistent migrations, credential
rotation, public-API compatibility) were applied as hard disqualifiers.

## Finding

The overwhelming majority of the 109 are genuinely blocked, which **corroborates** the 2026-12-08
disposition: residuals are owner decisions (the `D-N..`/`J..` registers), human visual/linguistic
acceptance, production-only execution (incident #120, restored replica, memory-bound capture), or
data gates. No approved **product** requirement was found both unblocked and unimplemented. What the
individual pass added over the aggregate is a small set of **buildable engineering residuals** that
§3 had collapsed to one.

## The buildable residuals, each with its disposition

| id | residual | disposition |
|---|---|---|
| `P2.5-G-03` | the 30 record-less evidence directories in phases 02–06 were exempted historically but **not ratcheted going forward** ("nothing stops the 30th"; engineering, no owner decision) | **BUILT this wave** — `tests/Unit/Ui/EvidenceRecordsAcrossPhasesTest`, both directions, bite-tested |
| `CUST-005` | the row's item-14 bullet read "STILL OPEN AND NAMED: Utility's abandoned-favourites mailer reads `Wishlist::where('customer_id', …)` with no store limb" | **ALREADY FIXED** — `Utility::replaceVariables()` carries `->where('store_id', $store->id)` on both reads (closed 2026-12-06, latent/never-live). The row's line was **stale prose**; corrected in place this wave |
| `P04-P2-03` | `P4-F069`'s module-pricing arithmetic (ProductPricing/WholesaleProduct rewrite the cart line price in both basket readers) has no coverage; premise built, the sibling `Price002WholesaleTierLayerMeasurementTest` already loads the module | **BUILDABLE (a test, in-authority)** — deferred to a focused follow-up because the row itself warns "a module-pricing test built without those premises is worse than none"; must be bite-tested for real coverage, not shipped at the tail of a broad change |
| `P05-GATE-01` | "reconcile the plan's §0 gate table so it agrees with itself" + "the Benefit verification branch behind a test seam" | **PARTLY PAYMENTS-RESERVED** — reconciling the gate table asserts the status of payment/refund/reconciliation gates (F127-full/F128/F046), and the Benefit branch is a payment-capture path. Deferred; not an autonomous edit |
| `INV-006` | show the already-stored, already-decided pre-order promised date to the shopper on product page / basket / checkout (storefront display of existing data) | **BUILDABLE product work** — deferred to a focused storefront follow-up (four theme layouts + bilingual + contrast, per CLAUDE.md §6), verify-then-build |
| `P04-P6-05` | build the `midtrans` refund rail on the established injected-API pattern (five rails already built) | **PAYMENTS-MATERIAL** — escalated for independent payment review / owner confirmation rather than built autonomously; go-live is `J261`'s (which gateways are contractually live) |
| `P01-E1` | per-site ownership classification of the 148 declared bare-key `Product`/variant resolution sites | **LARGE per-site review**, not a discrete guard; its going-forward census ratchet (`BareKeyProductResolutionCensusTest`, 148/28) already exists. Deferred |
| `P2.5-F-02` | continue premium composition redesign on named surfaces | **OPEN-ENDED** quality work whose visual/Arabic acceptance is a separate human state. Not a discrete buildable |
| `GAP-1400` | wire the bare test-class citation census as a CI gate | **LARGE triage** — the instrument reports 155 phantom bare-citations (44 in source/test docblocks, 226 in docs); a zero-findings gate requires triaging all 155 across historical/frozen docs (risking a 155-entry parking list). Deferred to its own focused slice, per §3 |

## What this wave (`claude/mp-wave2-governance-gates-*`) delivers

1. `P2.5-G-03` cross-phase evidence-record ratchet (new Unit test, bite-tested both directions).
2. `CUST-005` stale-line correction in the traceability matrix (the mailer store limb is present).
3. This addendum.

No asserted figure moves; no status label is promoted (promotion is the integrator's/owner's). The
deferred items are sequencing decisions for subsequent PRs, **not** owner deferrals and **not** a
scope reduction — every row keeps its own disposition.
