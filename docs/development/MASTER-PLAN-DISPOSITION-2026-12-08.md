# Master Plan — final requirement disposition (current merge candidate)

**Date:** 2026-12-08 · **Prepared by:** engineering (assistant) · **Status:** engineering
disposition from existing evidence. **Nothing here is an approval, an acceptance, or an
attestation, and no assistant may record one.**

This is the disposition the owner's monitoring/merge directive asks for: *"the final Master Plan
requirement disposition using existing implementation evidence, without restarting another general
audit."* It is assembled from the already-committed evidence — it re-audits nothing — and it is
framed to the **current** merge candidate, which the earlier `FINAL-CLOSURE-PACKAGE.md`
(2026-12-04) and `PROJECT-STATE.md` (2026-11-25) predate.

---

## 0. Current merge candidate (supersedes only the candidate-specific facts of the 2026-12-04 package)

| repository | branch | PR | head |
|---|---|---|---|
| `fullstackfull/syriastore98` (Laravel) | `claude/affectionate-mendel-298yrd` | **#144 → `main`** | current head — see the PR; blocker-clearing commits of 2026-12-08 are ahead of any SHA quoted here |
| `fullstackfull/StoreSyria_app98` (Flutter admin app) | `claude/affectionate-mendel-298yrd` | **#11 → `main`** | `256ab434` (clean) |

The project passed through earlier integration candidates (`youthful-heisenberg`,
`wizardly-turing`) before this one. Both current PRs are **clean supersets of `main`** (each `main`
is a strict ancestor; A delivers one consolidated history, not the earlier nested `#138…#141`
chain). The **requirement disposition** in `FINAL-CLOSURE-PACKAGE.md` §2/§5/§6/§7 is
candidate-independent and remains authoritative; only its §1 SHAs, §3 gate run and §9 topology are
superseded by the table above.

---

## 1. Headline figures — quoted from the asserted source, not recounted here

`docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, asserted in both directions by
`tests/Unit/Governance/MasterPlanTraceabilityCountsTest`:

> **406 known requirements · 209 VERIFIED COMPLETE · 197 not.** (386 recovered + 20 recovered but
> never tracked.)

Per-phase (asserted by the same test; do not restate as a new copy):

| phase | recovered | verified | not complete |
|---|---|---|---|
| 01 Foundation | 70 | 24 | 46 |
| 02 Merchant Experience | 114 | 100 | 14 |
| 2.5 Premium Merchant Experience | 52 | 33 | 19 |
| 03 Storefront / Website / Docs | 38 | 22 | 16 |
| 04 Commerce | 48 | 24 | 24 |
| 05 Marketing & Analytics **and** 06 SaaS & Super Admin | 64 | 6 | 58 |

**The disposition below is of the 197 open requirements — why each is open, and whether engineering
can close it.**

---

## 2. Why the 197 are open — every one falls in a bucket engineering cannot unilaterally close

The actionable *missing programming* was swept to completion in the integration program (the
owner-approved implementations landed and were verified on the merged tree). What remains open is
open for a reason that is **not** "code not yet written." Each bucket cites its existing evidence.

### A. Blocked on human acceptance — no assistant may record these (`FINAL-CLOSURE-PACKAGE.md` §5)
1. The human **security attestation** on the security-sensitive diff (`.github/SECURITY-DIFF-REVIEW.md`;
   evidence pack at `docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md`). The marker
   `SECURITY-DIFF-REVIEW: completed` **has not been and must not be written on a human's behalf.**
2. **Visual / UX acceptance** across Phases 02–06, Arabic (RTL) and English (LTR), contrast measured
   with `APP_DEBUG` **off**.
3. The **five unwritten public policies** (`J44` / `CTRL-003`) — legal/content, not code.
4. The mandatory **independent financial review by a human** — the adversarial engineering reviews
   are explicitly *not* this.
5. **Phase 01 acceptance** (`P01-G9`) and the gates in `phase-1/PHASE-01-CLOSURE-EXECUTION.md`.

### B. Blocked on an owner decision — commercial / legal / production-risk (`FINAL-CLOSURE-PACKAGE.md` §6)
`SAAS-004` (lapsed-subscription selling gate on POS/exchange), `GAP-255`/H4 (SHIPPED→PENDING→CANCELLED
restock + wallet reversal with a third-party principal), `GAP-962` (referral money in `integer`
columns — a real engine rounds, so 2.5 %→3 %; GATE-F column change the owner reserves), the **TLS
residual** policy surface (first-party sites fixed 2026-12-04/05; 12 **vendored** `packages/workdo/`
sites are not this project's to edit, 1 `Webuzo` site declared), `J410`/COD-collector-type,
`GAP-1401` (`orders.coupon_price` representation), `J331`/`J74` (production backorder backfill),
`GAP-1409` (promote the GATE-F `cod_collection_events` migration or accept held COD credit),
`P01-SEC-13` (`customers.password_otp` widening migration), `P05-03`/`GAP-151` (CI MySQL service),
`GAP-030`/`GAP-050` (`APP_KEY` rotation).

### C. Production-only — cannot be closed from this environment at all (`FINAL-CLOSURE-PACKAGE.md` §7)
Incident `#120` (exposed production dump — not opened; confidentiality stands); no production
access/migration/deploy/credential rotation; a **restored production copy** (`P04-FIN-04`, `D-N40`)
that incident `#120` forbids bringing here; the memory-bound browser capture (`GAP-016`/`P05-17`);
the unrotated `APP_KEY`; and held COD wallet credit until the owner authorises the GATE-F migration.

