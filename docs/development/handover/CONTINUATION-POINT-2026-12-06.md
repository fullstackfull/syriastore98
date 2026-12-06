# STORE SYRIA — EXACT CONTINUATION POINT, 6 December 2026

Written when the weekly usage limit (resets **11 Dec, 14:00 UTC**) ended every lane
mid-slice. **Nothing is lost. Everything is pushed.** Start here, not from `main`,
and not with a new investigation.

---

## 1. Where the work is

| repository | integration branch | tip |
|---|---|---|
| `fullstackfull/syriastore98` | `claude/affectionate-mendel-298yrd` | `641bdd7a9` |
| `fullstackfull/StoreSyria_app98` | `claude/affectionate-mendel-298yrd` | `0da8cbf` |

`main` is untouched in both. Nothing has been merged to `main`; stages C–F of the
owner's 6 December directive were never reached.

### Lane branches — every one pushed, none merged except lane I and lane P

| branch | tip | state |
|---|---|---|
| `claude/p-a-bundles` | pushed | theme-view-finder memo guard; census 285/380 done, verification runs NOT done |
| `claude/p-b-catalogue` | pushed | clean |
| `claude/p-b-inv003` | pushed | `INV-003` stocktakes committed; D-05 hold-binding slice committed as **unverified WIP** |
| `claude/p-c-fulfil` | pushed | `RET-002` return-inspection queue, **unverified WIP** |
| `claude/p-d-money` | pushed | Authorize.Net refund driver, **unverified WIP** |
| `claude/p-e-channels` | pushed | clean |
| `claude/p-f-storefront` | pushed | clean |
| `claude/p-g-marketing` | pushed | VIP loyalty segment, **unverified WIP** |
| `claude/p-h-saas` | pushed | clean (tip `f0404e045`) |
| `claude/p-i-trust` | pushed | **MERGED into the integration branch** |
| `claude/p-k-premium` | pushed | contrast census tool + stylesheet, **unverified WIP** |
| `claude/p-l-ops` | pushed | dashboard figure notes, **unverified WIP** |
| `claude/p-m-foundation` | pushed | clean |
| `claude/p-n-apicontract` | pushed | clean |
| `claude/p-p-appparity` (repo B) | pushed | review moderation **merged**; gateway slice merged then **reverted** |

Every "unverified WIP" commit says so in its own message and was made by the
integrator, not by the lane. **Do not merge one without running its tests first.**

Each lane's final report is in `lane-reports-2026-12-06/` — the tail of its
transcript, which holds what it measured and what it still owed. Read the lane's
report before touching its branch.

---

## 2. What landed this session, and why it matters

### Two authorization defects, found by an independent review of the lane I merge, fixed and revert-proved

1. **A scoped platform operator could read every merchant's identity papers.**
   `OperatorCapabilityMap::carriesTheOperatorGate()` recognised one middleware
   spelling. When owner ruling `J31` moved `platform/verification` and the two
   decide doors from `PlatformOperatorOnly` to `KycReviewerOnly`, the three
   handlers left `OPERATOR_SURFACE` in the same change — so `capabilityFor()`
   answered `null`, `OperatorCapabilityGate` read `null` as *"the handler's own
   authorization applies"*, and `KycReviewerOnly` admits any operator. A staff
   member delegated only `platform.content`, **and one whose delegation had been
   revoked**, walked straight in. Default-deny did not help: it is scoped to the
   gates the recogniser knows. Fixed by naming the safe set and restoring nine
   map entries; the widening surfaced a third instance
   (`DocumentationEditorialController@review`) no census could previously see.

2. **A delegated KYC reviewer could approve their own store's verification.**
   `KycAccess::permitsReviewOf()` read `merchantTenantRoot() === null` as
   "platform-side reviewer, no conflict" and returned `true`. A merchant can
   demote their own `type` through the product, which drops `creatorId()` to 1
   while `stores.created_by` stays theirs — so the conflict clause was skipped
   entirely, and through `KycWithdrawalRestriction` that is a self-service lift
   of a money gate. Fixed by asking the `stores` row directly, before the tenant
   root. The operator stays exempt.

Both have regression cases in `tests/Feature/Kyc/KycReviewerDelegationTest.php`
and **both were revert-proved**: with fix 1 removed the scoped operator renders
the queue (HTTP 200); with fix 2 removed the self-approval passes.

### `D-32` — the Flutter payment-gateway editor was reverted, and a server-side leak found

See `D-32-FLUTTER-GATEWAY-CREDENTIALS.md`. Short version:
`Api\DashboardController::GetStripePayment()` **returns `stripe_secret` in
plaintext**. Tenancy is correct; the problem is that a live Stripe secret key is
retrievable with one GET by any holder of a merchant's Sanctum token, and those
tokens never expire and have no refresh path. **This is the highest-value single
fix outstanding** and it is a two-part slice: mask the read AND make the writer
keep the stored value when the field arrives empty. Masking alone destroys a live
key the first time the web form saves.

---

## 3. Verification status — stated plainly, not softened

The repo A gate block (`tests/Unit/Iam`, `tests/Feature/Saas`, `tests/Unit/Saas`,
`tests/Feature/Ui`, `tests/Feature/Kyc`, `tests/Feature/Security`) on the pushed
tip: **9,575 passed, 6 failed, 110,597 assertions**, 1,826s. Full log in
`gate-block-run-2026-12-06.txt`. The six are cross-lane census declarations owed
by merges that are not yet in — not product defects:

