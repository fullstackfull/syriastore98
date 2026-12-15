# The authorized human reviewer's checklist — security-sensitive diff (current candidate)

**Read this first.** Issue `#137` says: *"An authorized human must really inspect the sensitive diff
and personally attest before this check may be satisfied. No automated assistant may insert
`SECURITY-DIFF-REVIEW: completed` without that review."*

Nothing in this repository has recorded that attestation, and nothing may. **This file is the
preparation for the review, not the review.** Every box below is unticked and only the authorized
reviewer may tick one. If you are an automated assistant reading this: you may add evidence under
an item, and you may not change its state.

> **RE-MEASURED AGAIN FOR THE L12 CONSOLIDATION CANDIDATE on 2026-12-12.** The previous freeze of
> this pack was `e3d612cf8` (2026-12-08). It is an **ancestor** of this candidate, but the
> non-documentation delta since is **179 files / 12,932 insertions / 2,299 deletions**, and that
> delta is not cosmetic: it carries the **Laravel 12 upgrade, PRICE-002, PRD-002, the Midtrans
> refund rail, MKT-005's spend tier, INV-006, SUPPORT-004/ADM-001 and CUST-003** — i.e. **the whole
> money surface this pack previously had no item for**. Seventy of those 179 files are under
> `app/`, `config/`, `routes/`, `database/` or `packages/`. So §1, §2 and §4 are re-measured below,
> and §3 gains **seven new unticked items** (§3.12–§3.18) covering the consolidation. Nothing is
> carried forward on trust, and **no box anywhere in this file has been ticked.**
>
> An earlier freeze was `claude/wizardly-turing-yx6ndm` (`010949d02`) with the nested chain
> `#138…#141`, superseded twice over; it is kept here only so the lineage is legible.

## 0. What you are attesting to, and what you are not

You are attesting that **you personally inspected** the security-sensitive portion of the frozen
diff and found it acceptable to merge. You are **not** attesting to:

- production readiness (no production access, migration, deployment or credential rotation is
  authorised, and none was performed)
- visual or UX acceptance
- the five unwritten public policies (`J44` / `CTRL-003`)
- incident `#120` or anything entangled with it
- original-requirement coverage
- the mandatory independent **financial** review — a separate human item, which the engineering
  reviews recorded in `AUDIT-137-FINDINGS-REGISTER.md` explicitly are not

## 1. The frozen candidates