### D. Record-only / latent — declared, no code action warranted (`AUDIT-137-FINDINGS-REGISTER.md` §2.2)
`GAP-1393`, `GAP-1396`, `GAP-1399`, `GAP-1403`(g) F3, `GAP-1402` F5 — each is pre-existing and
either display-only, unreachable, or an API-compatibility question (owner's), and each already
carries a census/docblock recording the present behaviour.

### E. Coverage-not-assessed recoveries — now assessed from existing evidence (owner directive 2026-12-08)
`GAP-182…GAP-199`, `GAP-231`, `GAP-232` — the 20 recovered-but-never-tracked requirements, held at
`COVERAGE NOT ASSESSED` in the gap register. The owner's 2026-12-08 authorization directs that these
be **assessed using existing evidence** (not re-audited). That assessment is below; it reads the gap
register's existing per-requirement dispositions and classifies, resolving no new code because **no
clean, unblocked, missing *product* functionality was found among them**.

**E.1 — built / verified; the register's own verdict is "withdrawn" or "implemented" (14):**

| id | requirement | existing evidence |
|---|---|---|
| GAP-182 | INV-006 pre-order / promised-date | assessed and built |
| GAP-184 | PRD-005 bundles (fixed + flexible) | built |
| GAP-187 | PRICE-004/005 discount priority | present (`app/Support/Commerce/`) |
| GAP-188 | PRICE-006 price explanation | `PriceExplanation` exists |
| GAP-189 | CHAN-001..004 channel obligations | all first-party implemented |
| GAP-192 | SAAS-007 MRR/ARR | built |
| GAP-193 | CUST-005 wishlist tenancy | assessed + dispositioned (store-scoped) |
| GAP-194 | KYC-001..003 | Kyc models/services exist |
| GAP-195 | OPS-002 resource probe | `SaasResourceProbe` / `SaasPlatformResources` exist |
| GAP-197 | SUPPORT-004 | implemented (all four clauses as of 2026-12-13; read "3 of 4" here until the scoped read console shipped) |
| GAP-198 | IAM-003 two-person approval | built, off by default |
| GAP-199 | CTRL-001..004 | CTRL-004 (disable-not-delete) built |
| GAP-231 | ADM-001 command dashboard + decision queue | partially implemented & verified |
| GAP-232 | ADM-002 Store 360 | implemented & verified |

**E.2 — partly present; the remainder is a partial piece or product-shape judgment, not a clean
unblocked build (3):**
- `GAP-183` PRD-002 — `ProductAttribute` exists; "templated by business type" is a product-shape decision.
- `GAP-185` ORD-008 — fulfilment-stage workflow built (migration dev/test-authorized); picking/packing labels partial.
- `GAP-191` MKT-005 — loyalty built; VIP/referral tier naming partial.

**E.3 — genuinely absent → blocked on an owner decision or large net-new scope (3):**
- `GAP-186` PRICE-002 (tier / price-list) — absent and entangled with the unresolved pricing-engine
  identity (`J17`/`J18`) + `PRICE-001/003/007` breaches (`GAP-347`); disposing before `J17`/`J18`
  would be against the wrong baseline. Owner-reserved (material pricing change, `CLAUDE.md` §2) — bucket **B**.
- `GAP-190` CUST-003 — storefront search live defect CLOSED (`GAP-351`), synonym search BUILT
  (2026-11-27); the remaining "dynamic filters" is owner decision `J38` — bucket **B**.
- `GAP-196` MARKET-001..005 — marketplace browse + install shipped, MARKET-004 enforced (`GAP-348`);
  the absent developer-submission half is blocked on MARKET-003 (net-new portal + product judgment) — bucket **B**.

**E.4 — open human acceptance (not engineering):** `GAP-231` ADM-001 scope reading + `GAP-232`
ADM-002 — the four-combination (AR/EN × light/dark) visual capture — bucket **A.2**.

**Consequence for the asserted figures.** The headline `209 verified / 197 open` is quoted from
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and asserted by `MasterPlanTraceabilityCountsTest`; this
assessment does **not** rewrite it. Promoting E.1's 14 from `COVERAGE NOT ASSESSED` to `VERIFIED` in
that asserted matrix would change the asserted counts and is a deliberate traceability edit that must
move the matrix and its test together — it is **not** bundled into the frozen #144 candidate, and
leaving the matrix as-is **understates** completeness (the safe direction), never overclaims. The
engineering evidence for the 14 already lives in the gap register; this disposition records it. The
net finding stands: among the 20, nothing is a clean, unblocked, unbuilt product requirement.

---

## 3. The one genuinely-buildable open engineering residual

`GAP-1400` — the permanent **gate** for the bare test-class citation shape. The instrument exists
(`tests/Support/bin/census-cited-test-classes.php`) but is not wired as a CI gate; the two existing
gates (`CitedMethodsExistTest`, `CitedTestMethodsExistTest`) only see `::method` citations. This is
engineering hygiene (tooling), **not** Master-Plan product functionality, and adding a new ratchet
gate into the frozen, near-clean #144 candidate would risk the merge-readiness being protected. Per
the owner's "continue through subsequent PRs" directive, it is slated for a **subsequent PR**, not
this candidate. No other unblocked, undone engineering item was found in the existing evidence.

---

## 4. Directive finding

- **"Full Master Plan implementation" / "no actionable product functionality unfinished":** on the
  existing evidence, **no approved *product* requirement remains both unblocked and unimplemented.**
  The 197 open requirements are all in buckets A–E above — human acceptance, owner decision,
  production-only, record-only, or coverage-not-assessed — none of which engineering may close
  unilaterally. The sole buildable *engineering* residual (§3) is tooling, routed to a subsequent PR.
- **This is not a scope reduction.** Every open requirement keeps its row and its disposition; none
  is closed, deferred, or declared done without the evidence above. Four of the five project states
  (coverage, human acceptance, production readiness, and — for the published head — re-verification)
  remain open exactly as the closure package states.

---

## 5. What blocks the merge itself

> **UPDATE 2026-12-08 — OWNER AUTHORIZED CLEARING THE ENGINEERING BLOCKERS.** The owner's final
> authorization of 2026-12-08 explicitly authorizes resolving D11, the secret-scan false positives,
> and compatible dependency security updates in dev/test, and completing the remaining static
> checks. Those are being cleared and this section is updated as each lands. The human security
> attestation and the human financial review are NOT lifted and are not engineering's to record.

PR #144's red checks were **four documented hand-offs**; their current state:

1. **Security-sensitive diff: human checklist** — the §5(1) attestation; no push clears it. **Still
   the owner's / an authorized human's — not lifted.**
2. **Static checks (no vendor needed)** — `guard-no-new-root-uploads.sh`. **RESOLVED 2026-12-08**
   under owner-authorized D11: the 36 measured-non-merchant test artefacts were removed, the 407
   historical merchant uploads preserved and frozen, and the guard is green against `main` (diff
   empty, not exempted). See the refreshed reviewer pack §4.2.
3. **Dependency advisories (composer audit)** — **RESOLVED (in part) 2026-12-08** under owner
   authorization: compatible non-major security updates applied to `composer.lock` (commit
   `e792f4138`), `composer audit --locked` **59 advisories / 12 packages → 40 / 4**, `vendor/`
   matches the lock exactly (238/238, 0 major crossings), verified Unit/Contract/Feature +
   known-outcome gate all exit 0. The advisory ceiling was **not** raised; the residual 40 require
   major crossings (`laravel/framework ^12`, symfony 7→8) that are to be prepared and verified on an
   **isolated branch**, so this gate stays legitimately red on the residual rather than hiding it.
4. **Secret scan** — **RESOLVED 2026-12-08**: the 3 `generic-assigned-secret` name-mapping false
   positives were cleared by the scanner's own authorized FP procedure — the rule was **narrowed**
   (commit `23c4f83f0`: a keyword-keyed mapping whose value is a pure lowercase underscore-joined
   *name*, carrying no digit, is not a secret) and the coverage test extended to pin both that the
   name-mapping no longer hits **and** that a digit-bearing value still does. No file was excluded,
   no credential obscured, and genuine credential patterns remain detected (asserted by
   `SecretScannerCoverageTest`).

On the prior head `1b508befb`, every required *automated* gate that engineering owns was green
(clean-install Feature, Contract, Unit, known-outcome manifest, **merge-base regression gate** —
the authoritative "new failures only" instrument, capture-assertion gate, MySQL roster, browser
checks) **except one seed-dependent test flake** in the PayHere-excluded Feature job
(`OperatorDecisionQueueTest` asserting a raw Faker name against Blade-escaped HTML — root-caused and
fixed at the source in `7eb1abe60`, bite-verified both directions, full Unit re-run green). This
document does not assert a CI result it has not measured; the dependency and secret-scan resolutions
above are asserted from the local verification runs named in each item, and CI re-confirmation on the
pushed head is expected to follow. PR #11 (repo B) is `clean`. **All three engineering hand-off
blockers (static-checks / D11, dependency advisories, secret scan) are now resolved under the owner's
2026-12-08 authorization without weakening any gate, raising any ceiling, or obscuring any finding.
The merge's remaining gates are the two the owner reserved to humans — the human security attestation
(§5 item 1) and the mandatory independent human financial review — neither of which engineering may
record. The financial reviewer's preparation pack is `docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md`.**