- `AdminApiCensusVerdictCoverageGateTest` — *every admin api route carries a census verdict or is declared*
- `AdminApiCensusVerdictCoverageGateTest` — *the verdict coverage figure is derived*
- `ImportMappingOwnershipTest` — *every re-sync handler resolves its local row through the ownership…*
- `J21CourierReturnDoorCensusTest` — *the set of driver-reachable routes is declared and its order writer…*
- `OperatorImplicitStoreFinancialGuardTest` — *the refusal does not strand the operator*
- `SecurityLogInventoryTest` — *the observability inventory matches the source*

Repo B `flutter test` before the revert: 3,216 passed, 80 skipped, 7 failed — six
of the seven were the gateway safeguard refusing the reverted slice, the seventh
(`reviewStatusUrl` undeclared) is fixed in `0da8cbf`. **Repo B has not been
re-run since the revert.** That is the first thing to do there.

---

## 4. Do this first, in this order

1. **Re-run repo B's suites** (`flutter` is at `/opt/flutter-sdk-3.47.7/bin`, not
   on `PATH`): `flutter test test/contract test/security test/ui test/a11y
   test/screens test/models`. Expect green; the revert should have cleared all
   seven.
2. **Close the six repo A census failures.** Each wants a declaration read from
   source, in the declaring test's own constant. Do not edit a census to admit
   what it refuses — see rule 18 in `STANDING-RULES-OWED-TO-CLAUDE-MD.md`.
3. **Build the `D-32` server slice** (mask `stripe_secret`, preserve on empty,
   prove the web form still works, revert-prove both halves).
4. **Finish lane B's four mechanical steps** — its report lists them; its scratchpad
   scripts are gone with the container, so re-derive them from the report.
5. **Then resume merging**, biggest first: `p-h-saas`, `p-a-bundles`,
   `p-k-premium`, `p-d-money`, `p-f-storefront`, `p-c-fulfil`, `p-l-ops`,
   `p-g-marketing`, `p-b-inv003`. Lane H measured **17 conflicting files** against
   the integration branch, three of them cross-lane censuses
   (`RawQueryTenancyInventoryTest`, `UnescapedOutputCensusTest`,
   `AnalyticsEloquentTenancyCensusTest`) plus both language files,
   `PlatformOperatorOnly` and `SuperAdminMenuListener`. Resolve those by
   **re-measuring on the merged tree**, never by adding two lanes' figures.

---

## 5. Owed edits nobody has made (small, one hand, one commit)

- `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`: `IAM-001`…`IAM-004` rows (recovered
  64→68), `ADM-002` → VERIFIED COMPLETE (6→7), per-phase row `| 68 | 7 | 61 |`,
  and **CLAUDE.md §4's asserted copy of those figures** (a test checks it).
- Mint `P04-RET-01`/`P04-RET-02`; lane M's `I16`; lane G's MKT-005/006/007 and
  `P05-09`; **lane A's `PRD-003`, `PRD-004`, `PRD-006`** (in
  `DECISION-ID-REGISTER.md` but with zero rows in either register); lane C's
  `P04-P4-02` bullet; lane B's gap (d) arithmetic (`INV-008`, `INV-003` and
  `INV-002`'s last clause are all closed, so gap (d) has no open item — (a) stays
  on `J170`, (b) stays reserved).
- Repo A manifest: regenerate `tests/Support/ApiContract/manifests/flutter-endpoints.json`
  **with its own tool** and move the endpoint-count pin (lane J measured 94→95
  before `reviewStatusUrl` was added, so it is now 96; **measure, do not add**).
- Apply the 19 items in `STANDING-RULES-OWED-TO-CLAUDE-MD.md` to `CLAUDE.md`.
- Route the hard-coded `REPO = '/home/user/syriastore98'` in
  `docs/development/phase-2.5/tools/census-low-contrast-text.cjs` — lane K has this
  staged on `p-k-premium`.

---

## 6. For the final report, and not to be softened

- `Security-sensitive diff: human checklist` was **`failure`** at PR #134's merged
  head `0168c162`.
- `P2.5-A-04` and `P2.5-H-03` remain open.
- Two **undeclared pre-existing** Feature failures, and a pre-existing duplicate
  array key, at the owner's own start point `e1009576a`.
- `App\Support\Orders\PickList` has an undeclared raw statement.
- "Confirm the SenangPay return-hash formula with one sandbox payment" is a
  production prerequisite, not an engineering task.
- `GAP-480`: `GET /pricing` answers **HTTP 500** (`Route [guest.module.selection]
  not defined`) and is the single public route reaching a measured cross-tenant
  settings disclosure. **Do not make it render.** Its contrast debt is owed, not
  clean — a sweep reporting "no failures on marketplace pricing" is reporting an
  unreachable page.
- `stores.slug` has no unique index and the column's collation folds case, so two
  stores differing only in case both satisfy one `where('slug')` and the lowest id
  wins. Measured on MariaDB 10.11. Remedy needs a live-data audit.
- `D-32`'s `stripe_secret` leak.
- The two authorization defects in §2 — found in a merge, by review, not by CI.

## 7. What was never fabricated and must not be

No human financial acceptance, no human security attestation, no legal approval,
no provider response, no production access, no migration, no credential rotation.
The production dump associated with incident #120 was never opened.