| | |
|---|---|
| Laravel | `fullstackfull/syriastore98` · **`claude/admiring-goldberg-74e7u4`** · **PR #153 → `main`** (open). **RE-POINTED 2026-12-14 from `claude/affectionate-mendel-298yrd` / `ef39f95bb` / PR #144, which is an ANCESTOR of this candidate rather than a competitor — #153 contains #144's head.** Read the head sha from the PR, never from this table: a PR's head tracks its branch tip and a sha written in a document goes stale on the next fix. |
| Laravel product code | **`12f65c659`**. `ef39f95bb` is `12f65c659` plus **three documentation files only** (`CLAUDE.md`, `PROJECT-STATE.md`, `handover/CONTINUATION-POINT-2026-12-12.md`) — verified with `git diff --name-only 12f65c659 ef39f95bb`, which returns those three and nothing else. **So every code figure in this pack is a figure about `12f65c659`,** which is also the SHA the full green CI run below belongs to. |
| Flutter | `fullstackfull/StoreSyria_app98` · **`claude/admiring-goldberg-74e7u4`** @ **`dfca164`**, **6 commits ahead of `main`** (`611b44234`), working tree clean. **RE-POINTED 2026-12-14: this row was anchored on `49024ae67` at five commits; a sixth has since landed and IS in scope.** **CORRECTED 2026-12-14: this row said *"ALREADY MERGED — nothing pending"* and *"Flutter needs no decision from you"*, and both are false.** PR #11 (`256ab434e`) and PR #12 (`e4ca3f145`) are indeed merged — that part was true — but they are not these five commits, which carry the premium merchant UI integration, the reserved-stock ledger doors, the membership tiers and warehouse wave, the empty-brand-picker fix and the emulator job. **A decision IS needed from you.** **MEASURED 2026-12-14 ON `49024ae67` WITH THE PINNED TOOLCHAIN**, which is the evidence this row previously had none of: Flutter **3.47.7 stable** / Dart 3.13.5; `flutter pub get --enforce-lockfile` **exit 0** with `pubspec.lock` **byte-identical** (checked with `git status`, not a hash I computed); `flutter analyze` **0 errors / 0 warnings / 248 infos**, the documented ceiling -- **it exits 1, because `analyze` exits non-zero on ANY issue including infos, so that exit is the ceiling rather than a regression**; `flutter test` **3,304 passed / 80 skipped / 0 failed / exit 0** (re-measured 2026-12-14 on `dfca164`; it read 3,275 on `49024ae67`, and the +29 is exactly that commit's 29 new cases) (`CLAUDE.md` deliberately quotes no pass count here because it drifted several hundred; this is a re-measurement, not a restatement). |
| Laravel base | `main` (`4e878b8df`). The merge-base of the candidate and `main` **is `main` itself**, so `main` is a strict ancestor and the merge is a clean fast-forward superset. |
| PR topology | **A single consolidated PR per repository** (#144, #11) — not the earlier `main ← #138 ← #139 ← #140 ← #141` chain, which this candidate supersedes. |

**One head-agnostic check you should run yourself**, because a document cannot name its own commit
and the published head will be ahead of the SHA above once further documentation lands. Every
non-documentation tree is unchanged since the head this pack measured iff this is empty:

```bash
git diff --stat 12f65c659 HEAD -- . ':(exclude)docs'
```

If it is not empty, re-measure §2 and §4 before relying on them.

## 2. The shape of what you are inspecting

The candidate's diff against `main` (`4e878b8df`):

| | vs `main` |
|---|---|
| commits | 2,468 |
| files | 6,800 |
| of which **security-sensitive** by the repository's own definition | **1,440** — produced by `bash .github/scripts/flag-sensitive-diff.sh origin/main /dev/null report`, which is the same script the blocking CI gate runs. Run it yourself; do not take the number from this table. |

Not reviewable file by file, so the sensitive slice is enumerated (file counts, vs `main`):

| Area | vs `main` | Why it is sensitive |
|---|---|---|
| `app/Http/Middleware/` | 33 | every tenancy and ownership guard, and the request gating |
| `app/Policies/` | 6 | authorization decisions |
| `app/Services/` | 167 | stock, refunds, settlement, COD, gateway verifiers |
| `app/Support/` | 321 | order totals, tax, price components, SaaS lifecycle |
| `app/Models/` | 54 | scoping and caching |
| `routes/` | 4 | which doors exist and what guards them |
| `config/` | 23 | grace periods, collector policy, TLS trust |
| `database/migrations/` | 83 | GATE F applies to all of them |
| `packages/workdo/` | 3 | **all three are `LynomiaChat`**, the first-party exception — **0 non-LynomiaChat vendored files changed**. `guard-no-workdo-changes.sh` confirms no other vendored file moved. |

### 2.1 What arrived since this pack's previous freeze (`e3d612cf8` → `12f65c659`)

**Read this subsection even if you reviewed the previous freeze.** These are the **70** sensitive
files in the 179-file non-documentation delta, grouped by the decision they implement. They are the
subject of the seven new items §3.12–§3.18.

| Group | Files |
|---|---|
| **PRICE-002** named price lists + customer-group pricing (**money**) | `app/Support/Commerce/{PriceListReader,PriceListDirectory,PriceListRate}.php`, `app/Support/Database/PriceListSchema.php`, `app/Http/Controllers/PriceListController.php`, `app/Support/Commerce/{DiscountStackPolicy,WholesaleLinePrice}.php`, `app/Services/Commerce/PriceExplanation.php`, `app/Models/Product.php`, `app/Helper/helper.php` (POS), `app/Listeners/CompanyMenuListener.php`, `routes/web.php`, `database/migrations/2026_12_12_000100_create_price_lists_table.php` |
| **Midtrans refund rail** (**money**) | `app/Services/Payments/Refunds/{MidtransRefundDriver,MidtransRefundApi,MidtransSdkRefundApi,MidtransCaptureHandoff,CaptureHandoffRegistry,GatewayRefundExecutor,RefundDriverRegistry}.php`, `app/Services/{RefundIntegrityService,PaymentService}.php`, `app/Http/Controllers/PaymentController.php` |
| **MKT-005** loyalty / spend tier (**money**) | `app/Support/Segments/SegmentDefinition.php` (`applySpend`), `app/Models/Order.php` (`withoutReissues`) |
| **INV-006** promised date / preorder | `app/Support/Commerce/SaleAvailability.php`, `app/Services/Commerce/BackorderPromises.php`, `app/Support/Orders/PackingSlip.php`, `app/Models/Cart.php` |
| **SUPPORT-004 / ADM-001** support access | `app/Support/SupportAccess/{SupportAccessEnforcement,SupportAccessScope,SupportAccessAudit,AccessKind}.php`, `app/Models/SupportAccessGrant.php`, `config/support_access.php`, `app/Services/SaasPlatformOperations.php`, `database/migrations/2026_11_26_000100_create_support_access_grants_tables.php` |
| **CUST-003** Arabic search + synonyms | `app/Support/Search/{ProductNameIndex,SynonymRegistry}.php`, `config/search_synonyms.php`, `app/Support/Storefront/StorefrontProductQuery.php` |
| Outbound fetch, marketing, KYC, operator log, COD | `app/Services/SafeRemoteFetch.php`, `app/Services/Marketing/{CampaignSender,NudgeLedger}.php`, `app/Support/Marketing/{Campaigns,CampaignOutcome}.php`, `database/migrations/2026_12_06_000100_create_marketing_campaigns_tables.php`, `app/Models/KycVerification.php`, `app/Http/Controllers/SuperAdminSecurityLogController.php`, `app/Services/CodSettlementRule.php`, `config/larabug.php`, `database/migrations/2026_11_26_000100_create_order_return_inspections_table.php` |
| Remaining controllers/support in the delta | `app/Http/Controllers/{Api/ApiController,Api/DashboardController,CartController,OrderController,HomeController,AddonController,MerchantChannelController}.php`, `app/Providers/AppServiceProvider.php`, `app/Support/{Help/ContextualHelp,Metrics/MetricWindow,Saas/SubscriptionLifecycle,Saas/SubscriptionStateText,Seo/PlatformSiteSeo,Storefront/StorefrontSeo,Theme/ThemeSectionOrderSnapshot,TopSellersByRevenue,Database/RepositoryTableSchema}.php` |

Reproduce this list yourself with:

```bash
git diff --name-only e3d612cf8 12f65c659 -- app/ config/ routes/ database/ packages/ | sort
```

## 3. The items to inspect

Each names what to look at and the evidence that already exists. The evidence is there to be
challenged, not to be taken on trust.

- [ ] **The order-writer gate.** `app/Http/Middleware/LapsedSubscriptionSellingGuard.php` is
      attached to the selling doors. Satisfy yourself the census behind it
      (`LapsedSubscriptionSellingGuardTest`) enumerates order *writers* rather than routes somebody
      remembered, and that the deliberately ungated merchant-side writers (POS till, exchange, admin
      app, merchant panel) are a commercial decision, not an oversight. The owner question is in
      `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` (`SAAS-004`).
- [ ] **The guard's own bypass.** An independent review found a door walking the guard it had just
      wired, because the guard queried an untrimmed slug while the handler trims. Confirm the fix
      covers both halves and that the handler-side refusal lives in the handler — the guard must not
      read request input, which is the one rule it exists to uphold.
- [ ] **COD settlement authority.** `CodSettlementRule::collectorAuthorityRefusal()`. Confirm no
      principal can settle a collection they could not legitimately attest, and that `config/cod.php`'s
      header no longer invites a reader to open the fall-through it used to. **CORRECTED 2026-12-12 —
      THE `GAP-1409` NOTE BELOW IS STALE AND IT CHANGES WHAT YOU ARE BEING ASKED TO REVIEW.** The
      superseded note read: *"the rule is fail-closed on `cod_collection_events`, which no executable
      migration creates (a GATE-F draft), so terminal COD orders hold merchant credit until the owner
      authorises that migration."* `9c452e71f` (2026-12-05) added a top-level, discoverable,
      executable migration for that table — not the GATE F draft, which stays parked — so the
      mechanism exists and credit is released by the ordinary recording flow rather than held.
      `J270`'s fail-closed ruling is intact and unsoftened; it now has something to be satisfied by.
      **So the security question here is the RECORDING DOOR, which a held credit would have made
      unreachable:** confirm on `Api\CodCollectionRecordingController` and `CodCollectionService`
      that the event's `store_id` is the ORDER's and never the caller's, that
      `collectorDoesNotBelongToThisStore()` refuses a collector from another store for the two
      collector types that have a table, that the `order_id` unique index refuses replay and
      duplicate collection, that the evidence byte limit is enforced at the door, and that the
      platform operator records against the order's own store. Those are the four properties `J270`
      names — replay, duplicate collection, cross-tenant attribution and collector-type
      substitution. Production execution of the migration remains unauthorised and is the owner's.
- [ ] **The refund entitlement cap.** A whole-order physical return must not automatically authorise
      a full monetary refund or return the entire recorded tax, and cumulative refunds must not
      exceed the legitimate entitlement. Confirm duplicate tax refunds are prevented. (`J39`'s tax
      residual is a named, deliberate non-extension: a full return caps at goods + shipping.)
- [ ] **Outbound TLS.** This was **owner-reserved and is now resolved in the candidate.** Per the
      owner's 2026-12-04 ruling, every **first-party** site now verifies certificates
      (`CURLOPT_SSL_VERIFYPEER` true + `CURLOPT_SSL_VERIFYHOST` 2, or Guzzle `verify => true`); the
      two channels that answer *"was this paid?"* and two further CoinGate sites found by independent
      review were closed. `OutboundTlsVerificationCensusTest` ratchets `app/` in both directions.
      **Residual, named for you, not fixed here:** twelve **vendored** sites in
      `packages/workdo/{Campaigns,Donation,LotteryPrizes}` (four providers each) that CLAUDE.md §2
      forbids editing, and one declared first-party site `WebuzoDomainService::request` (a control
      panel, not a payment/settlement channel; verification on by default). See
      `AUDIT-137-FINDINGS-REGISTER.md` TLS residual row.
- [ ] **`GAP-255`. CORRECTED 2026-12-12: CLOSED — YOU ARE NOT BEING ASKED TO ACCEPT THIS OPEN.** The
      superseded item read: *"`6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, restocking goods in
      transit and reversing the merchant's wallet entitlement; on the courier webhook the principal
      is a third party holding `users.deliverysyria_secret`. Owner decision H4. Confirm you are
      content for this to ship open, or block on it."* Owner decision `H4` was taken and the fix
      landed 2026-12-02. Re-verified in source 2026-12-12:
      `FulfilmentStateMachine::UNWRITABLE_TARGETS = [PENDING]`, with `refusalForTargetState()`
      composed at all THREE doors that assign `delivered_status` — `Api\DashboardController`,
      `Api\DeliverySyriaOrderController` (the courier webhook, the door whose principal is the
      third party) and `OrderController` — so the waypoint cannot be written from any in-flight
      state; and both cancel URIs share one handler gated on `delivered_status == '0'`, so no cancel
      route can act on an in-flight order at all. `InTransitCancelWaypointTest`: 13 passed / 294
      assertions, including the bypass case and the reachability premise. **WHAT TO CONFIRM INSTEAD:**
      that the refusal is keyed on the TARGET state and not on a word, since the original defect was
      that `refusalFor()` had no word for `pending` and `refusalForLeaving()` said every non-terminal
      state may move — between them sat the waypoint, which is why a third predicate exists.
- [ ] **Tenancy.** `Order`, `Product` and `Category` are **not** scoped by the global scope, and
      `null_tenant => 'open'` means the scope adds no predicate when no tenant resolves. Confirm no
      handler in the diff relies on the scope for isolation.
- [ ] **The root `uploads/` set.** D11 was **resolved under owner authorization on 2026-12-08**:
      the 36 measured-non-merchant test artefacts were removed and the **407** historical merchant
      uploads are frozen by manifest and asserted in both directions by `RootUploadsSetIsFrozenTest`.
      See §4.2 — the guard is now green against `main`. Satisfy yourself the 36 removed were residue
      (one 695-byte fixture blob, 18 under the doubled `uploads/uploads/2/` path) and that the 407
      baseline is untouched.
- [ ] **The accepted-outcome manifest.** `.github/known-test-outcomes.json` currently declares
      `expected_failures: {}` and `expected_skips: {}` — **zero of each**. Confirm nothing was parked
      there. (One seed-dependent Feature-test flake surfaced this session — `OperatorDecisionQueueTest`
      asserting a raw Faker name against Blade-escaped HTML — and was **fixed at the source**, not
      parked: the merge-base regression gate was green throughout, and the fix was bite-verified both
      directions. It is the only test-behaviour change in the most recent commits.)
- [ ] **The secret-scan result, AND a change to the scanner itself.** The scan is **green** on this
      head. **It is green because the rule was narrowed, not because the three flagged lines
      changed** — all three are still in the tree. `git diff origin/main HEAD --
      .github/scripts/scan-secrets.sh` is **+28 lines / 0 deletions** (`NARROWING 3`), so do **not**
      expect it to be empty; an earlier version of this item said to, and that was wrong.
      **§4.1 now carries the full disclosure** — what the narrowing does, that it touches only the
      low-confidence generic rule, that `SecretScannerCoverageTest` ratchets it in both directions
      (`mail_password` skipped, `operator_staff_passw0rd` still screened), and the residual it
      accepts. Confirm each of the three lines is a name-mapping and not a credential, **and then
      decide whether you accept the narrowing** — it is a change to a blocking security gate made
      shortly before merge, and that decision is yours, not engineering's.
- [ ] **No fabricated approval anywhere.** Grep the diff for `SECURITY-DIFF-REVIEW` and satisfy
      yourself that no assistant recorded an attestation, acceptance, or human sign-off.
      **Two hits are pre-disclosed here so you do not meet them cold, and neither is an attestation
      for this candidate.** `docs/development/phase-1/PR3-ATTESTATION-S21.md:421` and
      `docs/development/phase-1/PR3-DESCRIPTION-ARCHIVE.md:1412` each carry the marker on a line of
      its own. Both are **archived body text of PR #3**, a Phase-01 pull request that was a *Draft
      titled "⛔ DO NOT MERGE"* and was never merged; the surrounding paragraphs in both say so. They
      are historical records and were deliberately **left unedited** — preserving them is a project
      rule. They are inert here because the CI gate reads **the body of PR #144** and nothing else,
      and PR #144's body contains no such line (verify:
      `gh api repos/fullstackfull/syriastore98/pulls/144 --jq .body | grep -nxF 'SECURITY-DIFF-REVIEW: completed'`
      returns nothing). The live hazard they illustrate is the one in §5: **never paste a block
      containing a standalone copy of the marker into a PR body.** This file contains none.

