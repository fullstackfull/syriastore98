# Continuation point — 2026-12-12 (account-transfer handoff)

**This is a CONTINUATION handoff, not a restart or a new audit.** The next account resumes from the
state below. Nothing here claims final closure: the Laravel merge to `main` is still blocked on two
genuine human gates (§9). Distinguish the five states throughout: **engineering complete** ≠
**verified requirement coverage** ≠ **human acceptance** ≠ **main integration** ≠ **production
readiness**.

## 1. Exact remote state (reconfirmed 2026-12-12T17:29Z)
| Ref | SHA |
|---|---|
| Laravel `main` | `4e878b8df7a805bce79083ebf33c9e1776ad80d6` (UNCHANGED — the consolidation is NOT on main) |
| Laravel integration branch `claude/affectionate-mendel-298yrd` (**PR #144**) | `12f65c659edb15fc0362807435fa5a3df1621537` |
| Laravel named consolidation branch `claude/mp-consolidated-l12-1797083051` | `12f65c659` (identical to #144 head) |
| Flutter `main` (`StoreSyria_app98`) | `611b44234db000df1774e42392a666484cbdf621` |

PR #144 is **open, `merged=false`**, base `main` ← `claude/affectionate-mendel-298yrd`. Laravel PRs
#145–#152 and the L12 PR (#146) are **closed as merged** — their commits are in #144's base via the
consolidation. Flutter #11 and #12 are merged into `main`.

## 2. No lost work
All six worktrees were clean and fully pushed at handoff (0 uncommitted, 0 unpushed); no stashes.
Every lane branch is on origin: `claude/mp-wave1-cust003-synonyms-1796756101`,
`claude/mp-wave2-governance-gates-1796775552`, `claude/mp-wave3-{storefront,commerce,payments,governance}-1797066072`,
`claude/mp-wave45-integration-1797079184` (`4ed79450e`), `claude/mp-wave4-{pricing,loyalty,preorder,opsadmin,filters}-*`,
`claude/mp-wave5-channels-1797076476`, `claude/mp-price002-1797080823` (`c812819f5`),
`claude/mp-prd002-seeding-1797080823` (`fbf51928c`), plus the two consolidation branches above.

## 3. Master Product Plan (canonical — preserved)
`docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` (base + 3 approved
amendments), `docs/development/master-plan/DECISION-ID-REGISTER.md` (181 decision IDs, 12 EX-*
exclusions), and `docs/development/MASTER-PLAN-{SOURCE-VERIFICATION,REQUIREMENT-TRACEABILITY,GAP-REGISTER}.md`.
Phases: 01 Foundation, 02 Merchant Experience, 2.5 Premium Merchant, 03 Storefront/Website/Docs,
04 Commerce, 05 Marketing & Analytics, 06 SaaS & Premium Super Admin. **Full autonomous execution
authority applies** (owner directives 2026-12-12), respecting only the human-review, external-provider
and production boundaries.

### REQUIREMENT-MATRIX vs ENGINEERING-COMPLETION discrepancy (record, do not hide)
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` still records **209 VERIFIED of 406 known requirements**
(the figure is test-asserted by `MasterPlanTraceabilityCountsTest`). Engineering has built and
integrated far more than 209 verified; the gap is that **verification/human-acceptance status
promotions have not been applied row-by-row against the merged tree**. Promotions happen against the
merged tree, not this branch — do NOT bump the asserted counts without the per-row evidence. Existing
evidence that supports future promotions (without inventing completion): the per-lane disposition docs
(`MASTER-PLAN-WAVE-3-DISPOSITION-2026-12-12.md`, `MASTER-PLAN-DISPOSITION-2026-12-09-ADDENDUM.md`),
the phase coverage audits, and the green CI on `12f65c659` (§8). This is NOT a call for another
general audit.

## 4. Implementation preserved (all in #144 @ `12f65c659`)
- **Laravel 12** (`laravel/framework v12.75.0`) — the whole consolidation is on L12; clears the
  dependency-advisory gate (GREEN).
- **Waves 1–5**: wave-1 CUST-003 synonyms; wave-2 governance gates; wave-3 (INV-006 display #148,
  P04-P2-03 module-pricing #149, midtrans refund #150, GAP-1400 #151); wave-4/5 (#152).
- **PRICE-002** — first-party named price lists + customer-group pricing, integrated as a LAYER of
  the single existing engine (`DiscountStackPolicy`/`Product::ProductPrice`/`WholesaleLinePrice`/
  `PriceExplanation`); deterministic stacking (J18/GAP-347), legacy byte-for-byte when no list;
  server-authoritative (cart/checkout/order totals/`product_json`); POS honours the store-wide list;
  `price_lists` dev/test-only prod-inert migration; `DB::table` reader (no new model). Verified on
  real MariaDB (`verify-price002-migration-on-mysql`, 9 checks).
- **PRD-002** — business-type product templates (client-side additive pre-fill).
- **CUST-003** — Arabic search + synonyms (already built in base; dead-code fix only).
- **INV-006** — preorder promised-date: wiring (wave-4) + shopper display (wave-3), both halves
  reconciled at consolidation (two keys: `availability_promised_date` display + `PROMISED_KEY` freeze).
- **CHAN-001/002/004** — channel catalogue / two-way sync / import-dedup (already built in base).
- **MKT-005** — loyalty + per-currency spend tier (dynamic-segment rule; reissue double-count guarded
  with `Order::withoutReissues`).
- **SUPPORT-004 / ADM-001** — support-access enforcement (env-aware, INERT in production) + operator
  dashboard scope.
- **Midtrans refund rail** (#150) — mirrors the five existing rails; inert until configured (J261).
- **GAP-1400** — bare test-class citation-integrity gate.
- **CompanyMenuListener.php** — price-list navigation entry (the reachability fix; see §8).
- **Flutter** integration + admin API contract preserved (Contract suite).
- **Inactive-in-production by design**: midtrans rail, SUPPORT-004 enforcement flip, `price_lists`
  production migration (dev/test only) — all owner/production-gated.

## 5. Consolidation fixes applied during verification (defects no per-branch CI could see)
1. `SaleAvailability::promisedArrivalNote()` declared twice (two INV-006 halves) → renamed the
   order-record one to `orderLinePromisedArrivalNote` (`72e93a1b3`-lineage); both behaviours kept.
2. `price-lists` merchant screen had no nav entry (`DeliveredScreenReachabilityTest`) → added the
   `CompanyMenuListener` entry (`72e93a1b3`).
3. MKT-005 `applySpend` reissue double-count + undeclared order-money aggregation (`d3f45c5174`).
4. 9 census/count ratchets reconciled to the merged tree (localisation with the approved term خاطف,
   raw-query figures, blade count, required-field count, MySQL roster, contextual-help, etc.).

## 6. Skills / agents / commands / extensions
Committed under `.claude/` (survive the transfer): `skills/` = `store-syria-laravel-tenancy`,
`test-driven-development`, `systematic-debugging`, `verification-before-completion`, + design skills
(`frontend-design`, `ui-ux-pro-max`, `design`, `design-system`, `ui-styling`, `brand`,
`banner-design`, `slides`), `PROVENANCE.md`; `agents/tenant-authz-reviewer.md`;
`commands/tenant-check.md`; `settings.json`. Full policy in `docs/tooling/SKILLS-MANIFEST.md` +
`SKILL-USAGE-POLICY.md`.

**Account-level extensions (A/B/C):** "You Should Know" and "Handoff" were **NOT installable through
the interactive plugin CLI** in the previous cloud environment — do not claim they were installed;
this durable GitHub handoff is their fallback. **Graphify** (`graphifyy` 0.9.129) installs via `uv`
but its extraction was **not run on the private repos** (its clone/community steps can touch the
network); a sanitized **local static-analysis** graph was built instead (§7). If the new account can
install A/B/C at account level, do so there; nothing account-level (credentials, tokens, session
files) is transferred.

## 7. Architecture graphs (preserved; record freshness)
- Laravel: `docs/architecture/graphify-out/{graph.json,graph.html,GRAPH_REPORT.md}` — **source SHA
  `423d4d165`** (pre-consolidation), tool **"local static-analysis script v1"** (PHP tokenizer strip
  + Python builder + offline viewer); first-party only, no secrets/PII/vendor/uploads/absolute paths
  (independently scanned). **STALE relative to the L12 consolidation** (does not yet reflect PRICE-002
  / PRD-002 / L12). Refresh is OPTIONAL (owner: do not rebuild unnecessarily); regenerate with the
  recorded scripts if a current graph is wanted — local processing, zero external egress.
- Flutter: `graphify-out/{graph.json,graph.html,GRAPH_REPORT.md}` on `StoreSyria_app98` main; CLAUDE.md
  pointer present. CLAUDE.md §5 in this repo references the Laravel graph.

## 8. Verification (linked to head SHA `12f65c659`)
**Independently reconfirmed on `12f65c659` via PR #144 CI — every automated check GREEN** (**and that is anchored to that head: the BLOCKING `Secret scan` was `failure` on `c124d6b66`, fixed in `d619cc709` — `FINAL-CLOSURE-PACKAGE.md` §11.6**)**:** both
required Tests jobs (real suites, PayHere-excluded and clean-install), Dependency advisories,
Merge-base regression gate, MySQL verifications, Static checks, Secret scan, Browser checks,
Capture-assertion gate, security push-report, security human-approval. The ONLY red is **"Security-
sensitive diff: human checklist"** (the human gate — unsatisfied by design).
Local evidence on the L12 tree: Unit **10203 passed / 1 skip / 0 failed**; Feature **21636 passed,
1 failed** which was the `price-lists` reachability gap — **fixed and the fix re-verified green**
(reachability + 4 navigation censuses). **This was NOT a clean full local Feature re-run of 21637;**
the authoritative full-suite evidence is #144's green Tests jobs on `12f65c659`.

## 9. Remaining human gates (mandatory; NEVER self-attested)
Reviewer evidence: `docs/development/CONSOLIDATION-L12-HUMAN-REVIEW-EVIDENCE.md` (+ the existing
security/financial packs). Consolidated review scope: the #144 app/ diff — PRICE-002 pricing engine
(money), midtrans refund rail (#150), MKT-005 spend arithmetic, support-access, INV-006.
1. **Genuine human security review** → a human adds the standalone PR-body line
   `SECURITY-DIFF-REVIEW: completed` on #144.
2. **Independent genuine human financial review** (pricing engine, refund rail, loyalty spend).
3. **Authorized Laravel merge of #144 → `main`** once 1+2 are done and CI is green.
Do not fabricate/insert/self-attest any human approval; do not bypass any repository protection.

## 10. EXACT NEXT EXECUTABLE ACTIONS (for the next account)
1. Watch PR #144 (subscribe). If a *required* automated check ever goes genuinely red, fix it FORWARD
   on `claude/affectionate-mendel-298yrd` (or the consolidation branch) and push — never force-push,
   never rewrite history, never weaken a check.
2. When a human completes the security checklist (`SECURITY-DIFF-REVIEW: completed`) AND the
   independent financial review, and #144 CI is green, execute the **authorized merge-commit of
   #144 → `main`** (merge commit, preserve history). This is the one action currently blocked.
3. After the main merge: apply the row-by-row requirement-matrix promotions the merge now supports
   (with evidence), update `MasterPlanTraceabilityCountsTest`'s asserted figures to the re-measured
   values, update PROJECT-STATE.md, and deliver the final closure report.
4. Pending production-only / external obligations (not mergeable work): midtrans go-live (J261),
   SUPPORT-004 enforcement flip, `price_lists` production migration, APP_KEY rotation / incident #120
   — all owner/production, outside engineering.
5. Optional: refresh the Laravel architecture graph to the L12 tree (§7).

---

## 11. SECOND SESSION OF 2026-12-12 — what moved, and the one thing to do FIRST

The account transfer above was executed. This section is appended rather than folded into §§1–10,
because those sections are the record of the transfer itself and a reader needs to see what they
said. **§§9 and 10's two human gates are UNCHANGED and still the only blockers.**

### FIRST, BEFORE ANYTHING ELSE: `composer install` IN THIS CONTAINER

Two accounts in a row could not run a single local suite, and the cause was neither a credential nor
a blocked registry. `composer install --prefer-dist` opens 12 downloads at once; the agent proxy
answers 429 once too many connections are open, which reaches composer as *“Could not authenticate
against github.com”* and then a curl 28 timeout — **two messages that both read as a permissions or
firewall problem and are neither**. Composer then falls back to `--prefer-source`, which IS blocked:
`yoomoney/yookassa-sdk-php`'s source host is denied by the egress policy, so the run dies with
`vendor/autoload.php` still absent. Sequentially it completes:

```bash
COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MAX_PARALLEL_HTTP=1 composer install --prefer-dist --no-scripts --no-interaction --no-progress
```

then `php artisan package:discover`. `--prefer-dist` is load-bearing a second time: that package's
*dist* is on GitHub, so dist-only never touches the blocked host at all. Recorded in CLAUDE.md §3.

### What moved

| § | then | now |
|---|---|---|
| 1 | integration tip `12f65c659` | the branch is unchanged and its tip has advanced by this session's commits — all documentation, generators and tests, **no application code**. Re-read it with `git ls-remote`; do not trust a SHA written in a document |
| 6 | extensions **A** (*You Should Know*) and **B** (*Handoff*) recorded as NOT installable through the interactive plugin CLI | **both installed**, through the NON-interactive `claude plugin` CLI: `claude plugin enable cc-plugin-you-should-know@builtin`, then `claude plugin marketplace add KHAEntertainment/kha-marketplace` and `claude plugin install handoff@kha-marketplace` (v0.2.1, configured `thresholdPercent=80`). Its hook module was read before enabling — one type-only import, no `fetch`, no `child_process`, writes only under `${HOME}/.claude/handoffs/` — and only that one plugin was taken from that marketplace. **Still account-level, so still does not transfer** |
| 6 | **Graphify** extraction not run | **still not run, and the reason is unchanged and deliberate**: its documentation claims local extraction but does not establish zero egress, and its hosted MCP and semantic passes are authenticated remote services, so the owner's condition (*only if local-only operation can be verified*) is unmet |
| 7 | Laravel graph STALE at `423d4d165`; *“regenerate with the recorded scripts”* | **refreshed onto the consolidation, and the generator is COMMITTED** at `docs/architecture/tools/`. The old instruction was **not executable**: those scripts lived in a scratchpad and were never committed. The report now also states what the graph does NOT cover — 8 of 1,129 first-party PHP files declare no class, one of them `app/Helper/helper.php`, where POS reads the price list, so a money path is outside the graph |
| 8 | CI green on `12f65c659` except the human checklist | **unchanged, and re-read rather than re-run** (`git diff 12f65c659 ef39f95bb` is three Markdown files, so the product code was frozen). What was re-executed is only what this session could break: the Unit suite in full (**10,204 passed, 1 skipped, 0 failed**) and the three repository guards |
| 10 item 3 | *“apply the row-by-row matrix promotions the merge supports”* | **the matrix needed none from this session, and the GAP REGISTER was the lagging document**: eleven of its rows read `NOT IMPLEMENTED` while the matrix row each one names had already moved on. All eleven reconciled, so the register's `NOT IMPLEMENTED` count is **0**. **No matrix figure moved and `MasterPlanTraceabilityCountsTest`'s asserted values are untouched** — so do not read this as progress against the plan |
| 10 item 5 | *“optional: refresh the architecture graph”* | **done** |

### One owner action came OFF the list, which is the only load-bearing change

`GAP-030` / `P01-SEC-13` — *apply the `customers.password_otp` widening, after the `APP_KEY`
rotation* — is **withdrawn, not pending**. The web reset no longer writes a bcrypt hash into the
column. Re-verified in source rather than taken from a document: **every** assignment to
`customers.password_otp` in `app/` and `packages/workdo/` is `null`, the send site's own docblock
records what it replaced, and the one-time code now lives in the cache with `password_otp_datetime`
as the active-code test. **Do not re-dispatch that migration and do not apply the parked
`_sec13_pending` draft.** The `APP_KEY` rotation itself still stands — it gates the encryption
property, which is the stronger reason and is independent of any schema change.

### Where the state now lives

`docs/development/FINAL-CLOSURE-PACKAGE.md` is the single closure document and was **re-frozen onto
this candidate**; four of its nine sections were superseded rather than merely old, each corrected
in place. Its §9 now carries **the exact remaining manual actions in order** and the measurement
that makes them short: PR **#144**'s head contains `main`, all four phase branches, the previous
candidate and #142's head **in full**, so #144 alone lands everything and six pull requests become
superseded. Read that section rather than this one before doing anything about the merge.

**AND ONE WARNING THAT BELONGS WITH THE MERGE:** the check named *“Security-sensitive diff: human
approval”* **passes while enforcing nothing** — it runs in `report` mode, because the automation and
the owner are the same GitHub login and GitHub refuses a self-approval. PR #144 has **0 reviews**. A
green tick there is not a human decision, and it is the one place in this repository where it could
be mistaken for one.

---

## 12. THIRD SESSION OF 2026-12-12 — the owner's FINAL EXECUTION directive

**Candidate head `e829755c5`** (was `c124d6b66`). **The two human gates in §9 are unchanged and are
still the only blockers.** Everything in this section is documentation, governance and verification;
**no application code was touched**, which is why PR #144's automated evidence carries forward.

### What the directive asked, and what it got

| asked | done |
|---|---|
| check `GAP-255`, `GAP-962`, `GAP-1401`, `GAP-346`/`GAP-347`, `GAP-1409`; fix genuine defects, reconcile stale docs | **four were already fixed**; `GAP-962` is down to two human items; **`GAP-347` was real and is actioned** |
| final requirement reconciliation from existing evidence | swept all 113 + 23 open rows; **one label moved**, seventeen tabulated with the reason they stay, three stale bullets corrected |
| prepare the exact human review actions; merge if the gates are satisfied | actions re-stated onto this candidate and **four of their premises corrected**; **the merge did NOT happen** — the condition is not met |
| deliver the final closure | `FINAL-CLOSURE-PACKAGE.md` **§11** |

### The three facts most likely to be re-discovered the hard way

1. **`GAP-1409` was closed the day after it was raised, and three documents said otherwise for a
   week.** The register row, closure package §6 and §7(7), and BOTH review packs all claimed *"no
   executable migration creates `cod_collection_events`"* and cited `guard-gate-f-containment.sh` as
   independent corroboration — while that guard had been **rewritten in the same commit that added
   the migration** and now says the opposite. A citation can rot into the exact inverse of the fact
   it was chosen to support. Re-measure a blocker before planning around it.
2. **`J18` was answered on 2026-12-03 and `GAP-346` read "still owner-gated on `J18`" for nine
   days.** The repair is in `WholesaleLinePrice::line()`; the test that used to pin the bad figure
   is **inverted**, so the divergence cannot return silently. If you read a row saying two pricing
   engines disagree, check the seam first.
3. **The stale premises were all in the direction that OVERSTATES exposure, and they were in the
   human review packs.** That is the expensive direction: a reviewer confirming a fixed defect
   spends the one scarce pass on the wrong question. Every corrected item now states the superseded
   sentence verbatim and **what to review instead**.

### What NOT to redo

- **The reconciliation sweep.** Method and results are in the matrix under *"The 2026-12-12
  reconciliation sweep"*. Seventeen rows stay open for reasons that are not engineering's.
- **The five named defects.** Four are closed with inverted assertions guarding them.
- **`PRICE-001` by choosing an engine.** `GAP-347` forbids it and the structural clause is a
  vendor-boundary decision for the owner.
- **Any attempt to make the merge possible.** No marker, no checkbox, no check, no protection.
  The attestation line's standalone count is **0** in every live document and in PR #144's body, and
  **2** repo-wide — both in the archived PR #3 files the security pack discloses.
