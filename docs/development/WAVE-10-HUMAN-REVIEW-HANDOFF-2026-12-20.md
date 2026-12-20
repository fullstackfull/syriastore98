# Wave 10 — human-review & owner-decision handoff (2026-12-20)

**Purpose.** Engineering completion is done and evidence-backed (see
`MASTER-PLAN-COMPLETION-TABLE-2026-12-20.md`). Everything that remains before a production release is
a **human review, an owner decision, an external dependency, or a production operation** — none of
which an autonomous session may perform. This document is the single actionable list of those gates:
who owns each, what it covers, the evidence already in place, the exact artifact to act on, and the
decision or action required. It **references** the standing register (`MASTER-PLAN-EXECUTION-TASKS.md`
§4) and the traceability matrix rather than restating them.

**Hard rules this handoff preserves (do not let any step below violate them):** no merge into `main`;
no bypass of H1, H2 or any mandatory merge gate; incident #120's `.git`+DB dump is never imported or
accessed; no secret/credential rotation or production migration without explicit owner authorisation.

## 0. Engineering baseline the reviewers inherit (all green, 2026-12-20)

| Gate | Result | Head |
|---|---|---|
| Laravel Unit | 11,011 passed / 1 skipped / 0 failed | `004c96a66` |
| Laravel Contract (Flutter API contract) | 326 passed | `004c96a66` |
| Laravel Feature | 23,295 passed / 0 failed / 0 skipped | `004c96a66` |
| Known-outcome / regression gate | exit 0, set matches manifest exactly | `004c96a66` |
| Flutter analyze / test | 0 errors / 3,561 passed / 0 failed | `e7523a8` |
| MySQL roster (tenant + money, MariaDB 10.11) | 133 passed / 0 failed | `004c96a66` |
| Branches | clean, feature == integration, pushed (both repos) | — |

Reviewers start from this known-good state; nothing below is blocked on more engineering.

## 1. Gate H1 — human security review  ·  owner: a human security reviewer

- **Covers:** the security-sensitive diff on the release branch (auth, tenancy, payments, token
  boundaries, request-input handlers).
- **Artifact / where to act:** `.github/SECURITY-DIFF-REVIEW.md` (the 18-item checklist) on **PR #154**
  (`fullstackfull/syriastore98`, open). The CI job *"Security attestation → Security-sensitive diff:
  human checklist"* is **red by design** and will stay red until the checklist is completed by a human;
  that red is the gate working, not a failure to fix.
- **Evidence in place:** the tenant/authz test suites and the `tenant-authz-reviewer` passes recorded
  per package; the MySQL tenant roster (133/0); `docs/security/P01-SECURITY-WORK-QUEUE.md`.
- **Action required:** a human completes the 18-item checklist on PR #154. Do not satisfy it in CI by
  any automated means.

## 2. Gate H2 — independent human financial review  ·  owner: a human finance reviewer

- **Covers:** money semantics not decidable by tests — `P04-COD-01` (COD collection), `P04-P6-03`
  partial-refund, `GAP-1425/1426`, and the `J24` FLOAT_PRECISION caveat withdrawal.
- **Evidence in place:** the money-path harnesses on real MariaDB (coupon caps, refund entitlement,
  settlement, COD collection), the analytics money roster (303 checks), and the per-finding
  dispositions in the gap register.
- **Action required:** an independent human confirms the financial behaviour and rules on the open
  money questions (see §6 for the owner money decisions they intersect with).

## 3. Incident #120 — database/.git dump  ·  owner: the owner + security

- **Covers:** `GOV-120`/`P1-SEC-40`, `P02-XC-04`, `P2.5-K-02`, `GAP-091`, `P01-RP-0`.
- **Rule:** the exposed `.git`+DB dump is **never imported or accessed** from any session. Remediation
  is credential rotation + incident handling, tracked under PR #120 independently.
- **Action required:** owner-led incident closure; not an engineering task.

## 4. Secret / APP_KEY / credential rotation  ·  owner: the owner (needs prod + auth)

- **Covers:** `GAP-030/050` (APP_KEY), `P01-RP-2`, `P01-LEDGER-ORD-09`, `GAP-034/036/040/041/048`.
- **Why deferred:** APP_KEY is in git history and unrotated; rotation is a production operation requiring
  owner authorisation and a re-encryption plan (see `docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` and the
  APP_KEY notes). Until rotated, `Crypt::encrypt()` is an encoding, not a control.
- **Action required:** owner authorises and performs rotation in production.

## 5. External dependencies — payment-provider sandboxes & production data