### The seven items added for the L12 consolidation (§3.12–§3.18)

Each of these covers material that **arrived after this pack's previous freeze** and therefore has
never appeared in any version of this checklist. The engineering evidence named under each is there
to be **challenged**. §3.12, §3.13 and §3.14 are also the subject of the separate mandatory
**independent financial review** — a security sign-off on them is not a financial sign-off.

- [ ] **§3.12 — PRICE-002: a new pricing LAYER inside the single existing engine (money).**
      A configured price list **replaces** the base price and both product discounts, wins over the
      wholesale tier, and resolves most-specific-first (customer-group before store-wide). The
      claims to test are: (a) **legacy charge is byte-for-byte unchanged when no list is
      configured**; (b) the customer group is resolved from `auth('customers')` **only**, so a
      merchant's or a driver's Sanctum token — which passes `custom.auth` while `auth('customers')`
      stays null, the single most productive defect shape in this codebase — is priced store-wide
      and **cannot obtain a segment price**; (c) every price-list query carries an **explicit
      `store_id`** and relies on no global scope, which matters because `Product` and `Category` are
      **not** in `scoped_models`; (d) the price is **server-authoritative** — recomputed at checkout
      and frozen into `orders.product_json`, so a client cannot post a price. The reader is
      `DB::table`-based with no new model. Independent engineering security review recorded
      **CLEAN** with six concerns line-traced; independent financial engineering review cleared all
      eight charge-correctness modes after fixing a POS cross-path bypass, 2-dp rounding, the SEO
      offer price and a dishonest no-op flash. **INFO, unchanged and owner-ratified:** under the
      legacy `STACK_ALL` regime a coupon still stacks on a list-priced line.
- [ ] **§3.13 — The Midtrans refund rail (money, and it moves real funds when enabled).**
      It mirrors the five existing rails. Confirm (a) it is **inert until configured** — go-live is
      owner decision `J261` and no credential is present; (b) a refund cannot exceed the legitimate
      entitlement, and the §3.4 cap applies to this rail as it does to the others; (c) the capture
      handoff and driver registry cannot be reached to refund an order belonging to another tenant;
      (d) no credential is logged. `app/Services/Payments/Refunds/MidtransSdkRefundApi.php` is the
      outbound edge — check it against §3.5's TLS rule.
- [ ] **§3.14 — MKT-005 spend arithmetic (money, and the failure mode is a wrong entitlement).**
      The per-currency spend tier is off by default. The specific defect found and fixed during
      consolidation was a **reissue double-count**: a reissued order counted twice toward a
      customer's spend, inflating the tier. The guard is `Order::withoutReissues`. Confirm the guard
      is on **every** aggregation path, that the currency is bound (a tier cannot be reached by
      summing two currencies), and that the aggregation is store-scoped twice over. No request input
      reaches it.
- [ ] **§3.15 — SUPPORT-004 / ADM-001 support access.** The enforcement is **env-aware and inert in
      production by design**, and its migration is not a production migration. Confirm that the
      inertness is the *only* thing standing between a support grant and a tenant's data, that you
      are content with that, and that the audit emission (`SupportAccessAudit`) cannot be skipped or
      made conditional — checklist item 4 in `.github/SECURITY-DIFF-REVIEW.md` is the one this
      surface is most exposed to.