- **Provider sandbox credentials (externally blocked):** `P01-D4/G2/G3/G5/RP-3`, `P04-P5-02` (~42
  gateway types), `P2.5-J-02` (Shopify/Woo), `GAP-051/137/011/483/088`, plus the net-new WooCommerce
  write client `GAP-901/923`. **Action:** owner provides sandbox credentials, or accepts these as
  verified-on-connect; the code paths are built.
- **Production reads / restored replica:** `P04-FIN-03/FIN-04`, `P01-G6/RP-5`, `PRD-005`, `P05-GATE-01`,
  the `P01-LEDGER-*` read-only operator observations, `GAP-123/124/045/031`. **Action:** run the named
  read-only observations against a production-like replica (never incident #120's dump).
- **Persistent / production migration:** `P01-D3` (`cod_collection_events` / GATE F), `ORD-008`,
  `CTRL-001`. **Action:** owner authorises the migration run; Gate-F migrations are measured and
  production-safe (`docs/GATE-F-VERIFIED-SCHEMA.md`), but applying them is a production operation.
- **CI MySQL service:** `P05-03`(CI half) / `P05-GATE-01` / `GAP-151`. **Action:** owner decides whether
  to add a MariaDB service to CI so the roster runs there (the roster itself is green here, 133/0).

## 6. Owner product / money / pricing / scope decisions (~65)

Each is a decision only the owner can make; the engineering is built and waiting behind it. Grouped:

- **Report inclusion & analytics labelling:** D1/D2 (whether reports include unpaid/cancelled — the gap
  is stated in units by `verify-p0502-inline-chart-money`), `D-N35/N36` metric labels & inclusion rules,
  `J81` ranking rule, `J24` FLOAT_PRECISION, `P05-07/08/10/11/13/14/20`.
- **Catalogue / search:** `J36` (26 further `products` status predicates — held by a `<=24` bound),
  `J38` (Arabic synonym dictionary «مرادفات» + Persian/Urdu letter ruling).
- **Pricing / commerce:** `PRICE-001` engine consolidation, `P04-P4-02` (INV-007/`J170`), `P04-P8-03`
  (F074/F078), `P04-P9-01` (5 journey names), `P01-C1/C2/G4` cutover.
- **Token model:** `P02-K17`/`GAP-063` — the route→ability enforcement matrix + token lifetime + refresh
  path (enabling `CheckAbilities` is a permission-model change; see its roadmap row).
- **SaaS / support / ops / control / marketing:** `SAAS-001`, `OPS-003`, `CTRL-003`, `MARKET-001/002/003/005`,
  `SUPPORT-001/003/004/005`, field-help targets `P02-D9/I2/I4/I5`, content `P03-C-03/C-05`.

**Action required:** owner rulings, recorded in the Decision Register (`DECISION-ID-REGISTER.md`); each
cleared decision moves its row from Wave 10 into the relevant product wave.

## 7. Human visual / linguistic acceptance (~30)

Built surfaces awaiting a person's eyes (no engineering owed): `P02-K15/XC-02`,
`P2.5-H-03/H-04/I-02/A-04/F-02`, `P03-A-02/A-04/B-06/D-03/D-07` (storefront visual, native-Arabic,
human a11y), `P04-P4-03/P8-02/P9-02/GOV-01`, `P05-06/15/16` + the `P05-MKT-ANA` group, `P06-06`,
`ADM-001/002`, `SAAS-002/007`, `KYC-001/003`, `OPS-001`, `CTRL-002`, `SUPPORT-002`.

- **Evidence in place:** rendered-capture matrices per phase (`PHASE-03-COVERAGE-MATRIX.md` etc.),
  automated contrast/axe/keyboard harnesses green at the unit level, bilingual AR/EN gates.
- **Action required:** human visual + linguistic acceptance per the phase acceptance reports
  (`PHASE-0x-ACCEPTANCE-REPORT-AR.md`). A 200 with a byte count is not acceptance.

## 8. Owner-approved deferred (nothing owed now)

`P2.5-I-03/I-04/J-01/J-03/J-04`, `GOV-137`, `P05-22` — later-phase scope the owner already deferred.
No action until the owner schedules them.

---

**Sequencing suggestion (owner's to accept):** (1) H1 on PR #154 and H2 in parallel — they gate the
merge; (2) owner product/money decisions in §6, since several unblock §7 acceptance and the remaining
analytics rows; (3) external/provider and production operations in §4–§5 as part of the release runbook;
(4) visual/linguistic acceptance in §7. Only after H1 + H2 + the mandatory merge gates are satisfied by
humans does a merge to `main` become possible — and that merge is itself a human action, not this
project's.