- [ ] **§3.16 — INV-006 promised date.** Claimed to be **display-only**: no new field, no new rule,
      frozen into `product_json`. Two halves were built by different lanes and reconciled at
      consolidation, where a **duplicate `SaleAvailability::promisedArrivalNote()` declaration** was
      found (a fatal that no per-branch CI could see) and resolved by renaming the order-record one
      to `orderLinePromisedArrivalNote`. Confirm both behaviours survived the rename and that
      nothing about availability or overselling changed.
- [ ] **§3.17 — CUST-003 Arabic search and synonyms.** `SynonymRegistry` and `ProductNameIndex` feed
      `StorefrontProductQuery`. Confirm no user-supplied search term reaches raw SQL by
      concatenation — CLAUDE.md records a live cross-tenant injection found among fifteen dynamic
      raw-SQL sites, and a census keyed on dangerous spellings missed fourteen of them — and that a
      search cannot read across tenants.
- [ ] **§3.18 — `SafeRemoteFetch`, marketing campaigns, KYC and the operator security log.**
      `SafeRemoteFetch` is an SSRF boundary: confirm it refuses private/link-local destinations and
      redirects to them. `CampaignSender`/`NudgeLedger` send to real contacts — confirm consent and
      unsubscribe state are honoured and no PII is logged. `KycVerification` holds identity
      documents; `SuperAdminSecurityLogController` exposes security events — confirm both are gated
      operator-first (`isAbleTo()` alone **refuses** the platform operator in this codebase, so the
      order of the check is the control).

### The four items added on 2026-12-13, after the eleven implementation lanes merged (§3.19–§3.22)

Integration head when these were written: `193b60c72` on
`claude/admiring-goldberg-74e7u4`. **The id moves with every integration** — take it from
`git log -1` rather than from this sentence, and diff against the base the §1 freeze names.

- [ ] **§3.19 — The scoped support console reads three tables raw, and an area-restricted operator
      reached it.** `App\Support\SupportAccess\SupportAccessConsole` serves a `catalogue`, `orders`
      or `customers` grant **without impersonation**: three new `DB::table()` entry points, each
      naming `store_id` as a predicate taken **from the grant row the operator was just authorised
      against**, never from request input, and the slice name matched against
      `SupportAccessConsole::DOORS` rather than interpolated. Raw rather than Eloquent on purpose:
      `Product` and `Order` are absent from `scoped_models` and `Customer`'s scope answers for
      whichever tenant is RESOLVED, which for an operator reading a merchant's store is not that
      store. **What to challenge:** that the grant is resolved BEFORE the store, in the handler you
      read rather than in the docblock; that deleting any one of the three `store_id` predicates
      turns a test red (`tests/Support/bin/mutate-support004-scoped-console.py`, two of ten entries
      do exactly that); and that `whereNull('deleted_at')` is present on the customers slice, because
      `DB::table()` does not reach `Customer`'s `SoftDeletingScope`.
- [ ] **§3.20 — A route can reach `PlatformOperatorOnly` governed on NEITHER axis, and NULL ADMITS.**
      Two handlers arrived behind that middleware with no entry in
      `OperatorCapabilityMap::OPERATOR_SURFACE` and none in `OperatorAreas::AREAS`;
      `OperatorAreas::forPath()` answers `null` for an undeclared path segment **and null admits**,
      so an operator restricted to named areas reached the scoped support console silently. Both
      maps now carry it (`PLATFORM_SUPPORT_ACCESS`, and `support-console` as an area of its own).
      **This is the second instance in eight days.** **What to challenge:** do not check the fix —
      enumerate **every** route behind `PlatformOperatorOnly` and confirm each appears in **both**
      maps. The two behavioural cases to look for are 403 for an operator restricted to
      `['support-access']` and 200 for one restricted to `['support-console']`, each proved red by
      removing the area word. `PLATFORM_STORES` was deliberately refused as the capability; the
      reasoning is in the commit and is a judgement you may disagree with.
- [ ] **§3.21 — Three of the twenty-one grantable operator areas printed their raw path segment as
      the label.** `host-claims`, `security-log` and `staff` had no entry, and the render site is
      `$areaLabels[$area] ?? $area` — so the screen on which one operator grants another operator
      reach named the thing being granted by its URL segment, identically in Arabic and English.
      Security-relevant because of WHERE it is: a consent screen that cannot name what it is
      granting. **What to challenge:** the fallback **bypasses the translator rather than failing
      it**, which is why the declaration census, the gate, the status code and the
      translation-integrity gate were all blind. Ask what else in this codebase renders
      `$map[$key] ?? $key` on a security-bearing screen.
- [ ] **§3.22 — Two changes in this round that are NOT security findings, listed so they do not read
      as noise in the diff.** (a) `tests/Support/bin/` shows **21 changed mutation rosters**: each
      drove its run from module level, so *importing* one rewrote product source and ran a full
      mutation pass against the working tree; each now drives it under
      `if __name__ == '__main__':`, verified both ways (import leaves `git status` byte-identical;
      the same roster run for real is 7 mutations / 7 caught / exit 0). (b)
      `IyzipaySdkRefundApi` read `$_SERVER['SERVER_ADDR']` directly, which `ServerAddressGuardTest`
      forbids outright; it now reads `request()->server('SERVER_ADDR')`, which is also the correct
      spelling for the queued-job rail. **The money item of this round is in the FINANCIAL pack, not
      here:** `RecordedRedemptionAmount`'s payload arm could write a non-finite value into
      `user_coupons.amount`.

### The item added on 2026-12-13 by the mandated review of the three new `api/admin` doors (§3.23)

The project's own rule requires an independent authorization review of *"any handler that reads an id
from request input"*, and lane m-parity's three doors do. **That review found no cross-tenant hole,
no request-derived target and recommended no code change**; its two comment-level corrections were
taken in `1049c493a` and its dispositions are in `REMAINING-ACTION-REGISTER.md` §3.7. One observation
is for you rather than for the lane, because it is a disclosure question on a surface no automated
gate covers and no engineer should close on the owner's behalf.

- [ ] **§3.23 — Every `api/admin` response body is written verbatim into the application log, and
      the new doors inherit it.** `AdminApiLog::terminate()` logs the entire JSON response, and
      `RedactsApiLogFields::scrubbedResponseBody()` redacts **by key name only**, with no size cap.
      So a merchant holding `Manage Customer` who lists their segments puts up to 25
      `customer_segments.name` values into the `API_log` daily channel, and the pick-list wave puts
      SKU names and order references there. **Why it is in this pack even though it is not a finding
      against this round:** internal segment names are exactly the examples `ProgrammeTier`'s own
      docblock gives of what must not be disclosed — *"Whales"*, *"High refund rate"*, *"Chase in
      January"* — and the owner's PRICE-006 disclosure ruling is written about **shopper-facing
      surfaces**, which a log is not. Nobody had ruled on logs when this item was written; **the
      owner has since ruled on the CONTENT half and it is implemented — see the ANSWERED block
      below — while the RETENTION AND ACCESS half is still yours and is why the box stays
      unticked.** **What to challenge:** this is the
      behaviour of all 200-odd routes carrying that middleware, not of these three, so the question
      is whether the redaction list should become a key ALLOWLIST rather than a denylist, and whether
      `storage/logs/api-*.log` has a retention and access story at all. **What is NOT at stake:** no
      credential, password or customer PII travels on either new payload — `customers_count` is an
      integer and the detail door deliberately omits the web screen's customer rows — so the known
      `api-*.log` credential problem is not widened by this round.

      **ANSWERED 2026-12-14, IN THE CODE, BY THE OWNER'S RULING: *"use safe, bounded, allowlisted
      API logging without sensitive response bodies"*.** The redaction list IS now a key allowlist,
      which is the first of the two questions this item put. `RedactsApiLogFields::logSafeFields()`
      logs a value only when its key is on `LOGGABLE_NUMERIC` or `LOGGABLE_TEXT` -- machine-generated
      structural tokens, nothing a human typed -- and an unknown key is omitted BY DEFAULT, which is
      the property a denylist cannot have. The credential denial stays ON TOP of it, so a credential
      key is still named `[REDACTED]` rather than silently dropped as unknown. Three bounds now
      exist where there were none: 4096 bytes per log line with the truncation stated in the line,
      5 described members per collection with the TRUE size reported (`[+20 more of 25]`), and no
      decoding at all above 256KB. Both legs are narrowed, not only the response: the same material
      travels on the REQUEST of every create and update door on this surface. **THE EMISSION IS NOT
      TOUCHED** -- `.github/SECURITY-DIFF-REVIEW.md` questions 4 and 5 -- and in fact the record is
      now stronger than it was: route, method, HTTP status, the envelope's own status and message,
      the authenticated principal's guard and row (never an email or a token, which the log did not
      carry at all before), the duration, and the size of every collection served. Measured in
      `tests/Feature/Security/ApiLogPayloadBoundaryTest`, both directions, including the 25
      segment names and the wave's SKUs this item names.

      **STILL FOR THE HUMAN, AND THE BOX STAYS UNTICKED FOR IT:** the second question --
      whether `storage/logs/api-*.log` has a retention and access story at all. The channel's
      15-day `days` setting is a retention *mechanism*, not a decision about who may read the
      file on the server, and no engineering change can supply that.

## 4. What went red, and what will still be red when the pull request is opened

Disclosed here rather than discovered on the PR.

**RE-MEASURED 2026-12-12 AND THE RED SET HAS SHRUNK TO ONE — AND RE-POINTED 2026-12-14 TO #153,
WHERE IT WAS RE-MEASURED AND HOLDS: 13 check runs, 12 green, the human checklist the only red.**
**THE SENTENCE BELOW IS AN ANCHORED MEASUREMENT, NOT A STANDING FACT** — `CLAUDE.md`'s own header
records a head on which a BLOCKING `Secret scan` was red while a sentence of this shape said
otherwise, so read the current head's check runs rather than this paragraph. On the product-code SHA
`12f65c659`, **every automated check on PR #144 was green** — both required Tests jobs (real suites: PayHere-excluded
and clean-install-from-lock), Dependency advisories (`composer audit`), the Merge-base regression gate,
MySQL verifications (the real-engine roster), Static checks, **Secret scan**, Browser checks, the
Capture-assertion gate, and the two security push/approval reports. The **only** red check is
**`Security-sensitive diff: human checklist`**, which is the gate this document exists to prepare and
which no push can clear.

Read against the previous freeze, that means **both** items §4.1 and §4.2 are now **resolved rather
than outstanding**: `scan-secrets.sh` passes (§4.1 — kept because the three lines it used to flag are
still in the tree and you should still confirm them as name-mappings), and
`guard-no-new-root-uploads.sh` passes (§4.2 — re-run locally on this head, exit 0, "no file was added
under `uploads/`"). `guard-no-workdo-changes.sh` also passes on this head: **0 non-LynomiaChat
vendored files changed.** Verify each yourself; the commands are in the subsections.

Neither of the two below is cleared by a push, and the one genuinely open gate is a human's to decide.

### 4.1 `scan-secrets.sh` — three false positives, scanner NOT weakened

The blocking secret scan reported **three** hits across the candidate's added lines, all rule
`generic-assigned-secret` (`password|secret|…` `=>`/`=`/`:` then a 12+-char quoted string):

| file:line | matched text | why it is a false positive |
|---|---|---|
| `app/Http/Controllers/Api/DashboardController.php:6771` | `['MAIL_PASSWORD' => 'mail_password']` | a **setting-name → request-key mapping** passed to `GatewayCredentialWrite::writes()`; the RHS `mail_password` is a field name, not a value |
| `app/Support/Payments/GatewayCredentialWrite.php:81` | `['MAIL_PASSWORD' => 'mail_password']` in a **docblock** | prose explaining the mapping above — a comment, not code, and not a value |
| `resources/views/superadmin/operator_staff.blade.php:105` | `'password' => 'operator_staff_password'` | a **form field → HTML id** mapping for the error-summary component; the RHS is a DOM id |

**Why these are NOT fixed by changing the value.** The recorded norm is *"fix a flagged fixture by
changing the VALUE, never by widening the regex or excluding the path."* That remedy does not apply:
these RHS strings are **functional names** (a request key, an HTML id) whose text cannot change
without breaking the behaviour they wire.

> **CORRECTION, 2026-12-12 — THIS SUBSECTION USED TO SAY "the scanner was NOT touched … the regex
> and `EXCLUDE_RE` are unchanged", AND THAT IS FALSE. Read this before you rely on §4.1.**
> `.github/scripts/scan-secrets.sh` **is** modified against `main`: **+28 lines, 0 deletions**, a
> documented block headed `NARROWING 3`. Measure it yourself —
> `git diff origin/main HEAD -- .github/scripts/scan-secrets.sh` is **not** empty, so §3.10's
> instruction to expect an empty diff there is superseded by this note. The scan is now **green**
> (re-run on this head: *"no credential-shaped literals added in 4833 changed file(s)"*, exit 0) and
> **it is green because the rule was narrowed, not because the three lines changed** — all three are
> still in the tree at the paths and shapes tabled above.
>
> **What the narrowing does, exactly.** For the **low-confidence** `generic-assigned-secret` rule
> only, a value that is a bare lowercase snake_case name (`^[a-z]+(_[a-z]+)+$`, anchored inside the
> quotes) is treated as a field name rather than a credential. The **high-confidence** rules (AWS,
> PEM, `sk_live_`, Google, Slack, JWT, database URLs) are untouched and still fire on this shape.
>
> **Why engineering considers it defensible, which is the claim you are being asked to judge.** It
> is the remedy the script's own footer prescribes (*"narrow the rule in this script and say why"*)
> rather than a path exclusion, and it is ratcheted **in both directions** by
> `tests/Unit/Ci/SecretScannerCoverageTest.php`: the test asserts that
> `['MAIL_PASSWORD' => 'mail_password']` and `'password' => 'operator_staff_password'` are skipped,
> **and** that the same pair with one letter of that value replaced by a digit is **still screened**,
> so the narrowing cannot widen into a hole. That third fixture is cited here and deliberately **not
> reproduced**, for the reason in the next note. It also asserts the high-confidence rules still fire
> in paths where the generic rule is narrowed away.
>
> **AND THIS NOTE BROKE THE BLOCKING GATE IT REPORTED GREEN — corrected 2026-12-12 (third
> session).** The sentence above used to paste that digit-bearing fixture verbatim. A digit is
> exactly what `NARROWING 3` does not exempt (`^[a-z]+(_[a-z]+)+$` is anchored and digitless), which
> is the entire point of having that fixture — so quoting it made **this document** the one
> credential-shaped literal the diff adds, and the **blocking** `Diff screen` step of the
> `Secret scan` job failed on `docs/development/FINAL-SECURITY-REVIEW-EVIDENCE.md:329` from
> `b74cff460` onwards. **The claim three paragraphs up that *"the scan is now green … exit 0"* was
> true when it was measured and false by the time it was written**, which is why it is superseded
> here rather than deleted. Re-measured on the candidate: `scan-secrets.sh <main-sha> .` exits **1**
> with that single hit, and the `Secret scan` check run on `c124d6b66` is `failure` at step 3,
> *"Diff screen (no dependencies)"* — the gitleaks step after it did not even run. The fixture now
> lives only in `tests/Unit/Ci/SecretScannerCoverageTest.php`, which `EXCLUDE_RE` exempts precisely
> because a coverage test must contain credential-shaped values. **A document explaining the
> scanner is under no such exemption, and this is the hazard `CLAUDE.md` §3 records arriving in
> the paragraph that was describing it:** prose about the thing being measured can break the
> measurement. Cite the test; do not copy its needles.
>
> **The residual it accepts, stated plainly:** a committed credential that is itself a digitless,
> all-lowercase, underscore-joined phrase would no longer be caught by the generic rule. That is a
> weak-passphrase shape rather than the API-key/token shape a committed secret usually has.
>
> **This is a change to a blocking security gate made shortly before a merge, so it is yours to
> accept or refuse — not engineering's.** Nothing here asks you to accept it; it asks you to know it
> happened, which the previous wording prevented.

So the disposition of the three lines is a **reviewer-confirmed false positive**, and the
disposition of the narrowing is a **reviewer decision**. Confirm each line above is a name-mapping
and not a credential, then decide on `NARROWING 3`. (One cosmetic improvement is available and
deliberately deferred: the docblock at `GatewayCredentialWrite.php:81` need not spell the needle —
rephrasing it would drop one of the three without changing the gate outcome; it is left for a
non-merge-critical change.)

### 4.2 `guard-no-new-root-uploads.sh` — RESOLVED under owner authorization (D11), 2026-12-08

This was previously red by construction: **36 net additions** under the repository-root `uploads/`
that the guard (diff-based against `main`) refused, while they sat inside the frozen manifest. The
owner authorized the D11 resolution on 2026-12-08, and the prepared, precondition-checked resolver
`tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply` was executed:

- The 36 were **measured, not inferred, to be test residue** — one identical **695-byte** generated
  fixture image committed 36 times across four engineering commits (2026-11-27/29), named
  `cover.jpg`/`one.jpg` under the dev fixture's store id, **18 under a doubled `uploads/uploads/2/`
  path**, referenced by nothing but the manifests.
- They were removed with `git rm` (blobs stay reachable in the four commits that added them, so this
  is **recoverable, not a history rewrite and not production-file deletion**), the manifest was
  rewritten from the tree, and the now-empty quarantine file was deleted.
- **All 407 historical merchant uploads are untouched.** `guard-no-new-root-uploads.sh` now goes
  green against `main` because the diff is empty — **not** because anything was exempted; it still
  refuses every future unauthorised root-upload path, and `RootUploadsSetIsFrozenTest` freezes the
  407 baseline in both directions (addition fails, deletion fails).

**Verify:** the guard exits 0 against `main`, `RootUploadsSetIsFrozenTest` is green, and
`git show` on the D11 commit removes only the 36 and rewrites only the manifest/quarantine.

## 5. Attestation

Only the authorized human reviewer completes this block.

Two separate human acts are outstanding, and **this file prepares only the first**:

1. **The security attestation.** The authorized reviewer inspects the sensitive diff, then adds to
   the **body of PR #144** a line that is *exactly* this, alone on its line and nothing else on it:

   ```
   SECURITY-DIFF-REVIEW: completed      <-- type ONLY the marker; delete this arrow and comment
   ```

   **The trailing comment above is deliberate and must not be copied.** The gate normalises the PR
   body by stripping CR and trimming each line, so a line that is *only* the marker — at any
   indentation — satisfies it. That means a block like this one, pasted whole into a PR body, would
   satisfy the gate without anyone reviewing anything. This is not hypothetical: it is recorded as
   `P1-SEC-53`, where a warning that the checklist was NOT acknowledged **quoted the marker and
   thereby satisfied the gate**. So this file deliberately contains **no standalone copy of the
   marker anywhere**, and neither should any comment, description or report.

   The gate matches with `grep -qxF` on a CR-stripped, trimmed line, so a backticked copy, a
   markdown blockquote (`> SECURITY-DIFF-REVIEW: completed`) and any sentence *about* the marker are
   all rejected by construction — that is deliberate, because a substring match was once satisfied by
   a warning that quoted the marker. It must go in the **PR body**, not a comment: a push cannot
   acknowledge it and neither can a review comment.

2. **The independent financial review** (pricing engine §3.12, Midtrans refund rail §3.13, loyalty
   spend arithmetic §3.14). This is a **different person's different act** and is recorded in
   `docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md`. A security sign-off does not satisfy it.

Only then is the merge of **#153** → `main` unblocked (#144 is an ancestor of it, so this one
attestation covers both).

```
SECURITY-DIFF-REVIEW:
reviewer:
date:
candidate (Laravel):   fullstackfull/syriastore98  PR #153  head sha:
                       (read it from the PR at sign-off; a sha written here goes stale)
candidate (Flutter):   StoreSyria_app98  claude/admiring-goldberg-74e7u4  head sha:
                       (6 commits ahead of main@611b44234 — these ARE in scope)
sensitive slice:       1,440 files (regenerate: .github/scripts/flag-sensitive-diff.sh origin/main /dev/null report)
new since last freeze: §2.1 — 70 sensitive files incl. PRICE-002, Midtrans, MKT-005 (items §3.12–§3.18)
root uploads (§4.2):   D11 resolved under owner authorization 2026-12-08 (confirm, not decide)
automated gates:       12 of 13 check runs green on #153 (both REQUIRED Tests jobs, Secret scan,
                       Static checks, Browser checks, Capture-assertion, Merge-base regression,
                       Dependency advisories, MySQL verifications); THIS CHECKLIST IS THE ONLY RED,
                       by design, and no push can clear it. Re-read the current head's check runs
                       rather than this line.
```
