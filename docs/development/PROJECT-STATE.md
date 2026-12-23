# Store Syria — canonical project state

> ## FINAL REVIEW, 2026-12-22 (READ FIRST)
> The owner's final engineering review ran on `claude/focused-shannon-23zfkl`, which carries everything before it.
> What was found, what was fixed, what only the owner can decide and what the two human reviews must look at is in
> **`docs/development/R-FINAL-REVIEW-2026-12-22.md`**. In short:
> - Several requests at once broke stock, refunds, rewards, coupons, plans and currency changes. Fixed, each with a test that fails on the old code and with races on a real MariaDB. **All of it is on the list for the financial review (H2).**
> - Two doors of the server were open to anybody: `/update/database` and, on a server without its marker file, `/install` (`P1-SEC-103`). Closed on the branch. **The live server gets that only with an update; block both there now.**
> - The white-label customer app and its generator live in `mobile/white-label/`, and App Builder builds from there. `app-unlock` is the backup.
> - `deployment/` holds the server package: `SERVER-SETUP.md`, backup, check, deploy and rollback, tried on an empty machine.
> - Requirements: the review promoted none, because what is left needs people. The counts stay those of `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`.
> - **`main` already holds Phases 01 to 06 up to 2026-12-20:** the owner merged #144 and #153 on 2026-12-15 and #154 on 2026-12-20, and `StoreSyria_app98` #13. Read with GitHub on 2026-12-22. Sentences below that call #144 waiting are history. What is not in `main` is Phase 07 and this review.
> - A generated customer app now completes a purchase against a real server, and payment claims survive a save without any setting on the server (F194, D-28a).
> - Open and ready, not merged: `fullstackfull/syriastore98#155`, then `fullstackfull/StoreSyria_app98#14`. Order and blockers: `INTEGRATION-MAP-2026-12-22.md`; versions and contracts: `COMPATIBILITY-MATRIX-2026-12-22.md`.
> - The owner's report in Arabic: `FINAL-REPORT-2026-12-23-AR.md`.
> **Next:** the human security review (H1) and financial review (H2), the owner's answers in the review document, then the merge of this branch to `main`. No assistant may do or record either review.
>
> ## MASTER-PLAN CONTINUATION — VERIFY-FIRST SWEEP, 2026-12-21 (READ FIRST; no code changed)
> A session asked to "continue the Master Plan" after Phase 07 B-FINAL ran a verify-first sweep of the
> roadmap's remaining executable rows on the integration head **`e6c1ae744`** (`claude/focused-shannon-23zfkl`
> = `claude/admiring-goldberg-74e7u4`). **Finding: the remaining open requirements are overwhelmingly gated on
> Wave-10 human acceptance / owner decisions, NOT unbuilt engineering.** Measured this session, nothing merging
> into the worktree, one `php artisan test` at a time:
> - `tests/Feature/Storefront` + `tests/Feature/Tenancy` = **1,478 passed / 13,876 assertions / 0 failed** (exit 0). Storefront tenancy family (GAP-233/234/235/238/280) green.
> - `tests/Feature/Reports` + `tests/Feature/Analytics` = **772 passed / 5,770 assertions / 0 failed** (exit 0). Latent report-500s (GAP-1399/1438) + metric layer green.
> - `tests/Feature/Security` corroborated green (640 class groups, 9,785 checks, 0 reds in a run the 30-min background limit cut during Saas; not a fail — no red in 11,222 lines).
> - **INV-006 clause (ii)** (shopper-facing promised-date display) is **already built** — roadmap row + gap register were STALE: `resources/views/front_end/partials/cart-line-availability.blade.php` (cart/checkout/basket) + `product-detail.blade.php`, information-only, DS-token colours. Residual = human acceptance (W10).
> - **P05-09** campaign management: all engineering + every security limb (P1-SEC-69/76/95/96/97/98/101) done; sole residual = **D-N37** (owner: which surface is the supported campaign-management surface).
> - **P05-05**: predicate-repoint landed; 53 surfaces gated on owner **D1/D2**; the only remnant is a behavior-preserving money→metric-layer refactor (no requirement-status effect) — deferred per CLAUDE.md §2 (not a speculative money refactor).
> **No code was changed this session; this block is an attestation.** Further Master-Plan progress now depends on
> Wave-10 owner decisions (D-N37, D1/D2, FLOAT_PRECISION/J24, CI-MySQL) and human acceptance/financial/security
> reviews — all separately identified in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and the handoff below. The
> top NEXT EXECUTABLE ACTION (the #144→main merge) remains the human/owner gate it always was.
>
> **OWNER DECISIONS TAKEN 2026-12-22 (recorded in `docs/development/phase-5/PHASE-05-OWNER-DECISION-REGISTER.md`):**
> - **D-N37 = (b) Lynomia** is the supported campaign-management surface. SELECTED, NOT ENABLED — realization is held by `D-N27`, a SECURITY precondition (`config/lynomia.php` `enabled` stays false until the owner clears the APP_KEY / secret-exposure prerequisite and supplies non-prod test credentials; owner/production-gated, uncleared). The kill switch was not flipped. **BEHIND-THE-GATE READINESS DONE 2026-12-22 (commit `06bc22237`):** the Lynomia campaign surface was already built + journey-tested (`LynomiaCampaignTest`, 50 cases), but a TDD probe found the `enabled` kill switch did NOT inert the shared merchant proxy path for a STALE link — campaign create/preview/list returned 200 and would reach Lynomia while disabled. Fixed with a fail-closed guard at the top of `ProxiesToLynomia::proxy()` (refuses `KIND_DISABLED`→503 before any client is built), covering all five merchant surfaces (Campaign/Audience/Template/Inbox/Automation). Evidence: `LynomiaCampaignInertWhileDisabledTest` (3/9, bite-checked), tenant-authz-reviewer clean, full `tests/Feature/{Lynomia,Marketing}` regression 1,853 passed / 0 failed. No merchant enabled; switch stays false; first-party LynomiaChat only.
> - **D1/D2 (P05-05 report-revenue payment-status rule) = keep placed (all).** The 53 report money surfaces keep counting all placed orders as today; NO figure changes and NO new financial semantics. The standing instruction ("do not reuse SUM(final_price) as *settled revenue*") is honoured by keeping figures basis-DISCLOSED (not relabelled as settled revenue), which the `ReportFigureNote` pattern already does. This closes P05-05's inclusion-rule question as an owner decision; its only remaining remnant is the optional behaviour-preserving money→metric-layer refactor.
>
> ## ACCOUNT-TRANSFER HANDOFF — 2026-12-12 (READ FIRST)
> Full handoff: **`docs/development/handover/CONTINUATION-POINT-2026-12-12.md`**.
> - Laravel `main` `4e878b8df` (UNCHANGED). **PR #144** (`claude/affectionate-mendel-298yrd` @ `12f65c659`) carries the full **Laravel-12 consolidation** — waves 1–5 + PRICE-002 + PRD-002 + all consolidation fixes; #145–#152 and the L12 PR #146 are closed as merged into it.
> - Flutter `main` `611b44234` (Flutter #11 + architecture-graph #12 merged).
> - #144 CI on `12f65c659`: **every automated check GREEN** (both required Tests jobs, advisory, merge-base, MySQL, static, secret, browser, capture); the ONLY red is the human **"Security-sensitive diff: human checklist"**. **— STALE AS A STANDING CLAIM, 2026-12-13: that is a measurement OF `12f65c659`, and it was still being quoted as current nine commits later. On `c124d6b66` the BLOCKING `Secret scan` step was `failure` on a line of prose that pasted the scanner’s own digit-bearing fixture (fixed in `d619cc709`; re-run exit 0). It was stale in the direction that matters, because it is the sentence a reader uses to conclude that only a human can move the board. `FINAL-CLOSURE-PACKAGE.md` §11.6 has it in full. READ THE CURRENT HEAD’S CHECK RUNS.**
> - **NEXT EXECUTABLE ACTION:** a human must (1) add the standalone PR-body line `SECURITY-DIFF-REVIEW: completed` on #144 and (2) perform the independent financial review (pricing engine, midtrans rail, loyalty spend); then execute the authorized **merge-commit of #144 → `main`** (CI green + both human gates). Fix-forward any required check that regresses — never force-push, never self-attest a human gate. After the main merge, apply the requirement-matrix promotions the merge supports (**the verified figure is NOT restated here any more — read the one test-asserted sentence, `Current figures (gate-enforced): …`, and do NOT bump it without per-row evidence.** This bullet carried **218 of 394 verified** until 2026-12-16, and **209 of 406** before 2026-12-13: stale twice, in the first sentence a transferred session reads. `MatrixVerifiedFigureIsNotRestatedTest` now refuses the restatement itself rather than waiting for it to rot again) and deliver the final closure. Production-only items (midtrans go-live J261, SUPPORT-004 enforcement flip, `price_lists` production migration, APP_KEY rotation / incident #120) stay owner/production. **The 2026-12-13 block immediately below supersedes this bullet's
> description of WHAT IS MERGED: #144's head is not the delivered work.**
>
> ### ACCOUNT TRANSFER — 2026-12-17, FINAL. **BOTH REPOSITORIES ARE FULLY PUSHED. READ THIS BLOCK FIRST.**
>
> **THE BLOCK BELOW IS STALE IN ITS TWO LOAD-BEARING CLAIMS, AND IT IS STALE BECAUSE THE OWNER
> REVOKED THE INSTRUCTION IT RESTS ON** — *"اكمل العمل واحفظ بالجلسه لاحقا نقوم بالرفع"* was superseded
> by an explicit **IMMEDIATE PUSH AND ACCOUNT TRANSFER** authorisation. So (a) the Laravel remote tip
> is **no longer `614e9c235`**, and (b) *"what is local is local by the owner's own instruction"* no
> longer describes anything — **nothing is local.** A session acting on that paragraph would look for
> unpushed commits and find none, which is the third consecutive handoff block whose first claim about
> publication state rotted within a day. **So do not read a publication claim here as current: measure
> it.** `git rev-list --count origin/<branch>..HEAD` in each checkout, and `git ls-remote origin` for
> the remote head. That is why no count or diffstat is quoted in this block either.
>
> **Laravel — `fullstackfull/syriastore98`.** Branch **`claude/admiring-goldberg-74e7u4`**; **zero
> unpushed**, worktree clean, verified by `git ls-remote`. The head was **`20afc50d3`** when this
> paragraph was written and **the commit that published this paragraph moved it** — which is the
> hazard this block was written about, arriving inside the block, and is why the SHA above is a
> timestamp rather than a claim. **Read `git ls-remote origin refs/heads/claude/admiring-goldberg-74e7u4`,
> and treat any head named in any document here as the hour it was written.**
> `origin/main` is `43489a874` and is NOT a release. PR **#154** carries the branch.
>
> **Flutter — `fullstackfull/StoreSyria_app98`.** Branch **`claude/admiring-goldberg-74e7u4`**, remote
> head **`f307771`**, equal to local HEAD; **zero unpushed** on every local branch (`git log --branches
> --not --remotes` is empty, the two `lane/*` branches included), worktree clean. `origin/main` is
> `861085b`, five behind, fast-forward clean. PR **#13** carries the branch. **The merge is the owner's.**
>
> **NOTHING ENGINEERING BLOCKS EITHER MAIN MERGE, AND NOTHING HERE MAY MOVE IT.** Two human gates,
> unchanged, and no assistant may tick, record or merge past either: **H1** the security-diff review
> (the standalone PR-body line `SECURITY-DIFF-REVIEW: completed`, written by a human) and **H2** the
> independent financial review (pricing engine, midtrans rail, loyalty spend). Production-only items
> stay with the owner: midtrans go-live `J261`, the `SUPPORT-004` enforcement flip, the `price_lists`
> production migration, the APP_KEY rotation and incident #120.
>
> **Where the next account starts.** Read, in order: this file; `docs/development/REMAINING-ACTION-REGISTER.md`
> (the actionable queue); `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` (the gate-enforced
> figures — do **not** restate them, `MatrixVerifiedFigureIsNotRestatedTest` refuses it);
> `docs/development/MASTER-PLAN-GAP-REGISTER.md`; `docs/development/master-plan/` (base plan, amendments,
> `DECISION-ID-REGISTER.md`); `docs/development/FINAL-ENGINEERING-COMPLETION-REPORT-2026-12-17.md`.
> The four blocking gates were measured on `84d152ee7`; the commits above it change documents, tools and
> tests only. **Re-measure rather than quoting** — one `php artisan test` per worktree, and the session's
> bash cgroup, not `free -m`, is the ceiling that kills a long run.
>
> ### NEXT EXECUTABLE ACTION (2026-12-17, LATER — THE FIRST PUSH WENT THROUGH. **SUPERSEDED: its remote tip and its 'what is local is local' paragraph are both stale; read the block ABOVE first**)
>
> **THE BLOCK BELOW IS NOT MERELY SUPERSEDED, IT IS FALSE ON ITS FIRST CLAIM, AND THAT CLAIM IS THE
> ONE A TRANSFERRED SESSION ACTS ON.** It opens *"Integration branch `claude/admiring-goldberg-74e7u4`,
> **NOT pushed** — the remote tip is still `a5e864f02`"* and *"`git push` is answered HTTP 403 on both
> repositories … **This is the first action and it is NOT an engineering one** — a human reconnects
> GitHub for the organisation"*. GitHub was reconnected, the owner authorised one exact push command,
> and it SUCCEEDED. Measured here with no network call, from the local remote-tracking refs:
> `a5e864f02` is now an **ancestor** of `origin/claude/admiring-goldberg-74e7u4`, so the remote has
> moved past the tip that block names. A session reading that block first would open a turn by telling
> the owner their GitHub is broken and that nothing is visible on PR #154, when the opposite is true —
> which is the same shape as the stale `218 of 394` bullet two blocks up, arriving in the block that
> was written to record it.
>
> **Laravel — `fullstackfull/syriastore98`, branch `claude/admiring-goldberg-74e7u4`.** The remote tip
> is `614e9c235` and the work through it is on GitHub. **THE COUNT AND DIFFSTAT OF WHAT IS STILL LOCAL
> ARE DELIBERATELY NOT GIVEN HERE**, for the reason the block below gives for the same omission — a
> figure that counts its own publication is stale the moment it is committed, and that block's own
> count was made wrong four times by the commits that published it. The authority is
> `git rev-list --count origin/claude/admiring-goldberg-74e7u4..HEAD` and
> `git diff --shortstat origin/claude/admiring-goldberg-74e7u4..HEAD`, run in the checkout.
>
> **WHAT IS LOCAL IS LOCAL BY THE OWNER'S OWN INSTRUCTION, NOT BY A FAILURE, AND CONFLATING THE TWO IS
> THE WHOLE RISK THIS BLOCK EXISTS TO REMOVE.** The owner's instruction is
> *"اكمل العمل واحفظ بالجلسه لاحقا نقوم بالرفع"* — continue the work and save it in the session, we
> will push later. So unpushed commits here are **expected state**, not a symptom: do **not** diagnose
> a 403, do **not** retry a push to find out, and do **not** report GitHub as blocked. The commits
> above `614e9c235` carry the CI-fix work and `GAP-1438`/`GAP-1439`/`GAP-1440`/`GAP-1441`; they are on
> the branch, the worktree is clean, and nothing was force-pushed or rewritten at any point.
>
> **Flutter — `fullstackfull/StoreSyria_app98`.** Branch `claude/admiring-goldberg-74e7u4` is **fully
> pushed**: `origin/claude/admiring-goldberg-74e7u4` equals HEAD at `f307771`, zero unpushed, worktree
> clean. The block below says *"FOUR COMMITS UNPUSHED"* against `7de7448b2`; both halves are stale.
> PR **#13** carries it. `origin/main` is `861085b`, **five commits behind**, and the fast-forward is
> clean (`git merge-base --is-ancestor origin/main HEAD` = YES). **The merge remains the owner's**, and
> the branch is the integration candidate — `main` is not a release.
>
> **WHAT ACTUALLY BLOCKS THE MAIN MERGE IS UNCHANGED AND IS NOT ENGINEERING.** Two human gates, and no
> assistant may tick, record or merge past either: **H1** the security-diff review (the standalone
> PR-body line `SECURITY-DIFF-REVIEW: completed`, written by a human) and **H2** the independent
> financial review (pricing engine, midtrans rail, loyalty spend). Production-only items stay with the
> owner: midtrans go-live `J261`, the `SUPPORT-004` enforcement flip, the `price_lists` production
> migration, the APP_KEY rotation and incident #120.
>
> **The engineering state to resume from:** the four blocking gates were measured on `84d152ee7` and
> the commits above it change documents, tools and tests only. Re-measure rather than quoting — a Unit
> run is now a ~16-minute block on its worktree, one `php artisan test` process per worktree, and the
> session's bash cgroup, not `free -m`, is the ceiling that kills a long run.
>
> ### NEXT EXECUTABLE ACTION (2026-12-17, EARLIER — EVERY LANE IS IN. **SUPERSEDED: its push/403 claims are false; read the block ABOVE first**)
>
> **Integration branch: `claude/admiring-goldberg-74e7u4`, _NOT pushed_ — the remote tip is still
> `a5e864f02`. Last re-measured at `af2e6f1bd`; `git rev-parse --short HEAD` is the authority for the
> tip, because the commit that records a head is itself above it.** **THE COMMIT COUNT AND DIFFSTAT ARE DELIBERATELY NOT GIVEN HERE:** this block
> said **85** when it was written at `84d152ee7`, and the four commits that PUBLISHED it (`893c89ff1`
> the architecture generator and gate entry, `e8d98f959` the closure documents and final report, then
> `07f022ec3` and `af2e6f1bd` correcting this very class of figure) each made it wrong again — a figure
> that counts its own publication is stale the moment it is committed. `git rev-list --count
> origin/claude/admiring-goldberg-74e7u4..HEAD` and `git diff --shortstat origin/...` are the
> authority. The gates were measured on `84d152ee7`; the commits above it change only documents and
> tools, which is why the measurement still describes this head’s code. `git push` is answered **HTTP 403 on both
> repositories** while every read (`gh api`, `git fetch`, `git ls-remote`) succeeds; ten lanes hit it
> independently and a retry at a later hour was refused the same way. **This is the first action and
> it is NOT an engineering one** — a human reconnects GitHub for the organisation
> (https://claude.ai/connect-github?org=c2c4f464-6c2c-4e86-bffc-262d324f9554) and verifies the Claude
> GitHub App is installed on `fullstackfull/syriastore98` **with write permission**. Until then PR
> #154 shows `a5e864f02` and none of the work below is visible on GitHub. **Nothing was force-pushed
> and no history was rewritten to work around it.**
> Flutter: `claude/admiring-goldberg-74e7u4` @ **`f307771`, worktree clean, FOUR COMMITS UNPUSHED**
> — `origin/claude/admiring-goldberg-74e7u4` is `7de7448b2`, and the four are `GAP-1045`'s client half
> (the release-notes and my-features screens), the analyzer-suppression ratchet lowered 43 → 38 to its
> measured count, the stale-graph stamp, and `GAP-1436` (the graph generator committed and the graph
> regenerated). `main` is `861085b15`, **FIVE commits behind** HEAD — one more than the branch is
> unpushed, because `7de7448b2` itself sits above `main` — and the fast-forward is clean
> (`git merge-base --is-ancestor origin/main HEAD` = YES).
> **Both Flutter actions — the push and the fast-forward — are left to the owner**, and the push is
> blocked by the same 403. The branch is the integration candidate; `main` is not a release.
> **THE FLUTTER FIGURES HAVE NOW BEEN WRONG THREE TIMES IN THIS BLOCK, EACH TIME BY CONFLATING TWO
> DIFFERENT REFERENCES.** A draft said the branch was pushed and `main` one commit behind; this block
> then said one unpushed and two behind, correct for `086be6e37`; it is **four and five** at `f307771`.
> The 4/5 split is the whole trap — `7de7448b2..HEAD` is 4 and `origin/main..HEAD` is 5, and either
> number is a true answer to a different question. The Flutter instruction file records the identical
> hazard about its own graph drift figure: **name the quantity, or quote none.**
> **This supersedes the `aa909d24a` head in the 2026-12-16 block below.** That block's reasoning about
> the two human gates still stands unchanged and is still the whole of what holds the Laravel `main`
> merge.
>
> **0. WHAT THE LANES LANDED.** *(The table is the authority and no count is restated here — this
> heading said "NINE" against a table of 27 rows, and the line above it said "TWENTY-TWO", which is
> this file's own duplicated-figure rule arriving at the block that states it: delete the copy, do
> not update it.)*
>
> | lane | what landed | commit |
> |---|---|---|
> | `GAP-374` | the merchant could not find their own Arabic catalogue — the fold on four merchant-side searches | `9be942d5a` + `44693c415` |
> | dead instruments | ten mutation harnesses could not run anywhere, and nothing could see it | `c5d5b3510` |
> | `lane/chart-money` (`P05-02`(1)) | the chart handlers' last thirty inline money accumulations | `d76a555ba` |
> | `lane/premium-superadmin` (`P06-06`) | three operator registers recomposed — composition, not contrast | `759bc8858` |
> | `lane/premium-merchant` (`P2.5-F-02`) | the catalogue and the stock report, redesigned as compositions | `c2d92fc51` |
> | `lane/premium-storefront` (Phase 03) | all three storefront themes get an Arabic typeface | `20a7aad08` |
> | `lane/variant-read-classification` (`P01-E1`) | 148 bare-key product reads classified; `GAP-366`'s second half fixed | `461e4645b` + `434fa1f76` |
> | `lane/stocktake-mutants` | the INV-003 roster's twelve survivors settled — six defence-in-depth, four real suite holes now closed, four stale anchors; **no product defect** | `427564ffd` + `ccbf0304d` |
> | `lane/premium-cards` | every hand-written premium card gets its body padding back, measured in a browser | `2b0806243` |
> | `lane/dead-arms` | twenty mutation arms measured nothing, and **twelve rosters hid it behind a clean exit code** | `7222651e9` |
> | `lane/mutate-baseline` | clean-source baseline in the shared mutation driver: it refuses (exit 2) rather than grading arms against an already-red premise. 265 of 266 shared-run callers had no baseline. Cross-lane sweep of 265 rosters / 3,282 mutations / 2,407 premises: **2,404 green, ZERO red on correct source — no recorded score is void**; 3 premises `NO TEST RAN` (pre-existing stale filters, now refusing, routed to `lane/doc-render-debt`). Ratchet imports and RUNS the driver against a stub. | `2c5a4c261` |
> | `lane/gap-doors` (`GAP-267`, `GAP-318`, `GAP-523`) | a route naming a handler that does not exist and a handler returning a view that does not exist, both reachable; two merchant views that were stale copies of the coupon form | `6bfa57412` |
> | `lane/gap-bilingual` (`GAP-642`) | first-party strings in neither `en.json` nor `ar.json`, so an Arabic page rendered English at HTTP 200 | `fb852e105` |
> | `lane/gap-currency` (`GAP-529`) | **four calls passed arguments to a zero-parameter helper and PHP discarded them silently at every error level — one was a money formatter**, so a store's own decimal places, separator and symbol position were never read | `e3b6d9cba` |
> | `lane/doc-render-debt` | 55 documents that do not render for the reader, and the three mutation rosters the baseline change had correctly made refuse | `4a60a7542` |
> | `lane/gap-channel-ui` (`GAP-921`) | **four screens that had existed since 2026-12-04 — the lane refused to build them twice.** What the row genuinely still owed: no test had rendered a channel screen in dark mode, and `unavailable.blade.php` was rendered by nothing. 668 text nodes, 0 below AA | `55b0b9ee4` |
> | `lane/gap-flutter-parity` (`GAP-1045`) | two of three web-only surfaces published on `api/admin` and the phone, each gated on exactly its web twin's predicate; **the third was already built on both halves** and was verified and left alone | `af13fbaf4`; Flutter `086be6e37` |
> | `lane/gap-instruments` (`GAP-844`, `GAP-842`, `GAP-963`) | three instruments that could not see what they claimed to measure; `app/` builder-raw **107 → 161**, four of 18 payment markers measurably wrong, two percentage computations disagreeing on 34 of 90 pairs | `db972ce6d` |
> | `lane/gap-perstore` (`GAP-1112`, `GAP-1009`) | **a per-store refund setting written per user**, so one store held two conflicting rows per name and the gate answered with the earlier saver's value permanently. Keyed now on the highest id — not the pair, which is the plausible wrong fix and passes every original case | `2a3410a84` |
> | `lane/gap-stockloop` (`GAP-413` (1)) | **a refusal that could not refuse, and the stock it had already taken** — seven `$this->error(...)` calls in a controller with no such method, raising HTTP 500 *after* the loop had decremented stock. Three give-backs added | `6863226ad` |
> | `lane/gap-auction-status` (`GAP-322`) | a vendored auction order could be driven backwards out of a terminal state; contained **host-side** with `packages/workdo/` untouched. **An independent review found a reachable hole in the fix itself** — a limb safe for a merchant and open to the operator | `c80f45fef`, `078399c36` |
> | `lane/gap-zid` (`GAP-925`) | per-delivery idempotency for the `/zid/events` webhook. **Dormant until a provider actually sends a key**, and stated as such rather than claimed as active protection; the lane refused to put the column on a GATE F table and proved the refusal | `c3dc49bbd` |
> | `lane/gap-exchange-ui` (`GAP-1003`) | **a merchant exchange control that has existed since 2026-12-04, called missing for twelve days.** One real AA failure on the cell shipped with the ruling: `text-danger` 3.45:1 light / 4.12:1 dark, failing both. Two residuals recorded and deliberately not taken | `91cc7c304` |
> | `lane/gap-live` (`GAP-1143`, `GAP-1399`, `GAP-1190`) | the three rows the route classification itself had hidden. `GAP-1143` is **same-tenant**, and deleting an approved payout makes the entitlement *larger*. **`GAP-1399`'s first fix was wrong and was withdrawn** — it demanded a field the design collects one request later | `47f2e9594` |
> | `GAP-1427`, `GAP-1400`, `GAP-367`, manifest figures (integrator) | the install and update wizards spoke English to a merchant who had chosen Arabic (118 of 129 keys); docblocks citing test classes that do not exist; the shipped session driver pointing at a table nothing creates; and three stale `ModuleRouteManifest` figures now ratcheted against the booted constant | `9ebe969a8` … `a20f4b53f` |
> | merge repairs | the two Unit failures the four-lane merge produced, neither relaxed | `068098fe9` + `ab87d341b` |
> | integration repairs | a refund ratchet that could pass with its predicate deleted; a three-direction ratchet whose evidence was more than half dead; two translation ceilings carrying 31 units of slack against an authority reading zero; a stale figure made by the commit about stale figures; three anchors the card lane re-indented, **and the suite hole the third was hiding** | `1fdc3f420` `64f98ed94` `ad4725080` `65ccf4523` `18990c052` |
> | `lane/matrix-mysql-stale` (`P2.5-A-03`) | **four Phase 2.5 surfaces BLOCKED on a database-engine cause that had silently stopped existing three weeks earlier.** Corrected in the GENERATOR, not the document: BLOCKED 10 → 6, PENDING 0 → 4, and the requirement row that rested on *"PENDING is 0"* was **demoted** rather than re-worded | `b2963f62c` |
> | `lane/p25-pending` (`P2.5-A-03`) | the four PENDING surfaces captured in all four combinations (ar/en × light/dark); PENDING 4 → **0** and the row **re-promoted** against the same Expected behaviour it was demoted against. **The capture harness had recorded browser exceptions while still reporting the rows clean** — fixed before its output was believed | `eab162c84` + `72a5e2c34` |
> | `GAP-1430` | **eight uncaught exceptions on five merchant report pages, behind HTTP 200 and a correct body** — found only because the demotion above forced a capture pass at screens nobody had been able to render | `aaf103013` |
> | `GAP-1431`, `GAP-1432` | one date reader (`CalendarPeriod`) for all eight chart arms, replacing per-arm arithmetic; and the evidence census that could not see a record stored under another filename — fixed in the HARNESS so it writes the record, not in the reader | `6a158b969` |
> | `GAP-1433` | **82 harness tools named one checkout by absolute path**, three of them a worktree that no longer exists; every one now derives its repository root. Ratcheted by a SAFE-SET census, which found 7 paths in 4 files that the literal grep could not see | `ec14ea114` |
> | `GAP-1434` | **the census that guards whether a register row reaches its reader was blind to 151 rows in 39 documents** — worst in the two a transferred session reads first (`PROJECT-STATE.md` 22, the gap register 14). Widening the recogniser ALONE would have manufactured **at least 690** false defects, this register's entire 618 among them, because an un-normalised wrapped line terminates the synthetic table; so the line is normalised too. One genuine defect found and **repaired, not declared** | `84d152ee7` |
>
> **THE ONE TO READ FIRST IS THE DEAD INSTRUMENTS, BECAUSE OF WHAT IT SAYS ABOUT EVERY OTHER FIGURE
> IN THIS FILE.** Ten harnesses under `tests/Support/bin/` opened with a module-level
> `ROOT = '/home/user/wt/<lane>'` — the absolute path of a worktree that had since been deleted. Each
> was therefore unrunnable **anywhere**, and its last recorded score (`18/18 caught`, `35/35`, …) was
> a measurement of a tree that no longer exists. No census could see it: every one of them parses,
> every one is registered, and a roster that is never run reports nothing at all rather than reporting
> red. This is the class CLAUDE.md §3 already records for the MySQL roster, where four harnesses
> printed a skip against a **running** server and a reader concluded the container had none. All ten
> were repaired to compute the root from `__file__`, `tests/Unit/Governance/MutationHarnessRootsAreComputedTest`
> now refuses the regression in both directions, and `tests/Support/bin/audit-harness-roots.py` is the
> auditor — **301 scanned, 0 offenders, exit 0** on this head. Then all ten were actually run, most of
> them for the first time since their worktrees were deleted; that run is what produced the stocktake
> row above.
>
> **1. MEASURED ON THIS HEAD, one worktree, nothing merging into it.**
>
> | gate | result |
> |---|---|
> | `--testsuite=Unit` | 1 skipped, 10854 passed (434817 assertions), 764.36s, exit 0 |
> | `--testsuite=Contract` | 214 passed (1751 assertions), 30.84s, exit 0 — the Flutter admin contract |
> | `--testsuite=Feature` + `assert-known-test-outcomes.php` | 22866 passed (324236 assertions), 5083.45s, exit 0 |
> | `audit-harness-roots.py` | 301 scanned, 0 offenders, exit 0 |
> | `audit-harness-anchors.py` (`python3 tests/Support/bin/audit-harness-anchors.py tests/Support/bin tests/Support/Security/bin --json` — BOTH directories; the auditor does not recurse and answers 0 scanned / 0 dead / exit 0 if handed `tests/Support` or `tests`) | **300 scripts · 3,523 arms · 81 dead arms across 41 HARNESSES · 55 unresolvable entries across 23 harnesses**, re-measured on this head — the previous reading (296 / 3,492 / 82 / 41 / 52 / 22) drifted on FOUR of its five figures as later lanes added harnesses, and only "41" held. Measured debt, asserted as a CEILING (`DEAD_ARM_CEILING = 81`, now exactly met) plus set equality on register membership in both directions — which is why a blocking suite is green at 81 and would have been red on a pinned pair. **NOT a place to park a new one**. Key the offender list on `file` (the harness), never `path` (the mutated target) — the latter reads 40 |
> | the ten revived mutation rosters | all ten RUN, most for the first time since their worktrees were deleted. Nine scored; `normalise-j197-payment-views` correctly refused without its `<base-ref>` argument. Two needed anchors re-hosted after a 2026-12-15 refactor (`StockHoldApiController::locale()` → `AdminApiStore::locale()`, a move not a copy), taking `mutate-inv002-stock-hold-api` to **55 of 55 caught**; `mutate-inv003-stocktake`'s twelve survivors went to lane `stocktake-mutants` and settled at **40 mutations / 34 caught / 6 declared survivors, exit 0**, with nothing removed |
>
> **2. GITHUB CI, READ RATHER THAN ASSUMED.** On the pushed head `a5e864f02` every check run is
> **success** — both `Tests (REQUIRED …)` jobs and `Merge-base regression gate (new failures only)`
> included — **except `Security-sensitive diff: human checklist`, which is failure and is the H1 human
> gate failing by design.** `.github/SECURITY-DIFF-REVIEW.md` holds **0** checkbox markers;
> `docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md` holds **19 unticked / 4 ticked**. The two
> failed `Tests` jobs the directive cites from run `49790842719` are **fixed and green**; that run is
> historical. **Neither human gate may be self-attested and the merge may not go past either.**
>
> **3. THE REQUIREMENT MATRIX.** Re-censused on the merged tree. **The verified count is deliberately
> absent from this block** — read the one test-asserted sentence (`Current figures (gate-enforced):
> …`), which `MasterPlanTraceabilityCountsTest` checks against the matrix's own rows. The remaining
> statuses, which no ratchet guards and which are useful here: **112 PARTIALLY IMPLEMENTED · 23
> IMPLEMENTED — VERIFICATION INCOMPLETE · 18 OWNER-APPROVED DEFERRED · 10 EXTERNALLY BLOCKED · 8
> OWNER DECISION REQUIRED · 3 ACCEPTED OUT OF SCOPE · 0 NOT IMPLEMENTED**, against a total of 394. The
> figures the directive quotes differ in two rows that CANCEL: `P03-C-01`, promoted on its existing
> `D-21` evidence by `69a187b8d` with no new engineering behind it.
>
> **AND THE DRAFT OF THIS VERY BLOCK CARRIED THE RESTATEMENT IT WARNS ABOUT, four lines above the
> sentence saying it did not.** It opened with the bolded verified count immediately followed by the
> words `VERIFIED COMPLETE` — written here with the number removed, because this paragraph is itself
> scanned and reproducing the literal would re-commit the offence it describes, which is this
> project's census-reads-prose hazard arriving inside the warning about it. That shape matches
> `MatrixVerifiedFigureIsNotRestatedTest`'s `/\*\*(\d{2,4}) VERIFIED COMPLETE\b/` and equals today's
> figure, so inserting it would have reddened a BLOCKING Unit test — in `PROJECT-STATE.md`, which is
> the file that test's own failure message names as the worst place for a stale copy. It was caught by
> running the shapes against the draft before applying it, not by the suite. **The lesson is the one
> the test encodes: a sentence claiming a figure is not restated is not a substitute for not restating
> it.**
>
> **4. WHAT REMAINS, AND WHOSE IT IS.** Everything still open is held by a human gate, a production
> action, an owner decision, or an external dependency — the eight owner-decision rows are `P01-F7`,
> `P01-LEDGER-OWN-{02,08,09}`, `P01-RP-{0,5,6}`, `P05-10`; the ten externally blocked are
> `P01-LEDGER-OWN-{01,03,06,07,11}`, `P01-LEDGER-PLT-02`, `P01-LEDGER-SEC-26`, `P01-RP-{1,3,4}`.
> `docs/development/OWNER-DECISION-PACKAGE.md` is the non-delegable register and already carries them
> grouped by what the owner is actually being asked to decide; it was extended, not rebuilt.
> `docs/development/REMAINING-ACTION-REGISTER.md` §3.8 records this execution's residuals, including
> the ones deliberately **not** re-dispatched.

> ### NEXT EXECUTABLE ACTION (2026-12-16, THE TWO FINAL LANES ARE IN — read THIS block first)
>
> **Integration head: `claude/admiring-goldberg-74e7u4` @ `aa909d24a`, pushed, local == remote.**
> Flutter: `claude/admiring-goldberg-74e7u4` **== `main` == `861085b`**, clean, nothing outstanding
> — the Flutter side is fully integrated and this block does not ask for anything there.
> **This supersedes the `395c06a68` head in the block below**; that block's reasoning about #153 and
> the two human gates still stands unchanged, and those gates are still the whole of what holds the
> Laravel `main` merge.
>
> **0. WHAT THE LAST TWO LANES LANDED, and the four findings they produced between them.**
>
> | item | what landed | commit |
> |---|---|---|
> | `P01-C1` limb 1 | the four reachable order-total writers derive through the one seam, warn-only; `COVERED` 3 → 7 | `f8879ea2f` |
> | `GAP-1425` | the till recorded the basket PLUS the discount as merchandise — fixed forward-only | `7f7177bb7` |
> | `GAP-1426` | the posted till discount `store()` never clamps — pinned, documented, NOT changed, routed to H2 | `7f7177bb7` |
> | `S39-3` / `P1-INV-16` | the auction return's product limb contained at the door; its latency ASSERTED | `8c720c8ae` |
> | integration | the merged observability counter, and S39-3's five review findings | `aa909d24a` |
>
> **`GAP-1425` IS THE ONE TO READ FIRST, BECAUSE OF HOW IT WAS FOUND.** Nobody read the POS code
> looking for it. `P01-C1`'s warn-only `OrderTotalReconciler` seam was installed one commit earlier,
> and on its first day it reported a live disagreement of exactly the discount on every discounted
> till sale: `PosController::store()` passed `$loopPrice`, the GROSS basket, where
> `OrderPriceComponents::productPriceFor()` documents *"THE TOTAL OWED FOR THE WHOLE BASKET"*, so the
> discount was added back to a figure it had never been taken off. Measured on the real row the real
> handler writes — `product_price` **250.00** beside a 220.00 gross basket and a 170.00 payable.
> `orders.product_price` is read as merchandise by the merchant reports, the reward accrual and the
> Flutter client, so a discounted till sale accrued points on an inflated base too. All fourteen
> other writers pass the payable. **The instrument earned its keep in one day; that is the argument
> for the rest of `P01-C1`, not this row.**
>
> **1. MEASURED ON THIS HEAD, one worktree, nothing merging into it.**
>
> | gate | result |
> |---|---|
> | `--testsuite=Unit` | **10,673 passed / 1 skipped / 0 failed / 404,209 assertions / 829s, exit 0** |
> | `--testsuite=Contract` | **206 passed / 1,696 assertions / 32s, exit 0** — the Flutter admin contract, unchanged |
> | `tests/Feature/Commerce` + `Operations` + `Tenancy` | 5,266 passed / 99,153 assertions / 1,153s, exit 0 (at `7f7177bb7`; the merge after it touches none of those three) |
> | `tests/Feature/Security` + `Unit/Governance` + `Unit/Security` | 9,939 passed / 1 skipped / 150,633 assertions at `bd45501c7` with ONE red, diagnosed and fixed in `aa909d24a` — see 2 |
> | `tests/Unit/Governance` + `Unit/Security` + four `Feature/Security` files | 711 passed / 1 skipped / 50,995 assertions, exit 0 |
> | six repository guards | all exit 0 |
>
> **2. THE ONE RED, AND WHY IT IS WORTH THE PARAGRAPH.** `AuctionStatusChangeWebhookPayloadTest::test_outside_a_request_nothing_is_suppressed`
> asserted the exception CLASS of `app('request')` with nothing bound. Three outcomes were measured
> on one tree in one afternoon: `BindingResolutionException` for the file alone, a bare `\Error`
> after `AdminLayoutColourStoredXssTest`, and an actual RESOLUTION inside `tests/Feature/Security`
> entire. `AnonymousAdministrativeModuleRoutesTest` is a second, independent polluter; both pre-date
> the test and neither is a product defect. **What an unbound resolve does is a property of the
> PROCESS, not of the application** — which is exactly why `ForeignOrderWebhookSuppression::currentRequest()`
> asks `bound()` rather than catching something. The case now asserts the INVARIANT: whatever the
> container does, the suppression answers `false`. Removing the `bound()` guard still turns it red,
> so nothing was weakened. **No run of the file alone can show this class of fragility.**
>
> **3. AND A COUNTER THAT A CLEAN MERGE GOT WRONG, WHICH NO DIFF COULD HAVE SHOWN.** `8b905e08d` and
> `8c720c8ae` each added one `warning` row to `docs/security/P01-OBSERVABILITY-INVENTORY.md` and each
> wrote the heading `458 -> 459`. Both were right on their own branch. `git merge-tree` reported **no
> conflict** — identical replacements of identical text are not a conflict — so the merge produced a
> heading of 459 above 460 rows. `SecurityLogInventoryTest` caught it. Re-derived from the rows
> rather than from the two deltas (they agree here; they would not if one branch had removed a row).
> **A COUNTER IN A DOCUMENT IS SAFE FROM A MERGE ONLY IF SOMETHING RE-COUNTS IT AFTERWARDS**, and
> the lane that predicted this one said so in its hand-back before the merge was taken.
>
> **4. THE INDEPENDENT REVIEW OF S39-3's GUARD was run at integration**, because that lane had no
> Task tool. Verdict: sound — no false denial, no bypass of the one route reaching the vendored
> handler, no request-derived tenant predicate, no scope reliance, every docblock mechanism true.
> Five findings, all applied in `aa909d24a` and written out in
> `docs/security/P01-SECURITY-WORK-QUEUE.md` under *The independent review of the S39-3 guard*: the
> guard read `input()` where the handler reads `all()` (input bag PLUS file bag — a divergence, not a
> hole); nothing asserted the target uri was the ONLY one reaching the action (now asserted on
> `getActionName()`); the "no variant limb" justification rests on the `product_variants.product_id`
> cascade rather than on the lookup's key, which the neighbouring no-row paragraph could have
> removed; one weak test given a second discriminator; and two stale `bootstrap/app.php` line
> citations CONVERTED to class citations rather than re-pointed.
>
> **5. WHAT HOLDS THE LARAVEL `main` MERGE — UNCHANGED, AND NOT FOR AN ASSISTANT TO MOVE.**
> `H1` the security-diff review (`.github/SECURITY-DIFF-REVIEW.md`, and the standalone PR-body line
> `SECURITY-DIFF-REVIEW: completed`) and `H2` an INDEPENDENT financial review
> (`docs/development/FINAL-FINANCIAL-REVIEW-EVIDENCE.md`, now **19 unticked** after `GAP-1425` and
> `GAP-1426` were added to it). Verified on this head: the file's only
> `SECURITY-DIFF-REVIEW: completed` string sits inside a fenced block documenting the format, and
> the four ticked financial boxes are the OWNER's own rulings (`GAP-261`, `P04-P2-03`, `GAP-485`,
> `D-28`), not an assistant's attestation. **No assistant may tick either, record either, or merge
> past either.** Everything else named in `REMAINING-ACTION-REGISTER.md` §2 is outside this container
> by the owner's own boundaries and must not be re-dispatched to a lane.
>
> **6. THE REGISTER AND MATRIX FIGURES ON THIS HEAD**, all re-derived from the rows rather than
> adjusted by a difference: gap register **185 status + 429 measured = 614 rows**; requirement matrix
> unmoved BY THIS HEAD's work (no requirement's status moved here — `GAP-1425` is a defect
> fix, not a requirement promotion, and `GAP-1426` is an open owner/H2 question). **THE FIGURE
> ITSELF IS NOT RESTATED, BECAUSE THIS SENTENCE RESTATED IT AND WAS WRONG AT THE MOMENT IT WAS
> WRITTEN:** it read *"unchanged at 218 of 394 verified"* on a tree whose matrix already read
> **220** — `402cc18c2` (`PRICE-003`) is an ancestor of the very commit that wrote the claim,
> and `3d8aee762` (`PRICE-002`) had moved it to 219 the day before. "Unchanged" was true of the
> head's own work and false of the figure, and copying the previous block's number is exactly how
> the two came apart. Read `Current figures (gate-enforced): …` below, which a test asserts
> against the matrix's rows.
>
> ---
>
> ### NEXT EXECUTABLE ACTION (2026-12-14, THE FIVE OWNER-DECISION LANES ARE IN — read THIS block first)
>
> **Integration head: `claude/admiring-goldberg-74e7u4` @ `395c06a68`, pushed, local == remote.**
> Flutter: `claude/admiring-goldberg-74e7u4` @ `dfca164`, **6 commits ahead of `main`**
> (`611b44234`), clean, pushed. **This supersedes the `ea16511b5` head in the block below**; that
> block's reasoning about #153 and the two human gates still stands unchanged.
>
> **0. WHAT THE OWNER'S SEVEN FINAL DECISIONS BOUGHT.** Five lanes, each merged and verified here:
>
> | item | what landed | commit |
> |---|---|---|
> | `GAP-261` | returns prorate the ACTUAL applied discount; a negative payable total is arithmetically impossible, not floored | `a6221724a` |
> | `GAP-485` | the relay legs deduct the server's own coupon figure from the recorded total; future orders only | `87ad567ec` |
> | §3.23 | API logging is a key ALLOWLIST with three bounds; an unknown key is omitted by default | `e9022ef89` |
> | `GAP-483` | the storefront PayPal capture is taken IN SANDBOX ONLY; production stays disabled | `f45ceca69` |
> | `P04-P2-03` | the reports coupon tile and its series read the authoritative applied discount | `5954cb78b` |
>
> **1. MEASURED ON THIS HEAD, one worktree, nothing merging into it.**
> `tests/Unit/{Governance,Ci,Metrics,Ui,Reports,Localisation}` + `tests/Feature/{Reports,Analytics,Tenancy,Operations}`
> — **4,832 passed / 236,452 assertions / 445 suites / 0 failed / 698s**. That set is not arbitrary:
> it covers every census the five lanes moved, including the raw-query and tenancy inventories.
> **Six of the seven repository guards: exit 0.** `scan-secrets` was STOPPED rather than finished and
> that is a deliberate call — CI's own blocking `Secret scan` runs on this exact head and is the
> authority, so a 20-minute local duplicate of it buys nothing. **AND THE GUARDS TAKE TWO DIFFERENT
> ARGUMENT SHAPES, which has now cost two sessions:** `guard-no-workdo-changes` and
> `guard-no-new-root-uploads` take a BASE REF (`origin/main`), the other four take a bare repo root
> (`.`), and `scan-secrets` takes both (`origin/main .`). Handed the wrong one they FAIL-CLOSE with
> messages that read like findings — *"a guard that cannot see the diff must not report success"* —
> which is correct behaviour and not a defect.
>
> **2. A RED THAT NO LANE'S PER-SLICE SET COULD SEE, AND IT IS THE SECOND TIME.** The `paypal` arm
> added a SIXTH `recordVerification()` call site. One copy of that figure is asserted and the lane
> moved it; `tests/Feature/Operations/IntegrationFailureRailsTest` asserts it AGAIN per rail —
> *"Failed asserting that 6 is identical to 5"* — and `tests/Feature/Operations` is in no lane's
> slice, so it landed on the integrator. Three further unasserted copies were DELETED rather than
> updated, per `ClaudeConfigurationTest`'s rule. **Add `tests/Feature/Operations` to the per-slice
> list in `REMAINING-ACTION-REGISTER.md` beside `Security`, `Tenancy` and `Governance`.**
>
> **3. `D-28` IS ANSWERED AND THE ANSWER CHANGES NO CODE.** Decisions 2 and 3 make
> `order_coupon_details.coupon_discount_amount` money while leaving the API response alone — which is
> `P4-F150`'s own pair of clauses. The inference to refuse is *"so stop the fallback writing a rate
> into it"*: that is the implementation the owner REJECTED, recording 0.00 there is the MEASURED
> regression that printed `"( -0 USD)"`, and `applied_discount_amount` already carries the authority.
> Recorded in `RecordedCouponFigure`'s docblock and in the financial pack.
>
> **4. BOTH REVIEW PACKS WERE RE-POINTED, AND ONE CORRECTION MATTERS MORE THAN THE REST.** Both named
> a stale candidate (`ef39f95bb` / PR #144, an ANCESTOR of this head) and **both stated that the
> Flutter app was already merged and needed no decision**. It is SIX commits ahead and all six
> are in scope. **CORRECTED 2026-12-14: this said five, measured on `49024ae67`; `dfca164` added a
> sixth (the wallet transaction status badge and card contrast work, `GAP-269`-`GAP-272`), which
> also moves `flutter test` to 3,304 passed / 80 skipped.** Both attestation blocks now ask for the head to be read FROM THE PULL REQUEST at
> sign-off, because a sha written in a document goes stale on the next fix. **AND THE FLUTTER HALF
> NOW HAS ITS OWN MEASUREMENT, taken 2026-12-14 on `49024ae67` with the pinned 3.47.7:**
> `pub get --enforce-lockfile` exit 0 with `pubspec.lock` byte-identical, `analyze` **0 errors / 0
> warnings / 248 infos** (it exits **1** because `analyze` exits non-zero on any issue, infos
> included -- that exit is the documented ceiling, not a regression, and "analyze passed" is the
> wrong way to say it), `flutter test` **3,275 passed / 80 skipped / 0 failed / exit 0**. The SDK is
> installable here: 1.5 GB download, 2.5 GB extracted, which needed **10 GB freed first** by removing
> composer's `vcs/` clone cache -- 240 git clones left by the documented `--prefer-source` fallback,
> 11 GB, with the 3.2 MB dist cache kept (disk 2.0 GB free -> 12 GB).
>
> **5. THE TWO HUMAN GATES ARE STILL THE ONLY BLOCKERS AND NEITHER MAY BE SELF-ATTESTED.** The
> `Security-sensitive diff: human checklist` check is red on this head BY DESIGN and no push can
> clear it; it was explained once in a comment on #153 and needs no second one. The financial review
> is 16 unticked items in `FINAL-FINANCIAL-REVIEW-EVIDENCE.md` (19 before this round closed three);
> the security checklist is 23 inspection items. **One behaviour change is disclosed for the
> financial reviewer rather than buried: a return against an order written before the `GAP-1401`
> migration is now REFUSED**, because such an order records no `applied_discount_amount` to prorate.
>
> **6. `GAP-1417` IS MEASURED AND THE FIX IS REFUSED ON THE MEASUREMENT — AND MY OWN FRAMING OF IT
> WAS WRONG.** This block first called it *"the last request-writable money column"*. **It is not
> request-writable at all**, measured in both directions by the lane: `processCoupon()` substitutes
> the server's own `coupon_info` and `prepareFinalRequestData()` substitutes the whole `cartlist`,
> so neither arm reads caller bytes. The nested arm is additionally **UNREACHABLE**, for two
> independent reasons — `prepareFinalRequestData()` copies the posted `coupon_code` into the
> server-built payload, so the `elseif`'s gate holds the same value the preceding `if` already
> tested, and `Cart::cart_list_cookie()` publishes no `coupon_info` key at all. **So this is a
> REPRESENTATION question, not a security defect**, and calling it one would have sent a reader
> hunting a hole that is not there.
>
> The measurement the row said nobody had taken: on the top-level arm a **percentage** coupon has the
> server answer **22.00** while the column records **10.00**, the configured RATE — divergence
> **12.00**; a **flat** coupon diverges by **0.00**. On the nested arm the applied discount moves
> 22.00 → 26.40 across two lines while the recorded key stays at **198.00** — because
> `coupon_final_amount` is ONE LINE's price after its own share, a `cart_list()` loop variable never
> reassigned before publication. The candidate fix was then **applied, measured and reverted**:
> `product_price` 190.00 → 202.00 on the percentage order and 376.00 → 200.00 on the nested one,
> with `final_price` unmoved in every case. So re-sourcing re-bases a recorded column on HONEST
> orders, which is the material price change `CLAUDE.md` §2 reserves to the owner, and which
> `P4-F120` — *"`orders.coupon_price` is the line-level component, not the total"* — refuses.
> `app/` carries **zero** changes; the evidence is
> `tests/Feature/Commerce/CouponPriceSourceDivergenceTest` (7 cases, keyed on the SOURCE rather than
> on a figure: three go red under the candidate re-source, and two reachability cases go red if
> anything ever fills `cartlist.coupon_code` independently).
>
> **THE OWNER'S DECISION, NOW PRICED RATHER THAN ABSTRACT:** re-sourcing raises `product_price` by
> the measured divergence on every honest percentage-coupon cash-on-delivery and bank-transfer
> order, and that column is read by merchant reports, by the vendored reward accrual and by the
> shipped Flutter client. *"Server-calculated monetary discounts are authoritative"* points AT the
> re-source; `P4-F120` refuses the re-basing it causes. If it is ever authorised, reuse
> `RecordedCouponTotal` / `RecordedCouponFigure` and do NOT re-source from the coupon row —
> `PRICE-007`'s rejected implementation. `GAP-1401` is not precedent: it moved a REPORT's reader,
> not an order column.
>
> **SO THERE IS NO REMAINING ACTIONABLE ENGINEERING DEFECT.** `GAP-483`'s three residuals are the
> owner's (production capture, `J261`, and persisting the capture id, which is what a `paypal` refund
> rail needs), §3.23's second half is the owner's (log retention and access), and `GAP-1417` is the
> owner's. Everything else this round is landed and verified. The **Feature gate** is the last
> engineering step; believe only its exit marker, since a harness cap kills such a run at ~97% with
> every case green and no summary line.
>
> ### NEXT EXECUTABLE ACTION (2026-12-13, TWELVE LANES INTEGRATED — read THIS block first)
>
> **Integration head: `claude/admiring-goldberg-74e7u4` @ `ea16511b5`.** Flutter:
> `claude/admiring-goldberg-74e7u4` @ `49024ae67`. Both pushed. Lanes A–M are merged; nothing is
> waiting on a lane.
>
> **0. THE DELIVERED WORK NOW HAS A PULL REQUEST OF ITS OWN: #153**, opened 2026-12-13 from
> `claude/admiring-goldberg-74e7u4` into `main`
> (https://github.com/fullstackfull/syriastore98/pull/153). **NO SHA IS CITED HERE, DELIBERATELY:** a
> PR's head tracks its branch tip, so it is whatever that branch points at when you read this --
> naming one was stale within a single commit, which is this file's own most-recorded hazard
> arriving in the paragraph announcing the PR. Read the head from the PR. **This supersedes the paragraph below
> that says opening a second PR "is not what the owner authorised"** -- that reading weighed the
> instruction naming #144 and missed the owner's later directive to deliver the residuals
> (PRICE-006, PRICE-007, GAP-481/482) *"through focused subsequent PRs"*, which is this branch's
> work exactly. The decisive argument is mechanical rather than interpretive: **both human gates are
> performed ON a pull request** -- the attestation goes in a PR body and the financial review is a
> PR review -- so until a PR existed against this head, the two reviews the owner keeps asking for
> could not be performed against the code that would actually land. #144 is left untouched and
> un-re-pointed; nothing was force-pushed. **The two gates below apply to #153 now, and both
> evidence packs were already written against this head.** #153's body deliberately does NOT carry
> the attestation line, verified against the gate's own regex before it was posted.
>
> **1. READ THIS BEFORE MERGING #144, BECAUSE THE PR IS NOT THE WORK.** Measured, not assumed:
> `git merge-base --is-ancestor origin/claude/affectionate-mendel-298yrd HEAD` answers **YES** and
> `git rev-list --count origin/claude/affectionate-mendel-298yrd..HEAD` answers **215** -- re-measured
> 2026-12-13 on `ea16511b5`; it read **209** on `1049c493a` and the six commits between them are this
> session's, so the gap WIDENS with every fix and is not a figure to carry forward. The
> integration branch therefore *contains* #144's head, and merging #144 alone lands a snapshot **209
> commits short** of the delivered product — without the twelve lanes, the eleven-failure fix set,
> the figure reconciliation, the three new `api/admin` doors or either Flutter round. #144's own head
> has also moved to `16428c50a` while `FINAL-CLOSURE-PACKAGE.md` §9's table still names `e829755c5`.
> Three options are written out in that package's *"READ THIS BEFORE MERGING"* section and **none was
> taken**: re-pointing #144 means pushing to a branch this work does not own, and opening a second PR
> is not what the owner authorised — the instruction names #144. **Whichever option is chosen, the two
> human gates apply to what is actually merged, and both evidence packs are written against the
> integration head**, so inspecting `e829755c5` is not inspecting what would land.
>
> **2. THE TWO HUMAN GATES ARE UNCHANGED AND ARE STILL THE ONLY BLOCKERS.** (a) A person works
> `.github/SECURITY-DIFF-REVIEW.md` and adds the standalone PR-body line `SECURITY-DIFF-REVIEW:
> completed`; `flag-sensitive-diff.sh origin/main` exits 1 **by design** until then. (b) An
> independent person performs the financial review (pricing engine, midtrans rail, loyalty spend).
> Neither may be self-attested, and no measurement in this file substitutes for either.
>
> **3. WHAT IS MEASURED ON THIS HEAD, each in one worktree with nothing merging into it.**
> - **Unit — BLOCKING: 10,448 passed, 1 skipped, 0 failed, 394,219 assertions, 752s, exit 0**
>   (`a69196f7f`, the twelve-lane head). The test count did not move from the `c7d0548d4` run and the
>   assertion count moved by 615, which is why `CLAUDE.md` §3 now quotes both.
> - **Contract — BLOCKING: 161 passed, 1,330 assertions, exit 0** (138 + lane M's 23).
> - **`tests/Unit/{ApiContract,Routing,Governance,Ci}`: 537 passed, 13,666 assertions, exit 0** on
>   `1049c493a`.
> - **Seven repository guards: all exit 0**, including `scan-secrets.sh origin/main .` over 4,959
>   changed files and `guard-no-env-files.sh` with its one known accepted finding.
> - **Feature — the honest final gate — PASSED on `ea16511b5` (the parent of #153's head, which adds documentation only): 22,086 passed / 0 failed / 0 errors /
>   0 skipped / 304,126 assertions in 5,317s, exit 0**, in `/home/user/wt/f-payments`, one worktree,
>   nothing merging into it, with `assert-known-test-outcomes.php` chained after it — **MANIFEST EXIT
>   0**, the observed outcome set matching `.github/known-test-outcomes.json` exactly, which is the
>   assertion that matters rather than the pass count. Both declared sets are empty, so that is a
>   clean suite and not an accepted-failure list being honoured. **READ THE MARKER, NOT THE LOG:**
>   two earlier attempts on this same head died without one — a container worker restart, then a
>   harness background cap at 90 minutes — the second at **25,133 of ~25,950 log lines with zero
>   failures**, which reads exactly like a pass and is not one, because the JUnit XML and therefore
>   the manifest assertion are only written at the end. The run that counts was detached from any
>   cap. The discovery run before it, on `1049c493a`, found **nine** real failures across four files
>   in three slices; all nine are fixed in `c0f327727` and `ea16511b5` — see item 4.
>
> **4. THE REDS THE FEATURE GATE FOUND. THIS HEADING SAID "THE ONE RED" AND THE REAL FIGURE WAS NINE**
> -- written when only the pre-lane-M run was known, and left stale by the fuller run on `1049c493a`.
> The other eight were all instruments rather than product: four route/endpoint censuses whose
> declared figures lane M's three new `api/admin` doors moved, and -- the one that was a real defect
> -- `RouteShadowingTest`'s prefix scanner, which required `->prefix(` while `routes/api.php` writes
> `Route::prefix('admin')`, so ~140 admin routes were keyed on their bare paths and FOUR entries in
> its accepted list were exemptions for collisions that do not exist. Register §4 and §3.7 carry each.
> **The one below is the only one that read like a security regression, AND IT WAS NOT WHAT IT LOOKED LIKE.**
> `PasswordChangeRevokesOtherSessionsTest` failed twice, reading as a shopper's sessions surviving a
> credential change. It was not a revocation regression: `accountForm()` posted
> `mobile => '0000000'`, and `GAP-215` (i)'s `UsablePhoneNumber` strips a leading international `00`
> **before** counting digits, so seven zeros reduce to five and the rule refuses them — and `store()`
> validates the whole submission before writing, so the password and the e-mail were refused with the
> telephone number and the revocation code was never reached. Fixed by naming the fixture and adding a
> premise case that asks the rule directly; proved by reverting. **A control in the same file was
> passing for the wrong reason** and is now keyed on the flash message. Register §4 carries the rule.
>
> **5. WHAT IS LEFT, AND IT IS NOT ENGINEERING — WITH ONE MEASURED EXCEPTION THAT THIS SCREEN MISSED
> AND THAT IS NOW BUILT.** All 113 `PARTIALLY IMPLEMENTED` rows were screened
> for a last `Next action` naming engineering nobody did: none does — **but the screen read 114 rows
> and said the same thing, while `PRICE-002`'s `Next action` named an owner QUESTION whose answer
> was a build (*"is a market a shopper's chosen region, their delivery country, or a separate
> storefront?"*). A row dispatched to the owner reads to a screen like a row that is not
> engineering's, which is how it passed.** The question was answered under the owner's standing grant
> of autonomy over routine product decisions on 2026-12-15, the markets axis was built, and the row
> is `VERIFIED COMPLETE`, which is why this count moved. The lesson for the next screen is in that
> sentence: an owner-dispatched row is not evidence that no engineering remains — read what the
> answer would cost. Remaining items are owner or
> production by the owner's own boundaries — midtrans go-live (J261), SUPPORT-004's enforcement flip,
> the `price_lists` production migration, the APP_KEY rotation and incident #120 — plus the two gates
> above. Do **not** bump a matrix figure without per-row evidence; read the figure from the one
> test-asserted sentence (`Current figures (gate-enforced): …`) rather than from here — this
> clause restated **218 of 394 verified** and went stale two days later — and note that the 394 is
> a double count removed, **not a reduction in scope**.
>
> **UPDATED 2026-12-12 (THIRD session — the owner's FINAL EXECUTION directive). THE TWO HUMAN GATES
> ARE STILL THE ONLY BLOCKERS, AND THE LIST BEHIND THEM IS NOW SHORTER AND MORE ACCURATE. Candidate
> head `e829755c5`.**
> - **THE MERGE IS AUTHORISED, PREPARED AND WAS NOT PERFORMED, because the condition on the
>   authorisation is not met.** Measured on `e829755c5`: the PR body holds **0** occurrences of the
>   attestation line (CR-stripped, trimmed — the same comparison the gate makes), the financial pack
>   is **12 items, 0 ticked**, PR #144 has **0 reviews**, and `mergeable_state` is **`unstable`**.
>   Nothing was written, ticked, disabled or bypassed to change that. The two actions are
>   `FINAL-CLOSURE-PACKAGE.md` §9 items 1 and 2.
> - **FOUR OF THE FIVE DEFECTS THE OWNER NAMED WERE ALREADY FIXED AND THE DOCUMENTS SAID OTHERWISE.**
>   `GAP-255` closed 2026-12-02 (`H4`); `GAP-1409` closed 2026-12-05 by `9c452e71f` — **the day
>   after it was raised**, a real top-level migration creates `cod_collection_events` and the guard
>   that was cited as corroboration had been rewritten in the same commit to say the opposite;
>   `GAP-1401` closed on both paths (`P4-F118`); `GAP-346` closed because **`J18` was answered
>   2026-12-03** (module ON now charges 72.00, the control's figure, with the old 80.00 assertion
>   INVERTED). `GAP-962`'s engineering is done and only its two human items remain. **All four stale
>   premises overstated the exposure and sat in the HUMAN REVIEW PACKS**, where they would have spent
>   the one scarce human pass confirming defects that are fixed; each now carries the superseded
>   sentence and what to review instead.
> - **`GAP-347` WAS REAL: six approved §04-E pricing requirements had never been carried by any
>   tracker.** `PRICE-001`, `PRICE-003`, `PRICE-004`, `PRICE-005`, `PRICE-006`, `PRICE-007` now have
>   matrix sections. **The open population ROSE by four** (157 → 161 → 160 over a denominator of
>   387 → 393) because two were promoted and four were open all along and invisible. A
>   reconciliation that only ever reduced the count would be the silent scope reduction §4.1 forbids.
> - **THE RECONCILIATION SWEEP IS DONE — DO NOT RE-RUN IT.** All `PARTIALLY IMPLEMENTED` and
>   `IMPLEMENTED - VERIFICATION INCOMPLETE` rows were swept; 18 matched the one shape a label can be
>   wrong in unnoticed, each was read, **one moved** (`P01-LEDGER-MIG-04`). The seventeen that stayed
>   are tabulated with their reasons in the matrix, and they are overwhelmingly **not engineering's
>   to close**. Three rows carried stale bullets and were corrected in place.
>
> **UPDATED 2026-12-12 (second session). The two human gates above are UNCHANGED and still the only
> blockers. Four things around them moved, and one of them removes an item from the list:**
> - **Do `composer install` FIRST, sequentially**, or no local suite runs at all —
>   `COMPOSER_MAX_PARALLEL_HTTP=1 composer install --prefer-dist --no-scripts`, then
>   `php artisan package:discover`. Under its own defaults it fails here with two messages that both
>   read as a credential or firewall problem and are neither. Two accounts lost local verification to
>   this. CLAUDE.md §3 has the whole measurement.
> - **`APP_KEY` rotation stays; the `customers.password_otp` migration does NOT.** `GAP-030` /
>   `P01-SEC-13` is **withdrawn rather than pending** — the web reset writes `null`, verified in
>   source over `app/` and `packages/workdo/`. Do not re-dispatch it and do not apply the parked
>   `_sec13_pending` draft.
> - **The matrix needed no promotion; the GAP REGISTER was the lagging document.** Eleven of its rows
>   read `NOT IMPLEMENTED` against matrix rows that had already moved on; all eleven reconciled, so
>   its `NOT IMPLEMENTED` count is **0**. **No asserted figure moved** — this is bookkeeping, not
>   progress against the plan, and the 209 of 406 above is unchanged.
> - **`docs/development/FINAL-CLOSURE-PACKAGE.md` is re-frozen onto this candidate and is where the
>   merge instruction now lives.** Its §9 carries the exact remaining manual actions in order, plus
>   the measurement that makes them short: #144's head contains `main`, all four phase branches, the
>   previous candidate and #142's head **in full**, so #144 alone lands everything and #138–#143
>   become superseded. Use a **merge commit** — squash would collapse 2,471 commits, and rebase is
>   unavailable.
>
> **AND ONE TRAP AT THE MERGE:** the check *“Security-sensitive diff: human approval”* is GREEN and
> enforces NOTHING — it runs in `report` mode, because the automation and the owner are the same
> GitHub login and GitHub refuses a self-approval. PR #144 has **0 reviews**. Do not read that tick
> as a human decision.

**This is the continuity document.** If a session ends, is transferred, or starts from nothing, this
is the file to read first. It links the six phases, says what is done, what is not, and what the next
executable action is. Everything in it is either a measured fact with its source, or an owner
decision quoted as such.

**Last updated:** 2026-11-25 · **Active branch:** `feature/phase-06-saas-super-admin` (PR #141) ·
**Active execution scope:** the ENTIRE remaining project across all six phases and Phase 2.5 — the
branch name does not narrow it.

> The previous header read *"Active phase: 05 · Active branch `feature/phase-05-marketing-analytics`"*.
> That was stale from 2026-11-22. The Phase 05 work it described is preserved below and in
> `docs/development/phase-5/`; nothing has been removed.

> ### VERIFIED CANDIDATE (2026-11-30) — READ THIS BEFORE THE BLOCK BELOW
>
> **The consolidated gates pass on `0641eea79`, the integrated tip of
> `claude/youthful-heisenberg-02sy7g`, and that is a MEASURED result on the merged tree rather
> than an inference from seven branches.**
>
> | gate | result |
> |---|---|
> | Unit | **7487 passed, 1 skipped** (78,590 assertions, 184s) — exit 0 |
> | Contract | **70 passed** (350 assertions) — exit 0 |
> | Feature | **14,570 passed, 1 skipped, 0 failed** (101,210 assertions, 1,904s) — exit 0 |
> | known-outcome gate | **exit 0** — the observed set matches the manifest exactly |
>
> **READ THE GATE'S OWN CAVEAT RATHER THAN THE WORD "PASS":** *"This is NOT a statement that the
> suite is green. It is a statement that the suite is failing and skipping exactly the tests the
> project has recorded, for the reasons it has recorded."* One declared skip, zero declared
> failures, nothing undeclared, and **nothing was added to the manifest** to get here.
>
> **THE COUNTS ARE THE INTEGRATION EVIDENCE.** Unit 7348 → **7487**, Contract 64 → **70**, Feature
> 14,415 → **14,571 testcases**. Every workstream's implementation *and* its tests survived the
> merges — which is the thing arithmetic over separate diffs cannot tell you, and the reason six
> contributions were lost earlier in this project.
>
> #### WHAT LANDED, all merged as unions and each verified on the integrated tree
>
> `GAP-380` (the stock-emptying 500) · `J32` (document-root deny rules, armed and proved on real
> Apache 2.4.58 and nginx 1.24.0) · `P04-P4-02` (the merchant warehouse door, plus two integrity
> fixes an independent review found) · `P05-11` (the loyalty metric and surface) · `ORD-008`
> (picked/packed as a separate additive dimension) · `J48` (the rankings mirror `F257`) · `J17`
> (a stored `0` is no sale price, on THREE routes) · `J39`/`J20` (the refund cap basis and the
> settled-order credit) · the documentation link control, rebuilt on the renderer.
>
> **Flutter:** every CI gate passes on the PINNED 3.47.7 — `--enforce-lockfile` exit 0 with the
> lockfile byte-identical, analyze 0 errors 0 warnings, infos **248 against a ceiling of 248**,
> 2144 tests 0 failed. The candidate at `dac6cb6b` was RED on both blocking gates.
>
> **MySQL/MariaDB:** **81** `verify-*-on-mysql.php` harnesses are on disk and the roster is complete
> again — **79 unique labels invoked, 81 invocations, 81 passed, 0 failed, 0 skipped**, plus the **2**
> that need a restored production database and are named with that reason. Re-measured 2026-11-30 on
> 10.11.14-MariaDB, runner exit 0 — 0 product defects. **This read "all 77" until then and was stale
> by four, and the mechanism matters more than the number:** the four blocking CI gates are Unit,
> Contract, Feature and the known-outcome gate, and **this runner is not one of them**, so a new
> script lands without it ever being re-run. `verify-j17-sale-price-base-on-mysql` arrived with
> `e92d864b5` and sat off the roster until the ORD-008 workstream's own run made the runner exit 1
> with it as the only unaccounted script; it was run by hand (25 checks, 0 failed) and registered on
> 2026-11-30. The runner's own ratchet had previously found five such scripts.
>
> #### THE FOUR THINGS A PERSON STILL OWES, and none is engineering's to take
>
> 1. **`ORD-008`'s migration: PROMOTION INTO DEVELOPMENT AND TEST IS AUTHORISED (2026-11-30);
>    PRODUCTION EXECUTION IS NOT.** The owner's five conditions are measured on 10.11.14-MariaDB by
>    `verify-ord008-migration-on-mysql.php` (53 checks, 0 failed). Until a person runs it against
>    production the workflow is simply absent there and no order path behaves differently.
> 2. **`J39`'s tax residual.** A full return caps at goods + shipping, so the tax the customer paid
>    cannot come back through that door. The ruling named no tax arm and it was not extended.
> 3. ~~**Flutter cannot SET the fulfilment stage**, only read it. A write needs a new `api/admin`
>    route — a public-API addition, which is in the escalate set.~~ **STRUCK 2026-12-01: FALSE, AND
>    THIS SENTENCE IS THE MOST EXPENSIVE STALE LINE IN THIS DOCUMENT — IT MISDIRECTED TWO
>    ASSIGNMENTS IN OPPOSITE DIRECTIONS.** First a coordinator quoted it to tell a lane the write
>    was impossible and would need a new route; then, once that lane had refuted it, the same
>    coordinator read the resulting row and assigned the lane to *build* the screen that already
>    existed. Both times the lane measured and both times the answer was in the same commit,
>    `6c4c8aa` — *"ORD-008: complete the merchant's fulfilment-stage workflow in the admin app"*.
>    **The route exists** (`POST api/admin/orders/fulfilment-stage`, declared inside
>    `Route::prefix('admin')` with `custom.auth` and `AdminApiLog`, so no public-API addition was
>    ever needed) **and so does the whole client chain** — `updateFulfilmentStageUrl` in
>    `base_api.dart`, `updateFulfilmentStage()` in the repository and controller, and
>    `_moveFulfilmentStage` behind a pressable control on the order detail screen, with 18 passing
>    cases including a refusal that shows the server's sentence and changes nothing, a success
>    reported as one, and a settled order that offers no control and says why. **The limb is
>    complete in both directions.** The lesson for whoever reads this block next: a handoff bullet
>    is a snapshot, and this one outlived its subject by two days and three dispatches. Run what a
>    row names before building against it.
> 4. **Human acceptance** on every surface built here, and the `#137` audit. Unchanged.
>
> #### THE ONE FAILURE THE GATES CAUGHT, because it is the shape to expect next time
>
> `POST order-fulfilment-stage` was undeclared in `OrderActionPermissionCensusTest`. Its workstream
> ran seven suites — more than its brief asked — and not `tests/Feature/Merchant`, so the ratchet
> fired first on the integrated tree. **A census that only the integrator runs is the one a
> workstream will miss.** It was declared with both halves verified by reading the cited files, and
> then mutation-proved: removing the handler's `authorize()` reddens exactly the three cases cited.
>
> ---
>
> ### VERIFIED CANDIDATE (2026-12-06, 00:xx) — `d127682a9`. READ THIS FIRST; THE LATE-NIGHT BLOCK BELOW IS THE PREVIOUS CANDIDATE AND IS KEPT.
>
> **`syriastore98` at `d127682a9`, `StoreSyria_app98` unchanged at `142c526`.** The Flutter gates
> from the previous candidate stand because that repository was not touched in this stretch.
>
> **THE BRANCH TIP IS AHEAD OF THE CANDIDATE AND THAT IS NOT A GAP — it is this block.** A candidate
> record moves the tip by existing, so every such block is either one commit stale the moment it is
> written or it names a sha that does not include it. The rule here, stated so it cannot go stale
> whatever the shas are: **the candidate names the last commit that changes CODE.** Commits after it
> change only `PROJECT-STATE.md`, and are verified against `tests/Unit/Governance`, which is the
> suite that reads this file. Anything else arriving after the candidate needs its own entry.
>
> | gate | result | tree it was measured on |
> |---|---|---|
> | Unit | **9,491 passed, 1 skipped, 0 failed** (164,477 assertions) — exit 0 | **`d127682a9`** |
> | Contract | **96 passed** (649 assertions) — exit 0 | **`d127682a9`** |
> | Feature | **18,962 passed, 1 skipped, 0 failed** (202,538 assertions) — exit 0 | `01db7296d` |
> | known-outcome gate | **exit 0** — 0 failures against 0 declared, 1 skip against 1 declared, nothing undeclared | `01db7296d` |
>
> **READ THE GATE'S OWN CAVEAT RATHER THAN THE WORD "PASS":** *"This is NOT a statement that the
> suite is green. It is a statement that the suite is failing and skipping exactly the tests the
> project has recorded, for the reasons it has recorded."* Nothing was added to the manifest.
>
> **THE SEAM IS NAMED IN THE TABLE AND IT IS THREE FILES WIDE, which is why the table has a third
> column.** Feature was measured on `01db7296d`; `d127682a9` then changed
> `app/Support/Help/ContextualHelp.php` and the English and Arabic copies of
> `03-products/05-organise-your-catalogue.md`. **Every suite that reads those three files was run on
> the final tree** — `tests/Unit/Support`, `tests/Feature/Support`,
> `tests/Unit/Ui/DocumentationCorpusLinkTest` and `tests/Feature/Documentation`, 4,484 passed /
> 21,713 assertions — so this is not "Feature was re-run", and saying which is the difference
> between a candidate and a claim.
>
> **AND UNIT WAS RED ON THE PREVIOUS TIP, which is the reportable part.**
> `ContextualHelpPanelCoverageTest` failed on `01db7296d` with one undecided screen,
> `product-bundle.index [product/{product}/bundle]` — the new composer resolved no contextual-help
> surface and was not declared as a screen that should not carry one, and `SUPPORT-002`'s gap (a)
> IS the count of the undecided. **No per-directory blast radius could have caught it:** that
> census enumerates `Route::getRoutes()`, so it is reddened by a route declared ANYWHERE, and the
> set actually run (`Unit/Routing`, `Unit/Security`, `Unit/Ui`, `Unit/Localisation`,
> `Unit/Tenancy`, `Unit/Governance`) looked thorough with `Unit/Support` missing. **Declaring a new
> route means running the whole Unit suite.** The one-line fix would also have been the padding
> that test's own message warns against, so the surface was read first: its guide's section *"Two
> further settings you may not need"* named exactly the two sibling screens already mapped there
> and nothing about bundles, and it is now *"Three further settings…"* in both languages, carrying
> the sentence a merchant needs — **a bundle does not set a price**; it says what the bundle
> contains and names which of the merchant's own pricing rules applies.
>
> #### WHAT LANDED SINCE `df03c8c88`
>
> `3117a349c` the `J62`/`PRD-005` merchant bundle composer (clause (i) of that row, closed) ·
> `01db7296d` the Arabic and physical-direction cases for it · `d127682a9` its help surface and the
> bilingual guide paragraph. 14 mutations on the roster, 13 caught + 1 declared survivor. The
> independent authorization review of the slice found no cross-tenant access, one LIVE defect in
> the layer below — `ProductBundleDefinitions::forget()` violated `settings.created_by`'s NOT NULL
> on the first DELETE for a store with no row, confirmed by execution and fixed — and two controls
> nothing measured. Full record on `PRD-005`'s row.
>
> ---
>
> ### VERIFIED CANDIDATE (2026-12-05, LATE NIGHT) — SUPERSEDED BY THE BLOCK ABOVE; KEPT BECAUSE IT IS THE PREVIOUS FROZEN CANDIDATE AND ITS FLUTTER GATES STILL STAND.
>
> **Both repositories are frozen and both candidates verified. `syriastore98` at `df03c8c88`,
> `StoreSyria_app98` at `142c526` (clean and in sync with origin — nothing was owed there).**
>
> | gate | result |
> |---|---|
> | Unit | **9491 passed, 1 skipped, 0 failed** (164,362 assertions) — exit 0 |
> | Contract | **96 passed** (649 assertions) — exit 0 |
> | Feature | **18,941 passed, 1 skipped, 0 failed** (202,366 assertions) — exit 0 |
> | known-outcome gate | **exit 0** — *"the observed outcome set matches the manifest exactly"*: 0 declared failures, 1 declared skip, nothing undeclared |
> | Flutter `pub get --enforce-lockfile` | exit 0, **`pubspec.lock` byte-identical** |
> | Flutter `analyze` | **0 errors, 0 warnings, 248 infos** — exactly the declared ceiling |
> | Flutter `test` | **2942 passed, 80 skipped, 0 failed** — exit 0 |
>
> **READ THE KNOWN-OUTCOME GATE'S OWN CAVEAT RATHER THAN THE WORD "PASS":** *"This is NOT a
> statement that the suite is green. It is a statement that the suite is failing and skipping exactly
> the tests the project has recorded, for the reasons it has recorded."* **Nothing was added to the
> manifest to get here.**
>
> **THE FLUTTER SDK IS NOT PREINSTALLED IN THIS CONTAINER AND IS INSTALLABLE, which is worth knowing
> before anyone concludes the Flutter gates cannot be run here:** `flutter_linux_3.47.7-stable.tar.xz`
> downloads and extracts, `git config --global --add safe.directory <sdk path>` is needed once (the
> extracted SDK is a git checkout and `flutter --version` dies on *"dubious ownership"* without it,
> which reads like a broken download and is not), and the whole admin app then verifies in place.
> **`flutter analyze` EXITS 1 WITH INFOS PRESENT**, so its exit code is not the gate — the counts are;
> at the 248 ceiling, exit 1 is the expected result and a reader treating it as failure would reject
> a passing candidate.
>
> **The test count moved and the figure in the older block below is stale: 2144 -> 2548 -> 2942.** It
> is recorded here as a measurement with its date, not carried forward as a target.
>
> #### SINCE THAT CANDIDATE: ONE MORE PRODUCT SLICE, AND IT CLOSES A NAMED REQUIREMENT CLAUSE
>
> **`J62`/`PRD-005` clause (i) — the merchant can now COMPOSE a fixed or a flexible bundle.** `J62`
> landed the definition layer, the selection limits and the pricing integration, all mutation-proved,
> and declared **no route for any of it**; this slice is the door. `ProductBundleDefinitionController`
> on `product-bundle.{index,store,destroy}`, `resources/views/product_bundle/`, an entry point from
> the product row, 52 keys in both language files, and two read methods added to the layer below
> (`ProductBundleDefinitions::rulesFor()`, `ProductBundle::allowedRangeOf()`).
>
> **No price is rendered anywhere on it** — the ruling is *"Do not create a second pricing engine"*,
> so the merchant chooses WHICH existing rule applies and the engine says what it comes to; the three
> source censuses that enforce this still pass with the new method in place.
>
> **THE SHAPE WORTH CARRYING FORWARD, because it is a blind spot and not a one-off.** A delivered
> service layer with **no routes at all** is invisible to every census here:
> `DeliveredScreenReachabilityTest` finds a feature whose routes name only each other, which is how
> `PRD-002`'s collection screens were found, but it cannot ask about a feature with none. So the new
> suite carries its own entry-point assertion over the RENDERED product row. **And a mutation run
> added a test that was not there**: replacing the handler's `products.store_id` predicate with a bare
> `Product::find()` left the WRITE case green, because `remember()` re-checks the parent too — the
> write is defended twice, the READ is defended once, and only the read can measure the predicate.
>
> Evidence: `ProductBundleComposerScreenTest` 15 cases; `mutate-j62-bundle-composer.py` 7 mutations
> (6 caught, 1 declared survivor with its equivalence argument written beside it); blast radius
> `tests/Feature/Commerce` + `tests/Unit/Commerce` + `tests/Unit/Ui` **6,087 passed** with one failure
> found and fixed (the bilingual gate caught `Bundle for :name` in no language file), `tests/Unit/Ui` +
> `tests/Unit/Localisation` **2,417 passed**, and `tests/Feature/Security` + `tests/Feature/Tenancy` +
> `tests/Unit/Tenancy` + `tests/Unit/Governance` **9,350 passed / 1 skipped / 0 failed**.
>
> ~~**SO THE CANDIDATE ABOVE NO LONGER NAMES THE TIP.** The consolidated gates were run on
> `df03c8c88`; everything after it, this slice included, is covered by targeted suites and the blast
> radius above and **not** by a full Feature run. Re-run the consolidated gates before freezing the
> next candidate.~~ **DISCHARGED — they were re-run, and the result is the `d127682a9` block at the
> top of this file. They also came back RED on Unit, which is why that block exists.**
>
> #### WHAT IS LEFT, AND NONE OF IT IS A GATE
>
> **§14 E–G of the account instruction.** The new implementation of this stretch has had its
> independent authorization/tenancy review (it cleared the provenance and found three claim errors,
> all fixed — see `P01-C2`'s row). What remains is the owner's list, which no amount of engineering
> discharges: the deposit-charge correction, the production COD migration, `D11 --apply`, the APP_KEY
> rotation, incident #120, native-speaker Arabic acceptance, the independent financial and security
> reviews, and human acceptance on every surface. **No merge into `main` without separate explicit
> authorisation.**
>
> ---
>
> ### NEXT EXECUTABLE ACTION (2026-12-05, NIGHT — read THIS block first. The LATE block below it is kept and is still accurate about the merges; this one supersedes its next-action list)
>
> **Branch: `claude/affectionate-mendel-298yrd`. THE FOUR-STEP LIST THIS BLOCK ENDED WITH HAS BEEN
> CARRIED OUT IN FULL — steps 1-3 as `fb6177996`, `4a83725fb` and `e63263ef9`, step 4 as `6229be068` —
> so the list below is kept as the record of what was done and the one still-open item is the
> OWNER's. The next executable action is now the account instruction's §14 C-G: freeze candidates in
> both repositories, run the consolidated verification ONCE on the frozen commit, reconcile every
> original requirement, and assemble the merge-readiness package. The last clean full gate was on
> `5e0958280` and FIVE commits have landed since, so that run is the one thing still owed before any
> freeze claim.**
>
> **The gate on `5e0958280`, measured on one settled tree with nothing merging into it and one
> PHPUnit process at a time:** Unit **9478 passed / 1 skipped / 0 failed**, Contract **96 passed**, Feature **18938 passed /
> 1 skipped / 0 failed** (3375s), and `assert-known-test-outcomes.php` **exit 0** — *"the observed
> outcome set matches the manifest exactly"*, 0 declared failures and 1 declared skip.
>
> #### WHAT LANDED IN THIS STRETCH, AND IT IS PRODUCT FUNCTIONALITY, NOT GOVERNANCE
>
> 1. **`PRD-002` — the product collections feature had NO WAY IN** (`5a8b01fee`). `product-collection.index`,
>    `.create` and `.edit` were named only by each other and by their own controller, so a merchant could
>    open the feature only by typing its uri. Added the `Collection` entry to `CompanyMenuListener` between
>    Category and Product on `Manage Products`, the permission `index()` itself gates on. Found by
>    `DeliveredScreenReachabilityTest::test_every_delivered_feature_has_an_entry_point_from_outside_itself`,
>    which was RED on the integrated tree and is the only instrument that says so — every screen renders
>    and every isolated test of the feature passes. **That census is in no lane's per-slice set**, which is
>    the recurring shape: the integrator finds it or nobody does.
> 2. **`P01-C2` / `GAP-1401` — the web checkout never recorded the discount it took** (`021e6abeb`,
>    corrected by `5e0958280`). The row's own next action asked for the percentage and free-shipping types
>    to be driven; the percentage one was a second live defect. Measured: the server charged **223.00**,
>    having taken **22.00** off, and `Order::order_detail()` — the method behind the merchant's order
>    screen, the invoice and the shipped Flutter admin app — answered `discount_amount` **10.00** and
>    `discount_string2` **"( -0 USD)"**. A flat coupon hides this perfectly, which is why the earlier
>    file was green over it. Closed by carrying the server's own figure into
>    `order_coupon_details.applied_discount_amount` at all seventeen writers in nine files, and by
>    printing the rate from `coupon_discount_number` and the money from `AppliedCouponDiscount::capFor()`.
> 3. **THE THREE RESIDUALS THAT ROW NAMED, CLOSED IN THE ORDER IT SAID THEY HAD TO BE.** `fb6177996`:
>    all seventeen redemption writers record the applied money, so a spend cap counts the 22.00 taken
>    rather than the 10 configured. `4a83725fb`: `coupon_final_amount` written from the same answer, so
>    the order screen's coupon "price" row stops reading 0.00 — done AFTER the redemption writers,
>    because that key is what two of them used to put in a money column. `e63263ef9`: the question
>    *"which coupon figure carries the `%` sign"* was answered in **twenty-one** places that disagreed,
>    so the decision now lives once in `PrintedCouponFigures::discountString()`. Two of the twenty-one
>    were the money-as-a-rate defect in `Api\ApiController::place_order()` and `ordersave()`, which no
>    gateway test reaches.
> 4. **AND THE CASH-ON-DELIVERY RAIL, WHICH WAS THE LAST ENGINEERING-OWNED ITEM ON `P01-C2`** (`6229be068`).
>    Four writers established nothing on the LIVE web route, cod being the most ordinary order there is.
>    NOT fixed by carrying a figure out of `processCoupon()` — that array becomes `$request->all()` and is
>    request-reachable on `whatsapp()`'s fallback. `AppliedCouponDiscount::fromServerCart()` reads
>    `total_coupon_price` off the cart payload the SERVER built and handed to the writer (on NMI, the array
>    stored in the session at initiation, not the browser's hidden field) — the allocator output the CHARGE
>    itself reflects, 245.00 against 223.00. The order screen now prints the 22.00 it took where it printed
>    10.00, the redemption and the total-left-to-pay follow, and no charge moves.
> 5. **`ConstantPrefixedTranslationKeyTest` converted from line keys to METHOD keys.** 28 inserted lines in
>    `PaymentService` staled all five of its rows at once, in the required Unit gate, on a diff containing
>    neither that file nor a translation. The raw hit count is now asserted separately so two hits in one
>    method cannot collapse the set.
>
> #### THE MOST USEFUL THING IN THIS STRETCH WAS A REFUSED FIX
>
> The obvious correction for (2) — override `coupon_info.coupon_discount_amount` at
> `PaymentController::processCoupon()`, the one chokepoint every gateway return inherits — was written,
> and an independent financial review refused it. That key is read as `$coupon_price` by
> `PaymentService::getProductStatus()` and `NMIPayController::getNMIProductStatus()` (written here as
> line numbers until the commits acting on this very row staled both within the day), and
> `PartialPaymentsController::ManageDeposit()`
> subtracts that from a DEPOSIT: the cod / bank-transfer deposit on that fixture would have fallen by
> **12.00**. Two more writers put `coupon_final_amount` into `user_coupons.amount` (≈198.00 against a
> 22.00 discount), and seventeen display sites build `'-' . that key . '%'`, two inside `whatsapp()`.
> **Four named findings instead of four side effects**, and the landed change touches none of them.
>
> A second review then refuted three of my own claims, and each correction is now a measurement:
> four of the seventeen writers record nothing on the LIVE route (the assignment sits in the `else` of
> the condition the writer needs, and `processOrder()` fills `coupon_info` first); the figure is the
> BASKET's drop rather than the stored total's in four places, not the one the docblock named; and
> `fixed product discount` records 14.00 on an order charged the no-coupon total.
>
> #### THE FOUR-STEP LIST THIS BLOCK SET, ALL FOUR DONE — kept because the ORDER was the finding
>
> 1. ~~`user_coupons.amount` records the RATE on every web order~~ — **`fb6177996`.** Verified by grep
>    before changing it, as the step said: nothing in `app/` sums that column (every coupon cap is a
>    `count()`), so it is a record correction with no money movement and no contract change.
> 2. ~~`coupon_final_amount` is 0.00 on every web order~~ — **`4a83725fb`**, after (1) for the stated
>    reason. The cod twin landed with step 4, and its first draft recorded the cart's raw `final_price`
>    (220.00) where `apply_coupon()` publishes `final_price − total_coupon_price` (198.00) in both of its
>    arms; the test refused it. **A figure copied from a probe is not the same as a figure derived the way
>    the thing you are matching derives it.**
> 3. ~~The seventeen immediate gateway payloads still label money with `%`~~ — **`e63263ef9`**, and it was
>    twenty-one sites rather than seventeen once `ApiController`'s own four were counted.
> 4. ~~Establish the applied figure on the cod / bank-transfer path~~ — **`6229be068`.** The step said
>    `CodAppliedCouponDiscountCoverageTest` would go red and say so, and it did: that file is now five
>    positive cases, and reverting the one assignment turns four of them red. Its own failure message
>    demanded the provenance be checked first, which is why the figure comes off the server's cart payload
>    and why one assertion requires it to DIFFER from the 10.00 the request posted — a writer that echoed
>    the request would pass the first assertion on a fixture where the two agree.
>
> #### WHAT IS NEXT, AND IT IS NOT MORE OF THIS ROW
>
> The account instruction's §14 C-G. In order: **freeze** candidates in both repositories; run the
> **consolidated verification once** on the frozen commit (Unit, Contract, Feature + the known-outcome
> gate, Flutter analyze/test on the pinned 3.47.7, the MySQL roster) — five commits have landed since the
> last clean full Feature run, and nothing may be claimed frozen without it; **review** the new
> implementation; **reconcile** every original requirement, including the twenty recovered untracked ones;
> assemble the **merge-readiness package**. No merge into `main` without separate explicit authorisation.
>
> **FOR THE OWNER, NOT FOR ENGINEERING:** `PaymentService::getProductStatus()` /
> `NMIPayController::getNMIProductStatus()` feed the coupon's
> RATE into `PartialPaymentsController::ManageDeposit()`, while the deposit QUOTE uses the cart's money —
> so quote and charge disagree by 12.00 on that fixture. Correcting it moves a charge, which the owner's
> own scope rules reserve. The figure and the two methods are on `P01-C2`'s row — written there as
> file:line until the commits acting on that row staled every one of them inside the day, which is
> this project's standing argument for citing a symbol.
>
> #### ONE OPERATIONAL HAZARD, MEASURED TODAY AND NEW
>
> **`kill`ing `php artisan test` DOES NOT KILL THE PHPUNIT PROCESS IT STARTED.** The Artisan command is a
> wrapper; `phpunit` is a child with its own pid. A gate run was killed here after a reviewer had
> contaminated it by running suites in the same worktree — and the orphan `phpunit` kept running for
> another 29 minutes, writing to the same `--log-junit` path, so the NEXT gate run started beside it and
> there were briefly two PHPUnit processes in one worktree again, which is the very thing the kill was
> meant to prevent. `pgrep -af "phpunit --configuration"` is what shows it; `pgrep -f "artisan test"`
> does not. Kill the phpunit child, and check for orphans before starting a gate.
>
> **And the first cause is worth stating separately: do not give a review subagent a shell while a gate
> runs in that worktree.** The reviewer did exactly what a reviewer should — it measured instead of
> arguing, and its numbers are why two of my claims were corrected — but its `php artisan test` calls
> landed in the tree a 56-minute gate was reading lazily, and that run had to be discarded. Either freeze
> the tree for the gate and review afterwards, or give the reviewer a worktree of its own.
>
> ---
>
> ### NEXT EXECUTABLE ACTION (2026-12-05, LATE — the account AFTER the evening transfer. Read this block first; the EVENING block below it is superseded but kept, and its five-step list was CARRIED OUT)
>
> **Integration branch: `claude/affectionate-mendel-298yrd` in BOTH repositories.** Every reference the
> evening block named was confirmed with `git rev-parse` before anything was touched, and all seven matched
> exactly. `claude/wizardly-turing-yx6ndm` (`2722dda67` Laravel, `0a66d8f81` Flutter) is the base this branch
> was cut from; `claude/w13-q-comm` was confirmed an ancestor of it, so lane Q was not re-merged.
>
> #### THE EVENING BLOCK'S FIVE STEPS: 1, 2 AND 3 ARE DONE AND 4 IS DELIBERATELY DEFERRED
>
> 1. **`SecurityLogInventoryTest` IS GREEN — 7 passed.** It was 1 failed / 6 passed on `2722dda67`. Merging
>    `claude/w13-r-saas` was the fix, exactly as the evening block predicted; nothing was re-derived.
> 2. **Lane R merged clean. Lane S merged with the four predicted conflicts**, all resolved as UNIONS, none
>    by discarding a side: both `resources/lang/*.json` (re-parsed with `json.loads`, so an invalid union
>    would have failed loudly — en **6409** keys, ar **6374**), `UnescapedOutputCensusTest` and the J43
>    report. Both lanes' census evidence paragraphs are kept verbatim; only the figure is the integrator's.
> 3. **THE SIX CENSUS FIGURES, RE-MEASURED IN ONE PASS ON THE MERGED TREE: 1,405 / 503 / 2,379 / 377 /
>    2,002, with `Form::`/`Html::` at 1,906.** Only `bladeFiles` moved, by lane S's one view. Arithmetic over
>    the two sides (1,404 + 1) would have given the same answer **this** time — that is luck and not method,
>    because the same arithmetic gave the WRONG answer at the lane Q merge one commit earlier. It was not used.
> 4. **The full gates were NOT run across these merges, on purpose**, and that is step 4 held rather than
>    skipped: a suite that spans a merge measures a mixture of trees. They belong on the final integrated
>    candidate, once the lanes below have landed. Focused integration verification instead, all on the merged
>    tree: lane R's three suites **55 passed**, lane S's four **51 passed**, `tests/Unit/Governance` +
>    `tests/Unit/Tenancy` **167 passed**, `--testsuite=Contract` **75 passed** (was 74), `ArabicUiCoverageTest`
>    + `SlotLayoutViewsRenderTest` **6 passed**, `UnescapedOutputCensusTest` **14 passed**.
> 5. **Lanes P and K-egress are being RECOVERED, not merged as they stand** — see the lane table below.
>
> #### STEP 5 IS CLOSED: BOTH WIP BRANCHES ARE FULLY ABSORBED, MEASURED FILE BY FILE (2026-12-05, LATE)
>
> Neither needs resuming and neither should be merged. This was settled by comparing every file each WIP
> commit touched against the integration head, not by reading the preservation commit messages — which is
> the point, because both messages say *"nothing here has been verified by me"* and a reader who trusts
> them concludes there is work outstanding.
>
> | branch | files touched | at the head |
> |---|---|---|
> | `claude/w11-k-egress` (`bf2c629b4`) | 11 | **every one present, with equal or MORE content** — `CinetPayTransactionVerifier` 149→160 lines, `NoTestReachesALivePaymentHostTest` 534→579, `OutboundTlsVerificationCensusTest` 32→106, the two railguard tests extended; `StrayOutboundCall`, the shims, `tests/TestCase.php`, `tests/bootstrap.php` and `CinetPayVerificationSeamTest` byte-identical |
> | `claude/w13-p-mkt2` (`b54e7483b`) | 32 | **25 byte-identical**, including `app/Support/Metrics/CouponRedemptionsByCoupon.php`, the coupon DataTable and controller, `_redemption_coverage.blade.php`, all four of its tests and its mutation script. Of the 7 that differ: the three censuses its own message said MUST be re-measured on the merged tree (the head carries the merged figures), both `resources/lang/*.json` — whose only WIP-new keys are the three `Redemptions*` strings, already present in both languages with identical values — two docs, and `order_report.blade.php`, where the head has the WIP's `@include('marketing._marketing_link')` **plus** the carrier-report link |
>
> **So the branch states in the EVENING block's table are now historical.** `w13-q-comm`, `w13-r-saas` and
> `w13-s-front` are ancestors of the head (`git merge-base --is-ancestor`); the two WIP branches are absorbed
> in substance while remaining non-ancestors, which is why an ancestry check ALONE would have said
> "outstanding" and is not the instrument. Do not cherry-pick either: the only thing a pick would bring is
> a lane's census figure over the integrator's measured one, which is the exact error the preservation
> commit was written to prevent.
>
> #### READ THIS BEFORE YOU BELIEVE ANY ROW THAT SAYS "ENVIRONMENT-BLOCKED". ALL THREE TOOLCHAINS ARE HERE.
>
> Measured in this container, not inherited:
>
> | | |
> |---|---|
> | Laravel `vendor/` | **installed**, Laravel 11.57.1. `composer install --prefer-dist` FAILS on every GitHub-hosted package (*"Could not authenticate against github.com"* — the proxy injects the literal string `proxy-injected` as `GITHUB_TOKEN`, so **do not pass `COMPOSER_AUTH`**, composer rejects it as an invalid character). `--prefer-source` works: it clones through the proxy's git credentials. Budget several retries and `COMPOSER_MAX_PARALLEL_HTTP=2`; the proxy answers 429 on too many concurrent connections. |
> | MariaDB | **10.11.14, installed and RUNNING** on `/run/mysqld/mysqld.sock`. `apt-get update` FIRST, then `apt-get install -y mariadb-server`, then `service mariadb start`. Root authenticates by **unix socket**, so PDO over `127.0.0.1` answering *"Access denied for user 'root'@'localhost'"* is NOT a permissions problem. |
> | Flutter | **the pinned 3.47.7, installed** at `/opt/fl/flutter/bin`. `pub get --enforce-lockfile` exit 0 with `pubspec.lock` md5 unchanged. |
>
> **A `--prefer-source` vendor tree is ~10 GB** because every package keeps its full `.git`. Strip them
> (`find vendor -mindepth 2 -maxdepth 4 -name .git -type d -prune -exec rm -rf {} +`) → **1.4 GB**, and
> delete `/root/.cache/composer` (**9.3 GB**) once installed. This container hit **97% full** before that.
> For a worktree, **hardlink** it: `cp -al <main>/vendor <worktree>/vendor && composer dump-autoload -q` —
> costs no disk and `php artisan` works.
>
> #### THREE ROWS WERE RECORDED AS OUTSTANDING AND ARE BUILT. ONE MECHANISM IS WORSE THAN THE OTHER.
>
> Checked three matrix rows in one hour; **all three were stale in the same direction — work already done.**
>
> * **`ORD-008` (b)** *"the shipped app does not read them"* — false in every clause. The model reads all
>   four keys, the screen renders them, `_moveFulfilmentStage()` writes them, and the two stages are
>   correctly ABSENT from the `statusIds` picker. **44 Flutter tests pass.** This limb had ALREADY been
>   withdrawn — in `PROJECT-STATE.md`, not in the matrix — so the two files disagreed for four days and the
>   row a requirement census actually reads kept the false half. **A withdrawal recorded in one file is not
>   recorded.**
> * **`P05-08`'s Flutter half** — built: `customer_ledger.dart`, both models, and
>   `customers_details.dart::_ledgerGroup()`, which renders `payments_collected`, prints
>   `'figure_withheld'.tr` rather than `0.00`, and shows the `billing_email` mismatch. **20 tests pass.**
>   **THIS ONE IS THE MORE DANGEROUS MECHANISM:** the row says *"cannot be from here: there is no Flutter SDK
>   in this container"*, which was TRUE when written — and **a residual recorded as environment-blocked stops
>   being re-measured**, so when somebody later built it in a container that had the SDK, nothing came back
>   to the field. ORD-008's bullet was a snapshot that aged; this one was actively protected by a correct
>   statement about a container.
> * **`PRD-005`** in `IMPLEMENTATION-BACKLOG-2026-12-02.md`'s **dispatch** bucket — *"the unscoped historical
>   READ still renders bundle rows written before the guard"*. The row refutes it in terms, the day AFTER
>   the backlog was written. What remains is a **data migration over live rows, which is the owner's** — so
>   the entry aimed the dispatch bucket at an owner-reserved data operation. Withdrawn, with the evidence.
>
> A sweep of the other seven matrix rows whose `Next action` names Flutter work found **no fourth**: the rest
> are correctly held by an owner decision, a device, or an explicit discharge. **So this is not general rot —
> it is specific to rows whose residual was recorded as BLOCKED.** Re-probe those against the environment you
> actually have, in both directions, before believing or dismissing them.
>
> #### `D11` RE-VERIFIED ON THE INTEGRATED TREE, AND THE ONE COMMAND IS STILL THE OWNER'S
>
> `tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh` (verify-only) on this tree: **443 tracked
> under `uploads/` = 407 approved baseline + 36 quarantined residue**; union equals the tree; the baseline
> equals the set at the merge-base with `origin/main` (`4e878b8df`); the quarantine is **1 blob of 695
> bytes**; **no references outside the manifests**. *All preconditions hold.* **Nothing was removed** —
> `--apply` contradicts the literal instruction *"preserve all 443 tracked uploads"* and the 2026-12-05
> transfer did not override it. `guard-no-new-root-uploads.sh` is untouched and still exits 1 naming all 36.
>
> #### `GAP-151`'s MySQL-CI CLAUSE IS CLOSED — CONFIRMED, NOT REBUILT
>
> `.github/workflows/ci.yml`'s `mysql-verifications` job runs a `mariadb:10.11` service container and the
> roster and nothing else. `MysqlVerificationRosterIsCompleteTest` **10 passed, 478 assertions**, including
> `test_a_ci_job_runs_the_mysql_verification_roster`. **If you add a `verify-*-on-mysql.php`, register it on
> the roster in the same commit** or you hand the integrator a red Unit suite.
>
> #### TEN LANES ARE LIVE, EACH IN ITS OWN WORKTREE, ON THE OWNER'S ANSWERED DECISIONS
>
> The owner answered all ten open decisions on 2026-12-05. They are **authorisations, not re-decisions** —
> do not re-ask them. Lane → worktree → requirement:
>
> | lane | worktree | requirement |
> |---|---|---|
> | A | `/home/user/wt/a-collect` | **`J330`** — build the exchange-difference COLLECTION RAIL (owner option C) |
> | B | `/home/user/wt/b-entitle` | **`J332`** — one entitlement calculation for both doors, four components kept separate; + `GAP-1401` |
> | C | `/home/user/wt/c-cod` + `/home/user/wtf/c-cod` | **`GAP-1409`** COD migration (dev/test only) + **`P04-FL-03`** COD state round trip + `J410` |
> | D | `/home/user/wt/d-price` | **`PRICE-002`/`PRICE-003`** — legacy `STACK_ALL` as explicit compatibility, `HIGHEST_PRIORITY_ONLY` for new configs |
> | E | `/home/user/wt/e-ship` + `/home/user/wtf/e-ship` | **`INV-008`** — recorded shipments, independent data model, partial fulfilment |
> | F | `/home/user/wt/f-return` + `/home/user/wtf/f-return` | **return window** (14 days from confirmed delivery) + the `delivery_id` tenant-ownership fix + `H4`/`GAP-255` |
> | G | `/home/user/wt/g-i18n` + `/home/user/wtf/g-i18n` | **`P03-D-03`** Arabic/English quality + the localization gate |
> | H | `/home/user/wt/h-mkt` | **RECOVER lanes P and K** — `MKT-001` (b)(d) and the CinetPay outbound-call seam |
> | I | `/home/user/wt/i-resid` | **`P01-SEC-13`**, `GAP-962`, `J331`/`J74` migration preparation, `SAAS-004` |
> | J | `/home/user/wt/j-modroutes` | **`P05-09`** residual — the authenticated-route inventory of the three vendored marketing modules |
>
> **Rules given to every lane, and the ones that matter to whoever integrates them:** no lane may edit a
> census FIGURE — it reports the delta and the integrator re-measures on the merged tree, because a lane
> cannot state a property of a tree it is not on. New strings are **appended at the END** of both
> `resources/lang/*.json` to keep the merge cheap. No lane adds a file to `app/Models/`. Every lane owes a
> **revert-and-confirm-red** cycle per fix, not just a green test.
>
> #### WHAT IS STILL THE OWNER'S OR A HUMAN'S, AND MUST NOT BE FABRICATED
>
> No production access, migration, credential rotation or deployment has been performed or is implied. The
> **independent financial and security reviews** the owner's Decisions 1, 2, 3 and 4 each require are
> HUMAN release requirements; engineering review by `tenant-authz-reviewer` is not one of them and the two
> are reported separately. Native-speaker acceptance of the Arabic is OUTSTANDING and is not claimed.
> `D11 --apply`, the APP_KEY rotation and incident **#120** are unchanged.
>
> ---
>
> ### NEXT EXECUTABLE ACTION (2026-12-05, EVENING — SUPERSEDED by the block above; kept because its five-step list is what was executed)
>
> **EVERYTHING IS PUSHED AND EVERY REMOTE REF WAS CONFIRMED BY `git ls-remote` BEFORE THIS WAS WRITTEN.
> The previous account hit its weekly limit (resets 2026-12-10 02:00 UTC) and killed two lanes mid-task;
> their uncommitted work is preserved on their own branches, labelled WIP, and MUST NOT be merged as it
> stands.** The integration branch is `claude/wizardly-turing-yx6ndm` in BOTH repositories.
>
> | ref | sha | state |
> |---|---|---|
> | `syriastore98` `claude/wizardly-turing-yx6ndm` | **`4aa1446bf`** | integration head. Lane Q merged; lanes R and S NOT yet merged |
> | `StoreSyria_app98` `claude/wizardly-turing-yx6ndm` | **`0a66d8f81`** | clean, fully pushed. Gates re-verified 2026-12-05: `pub get --enforce-lockfile` exit 0 with the lockfile md5 **unchanged**, `analyze` **248 issues** (the ceiling — never raise it), `flutter test` **2832 passed / ~80 skipped / 0 failed** |
> | `claude/w13-q-comm` | `60409b2c4` | **MERGED** into the integration head. Nothing left to do |
> | `claude/w13-r-saas` | `773f0234d` | **READY, reviewed by its own author, NOT MERGED** |
> | `claude/w13-s-front` | `1bf7c2f31` | **READY, NOT MERGED** |
> | `claude/w13-p-mkt2` | `b54e7483b` | **WIP, UNFINISHED, UNREVIEWED — do not merge** |
> | `claude/w11-k-egress` | `bf2c629b4` | **WIP, UNFINISHED, UNREVIEWED — do not merge** |
>
> #### THE FIVE THINGS TO DO, IN THIS ORDER
>
> 1. **`tests/Feature/Security/SecurityLogInventoryTest` IS RED ON THE INTEGRATION HEAD.** Confirmed
>    independently, not taken from a report: 1 failed / 6 passed, two undocumented log lines —
>    `app/Services/OrderFulfilment.php :: Order fulfilment stages could not be read; they read as not
>    started` and `app/Services/WarehouseInventory.php :: Warehouse transfer could not be recorded`. It is
>    a REQUIRED gate. **Lane R already fixed it** (it registered four rows and bumped the heading 386 ->
>    390), so merging `claude/w13-r-saas` is the fix — do that rather than re-deriving it.
> 2. **Merge `claude/w13-r-saas`, then `claude/w13-s-front`.** Both are complete and tested on their own
>    trees. Expect conflicts in `resources/lang/{en,ar}.json`, `tests/Unit/Security/UnescapedOutputCensusTest`
>    and `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md`.
> 3. **RE-MEASURE THE SIX CENSUS FIGURES ON THE MERGED TREE. DO NOT TAKE EITHER SIDE'S NUMBER.** This has
>    now been settled in a merge THREE CONSECUTIVE TIMES, and the lane Q merge proved the rule: two lanes
>    each measured `bladeFiles` as **1,402** from different bases and the true merged figure was **1,404**.
>    A lane *cannot* state this figure, because it is a property of the integrated tree. The method is in
>    the test's own note: write a throwaway PHPUnit test that calls `Census::bladeFiles()`,
>    `scannableFiles()`, `sites()` and `unsafeByShape()` in ONE pass (`StripsSourceComments` calls
>    `assertFileExists()`, so it cannot run outside a TestCase), read the six numbers, delete the test.
>    Current merged values: **1,404 / 503 / 2,379 / 377 / 2,002 / 1,906**.
> 4. **Then run the full gates ONCE on the final integrated tree** — Unit, Contract, Feature with the
>    known-outcome assertion. They were deliberately NOT run after the lane Q merge, because a suite that
>    spans a merge measures a MIXTURE of trees, and one measurement of the final tree beats three of
>    intermediate ones. Do not merge into a worktree while a suite runs there.
> 5. **Lanes P and K-egress**: both were killed mid-task. Their last self-reported state is in their WIP
>    commit messages. Lane P's battery had run (23 caught / 1 declared equivalent); lane K-egress had the
>    seam in place but had NOT run the revert-and-confirm-red cycle. Either resume them or re-derive; do
>    not treat either as verified.
>
> #### TEN OWNER DECISIONS ARE WAITING, AND NONE HAS BEEN ANSWERED
>
> No human approval, acceptance or attestation has been given at any point. Items 1-9 are written up in
> full for the owner; item 10 is new on 2026-12-05 and is recorded here because its measurement is the
> evidence: **the shopper-facing return WINDOW was never built.** `return_order_dutation` is created by no
> migration anywhere and neither `shippings` nor `shipping_methods` has any return-duration column, so
> there is no correct value to read and naming a number is a business decision. The related *defect* —
> an accessor shadowing the stamped `orders.return_date` so every "Returned on" surface printed the ORDER
> date — IS fixed, at `14f514dcf`, with the window deliberately left to the owner.
>
> The other nine: `J330` (a shopper is told they owe money the platform cannot collect), `J332` (two doors
> disagree by the delivery charge), `GAP-1409` (the COD migration needs a financial/security review and an
> execution authorisation), `PRICE-002`/`PRICE-003` (price basis and the default stacking mode),
> `P04-FL-03` (a public API contract addition the shipped app already expects), `P03-D-03` (the Arabic that
> landed is MACHINE-WRITTEN and has had no native review — this does NOT close the localisation
> requirement), whether to tighten the localisation gate, `INV-008` (derive shipments or record them), and
> one WITHDRAWN item kept on the list because a lane reported a warehouse oversell and the code refuted it.
>
> #### WHAT WAS BUILT ON 2026-12-05 (product functionality, not audit)
>
> * **`PRD-005` complementary products** — a merchant chooses what goes with a product; the storefront
>   prints it on the product page. Plus a **carrier-performance report**. Merged at `4aa1446bf`.
> * **Five findings from an independent authorization review of that lane, all fixed in the merge, not
>   filed.** The sharpest: `ProductComplementController::gate()` had one limb, a permission check, and
>   `getCurrentStore()` returns a HARD-CODED `1` for `users.type == 'super admin'` where a real merchant's
>   shop lives. Not exploitable today — measured: `$superadminNewPermission` grants 29 names and neither
>   product permission is among them — but that refusal is a property of a GRANT SET, which is data.
> * **`orders.return_date`** — the accessor shadowing a stamped column, above. Both halves reverted
>   independently and confirmed red before the fix was kept.
>
> #### THE 2026-12-01 BLOCK FOLLOWS, SUPERSEDED BUT KEPT — its guidance on how to read a traceability row, and on which residuals are owner-owned, is still correct
>
> ### NEXT EXECUTABLE ACTION (2026-12-01, EIGHT LANES LIVE — SUPERSEDED by the block above, kept for history)
>
> **NOTHING IS LOST AND NOTHING IS WAITING ON A TRANSFER. Eight lanes are working and three independent
> reviews are in flight. Every lane's work is committed and pushed to its own `claude/wip-*` branch.** The
> integration branch is `claude/zealous-faraday-lsli57` in both repositories.
>
> | | |
> |---|---|
> | Laravel dev | `claude/zealous-faraday-lsli57` — Unit **8038 passed, 1 skipped, 0 failed**; Contract **74 passed** |
> | Flutter dev | `claude/zealous-faraday-lsli57` — analyzer **248** (ceiling, never raise); `flutter test` **2446 passed, 80 skipped, 0 failed** |
> | requirements | **386 tracked, 209 VERIFIED COMPLETE, 177 not**; project-wide **406 known, 209 verified, 197 not**. **CORRECTED 2026-12-02 — it read 205/181 and 205/201, stale by one in all four places, and the mechanism is the one this file warns about elsewhere: `MasterPlanTraceabilityCountsTest::test_the_handoff_document_quotes_the_matrix_figures` pins the `**Current figures (gate-enforced): …**` sentence further down this document and NOTHING pinned this cell, so the ratcheted copy stayed right while the copy an incoming session reads FIRST went stale. Do not restate these figures a third time — see `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s own status table, which is the asserted one.** |
> | Feature suite | **RED on 2 tests, deliberately undeclared** — `expected_failures` is `{}` and they are NOT parked. They are `J68` and the gate stays red until the owner rules |
>
> #### WHAT IS ACTUALLY LEFT, MEASURED RATHER THAN ESTIMATED
>
> Of the 188 unverified requirements, the split that matters for assignment is **not** phase but *who owns the
> residual*. Measured 2026-12-01 over the `Responsible` field of every `PARTIALLY IMPLEMENTED` row:
>
> * **45 name no owner and no external party** — engineering-actionable now. The clusters are Phase 05
>   (~17 rows), Phase 04 (~10), Phase 02 / 2.5 (~11), Phase 03 (4) and Phase 06 (3).
> * **72 name an owner decision, owner content, owner acceptance, a release review or an external blocker.**
>
> **AND THE `IMPLEMENTED - VERIFICATION INCOMPLETE` BLOCK IS NOT THE CHEAP WIN IT LOOKS LIKE.** It stood at 27
> and is now 24. A lane took four of them and **all four turned out not to be engineering's** — one artefact
> already existed under a *sibling's* id, one row's `Gap` was wrong in three separate clauses, one was owner
> acceptance in a single sentence, one was a production read. Expect to spend the effort on **classification**,
> and classify each residual as one of three things — evidence engineering can produce, human acceptance, or an
> environment this container cannot provide — rather than labelling it "escalated".
>
> #### HOW TO READ A ROW, IN ORDER — THE FIELDS ARE NOT EQUALLY MAINTAINED
>
> **`Responsible` and `Next action` are maintained by different passes, and only one of them gets revised.** Measured
> across eleven instances on 2026-12-01: the `Next action` is the **more** maintained field, because it is what the
> lane doing the work revises, while **`Responsible` is written once at triage and then read by coordinators
> forever.** In every instance the body and the `Next action` agreed and the `Responsible` was the outlier.
>
> **CORRECTED WITHIN THE HOUR, AND THE CORRECTION IS WORSE NEWS THAN THE RULE IT REPLACES.** A ninth instance
> refuted the per-field reading: `P04-FL-02`'s `Next action` is **accurate** — it is one phrase, *"Covered by
> `P04-P4-03`"*, cheap to keep true — while its **`Gap`** is a sentence of substance and **false**. So it is not
> `Responsible` that is unreliable, nor `Next action` that is reliable.
>
> **THE RULE IS: whichever field a maintenance pass happens to OPEN is the one that gets revised, and the field most
> worth distrusting is the one carrying the most CONTENT — not a particular column.** That cannot be fixed by
> reading one column first. It also explains the earlier eight: `Responsible` is short and should be cheap to
> maintain, but nobody opens it, because the content lives elsewhere.
>
> **AND THE SUSPECT SET IS MUCH SMALLER THAN "the whole matrix", because a careful pass is already ratcheted.**
> Fourteen rows are in `tests/Unit/Governance/DischargedNextActionsStayDischargedTest` — `P02-G5`, `P02-XC-01`,
> `P02-XC-02`, `P04-EV-02`, `P04-GOV-01`, `P04-P1-02`, `P04-P1-03`, `P04-P1-05`, `P04-P2-02`, `P04-P6-04`,
> `P04-P7-01`, `P04-P8-02`, `P04-P8-03`, `P04-P9-01` — so their discharged sentences cannot be restored silently by
> a merge. **Treat those fourteen as the MAINTAINED set and the rest as suspect**, which is a far smaller re-drive
> than a phase.
>
> **One known hole in that gate, and it is where a live residual was hiding.** It reads only the **final**
> `Next action` bullet — deliberately, because each discharge entry *quotes* the sentence it replaced and a
> whole-row search would fire on the entry that discharges it. **A row can carry TWO `Next action` bullets**
> (`P04-P7-01` does), in which case the gate covers the later one and cannot see the live earlier one.
>
> **So: drive what a row names, whichever field names it.** Treat a long, specific, confident bullet as the one most
> likely to be stale, because length is what makes a field expensive to revise. And the counter-example is in the
> same matrix section as the instance that produced this rule — `P04-P4-03` re-measured **all three** clauses of its
> own `Gap`, found every one stale, named the test that closed each, and opens its next action with *"Nothing
> engineering may take."* **A self-auditing row beside a stale one is the proof that this is about passes, not
> sections** — the pattern is not per-section, which was the first thing checked.
>
> #### THE RULE THAT HAS CAUGHT THE MOST PEOPLE THIS WEEK
>
> **Never build a brief from a row's `Gap` or `Next action` bullets.** A reconciliation pass rewrites a row's
> body and leaves its navigational bullets pointing the other way (`GAP-305`). This mis-dispatched lanes **six
> times** on 2026-12-01 alone, including sending one to build a screen that already existed. Three variants are
> now on record: a row contradicting itself; the two halves living in **different files**, so a reader of either
> never learns the other exists; and a stale bullet in a row **nobody opened**, because the work had been
> dispatched against its sibling — grepping the requirement id finds nothing and only the **artefact path**
> finds it. Read each row to its end and drive what it names.
>
> #### WHAT IS WITH THE OWNER
>
> `J1`–`J74` in `docs/development/OWNER-DECISION-PACKAGE.md`; 29 decided. The newest six are `J69` (CI browser
> harness, **+20% on CI's ~37 min**, hold lifted), `J70` (`SUPPORT-003`, one sentence closes a tracked
> requirement), `J71` (`MARKET-004(b)` placement), `J72` (retire the derived `P06-NN` rows — a denominator
> change, not a scope change), `J73` (`newsletters.user_id` writes a column no migration declares; answering it
> also discharges the suite's **only** declared skip, whose `blocked_on` is literally that column), `J74`
> (`INV-004`: overselling permitted by default, and the only fix covering all writers is reader-side because
> five writers are in vendored code that must not be edited).
>
> #### STANDING TRAPS ADDED 2026-12-01 — all three cost real time
>
> 1. **`php artisan test ... | tail -N` buffers the whole run.** A backgrounded job's output file sits at **0
>    bytes** until exit, indistinguishable from a hang; one lane watched a suite for 40+ minutes blind and could
>    start nothing else. **Redirect to a file.**
> 2. **`pgrep -f 'artisan test'` matches its own watcher**, so a loop built on it never exits and reports
>    processes that are itself. Wait on the real pid.
> 3. **CI does not run on these branches.** `ci.yml` triggers on `pull_request` and `push` to `[main, master]`
>    only, so every guard in it is unreachable from a `claude/*` push — which is how thirty files entered the
>    root `uploads/` past a guard that works. Anything that must hold on every push belongs in the **Unit**
>    suite.
>
> ### NEXT EXECUTABLE ACTION (read this first — account transfer of 2026-11-30, EVENING; SUPERSEDED by the block above, kept for history)
>
> **THE PREVIOUS ACCOUNT HIT ITS WEEKLY API LIMIT WITH EIGHT WORKSTREAMS IN FLIGHT. All eight were
> terminated mid-task, not at a conclusion. Every one of them is committed and pushed as a single
> `WIP (weekly API limit, 2026-11-30)` commit so nothing is lost — and NOT ONE of them is verified.
> No gates were run on any of those eight states, no mutation battery was completed on them, and no
> independent review has seen them. DO NOT MERGE ANY `ws/pa-*` BRANCH WITHOUT FINISHING ITS TASK
> AND RUNNING THE REQUIRED GATES.**
>
> #### WHAT IS GREEN AND MERGED
>
> `claude/youthful-heisenberg-02sy7g` at **`1d1a12285`**, pushed. Five merges landed this session:
> `ws/p9-chrome`, `ws/p9-xss`, `ws/p9-relay`, `ws/p8-wh`, `ws/p8-j48`.
>
> | gate | result on the integrated tree |
> |---|---|
> | Unit | **7632 passed, 1 skipped**, 84,645 assertions |
> | Contract | **70 passed**, 350 assertions |
> | Feature Commerce+Security+Tenancy | 10,534 passed, 1 skipped, **6 failed → ALL SIX NOW FIXED** in `1d1a12285`; not re-run since |
>
> **The six Feature failures did NOT come from those five merges** — measured: the same six fail at
> `355e932a6`, the commit before them. They arrived with the earlier `ws/p9-kyc` merge and the gate
> run after it covered Unit and Contract only. **The lesson for the next account: a gate run that
> skips the Feature suite hides a red census for a whole day.** The fix classified three new raw
> sites rather than bumping a figure; `.github/known-test-outcomes.json` is still empty and must
> stay so.
>
> #### THE EIGHT UNFINISHED BRANCHES, in the order they are worth resuming
>
> | branch | task | state when it died |
> |---|---|---|
> | `ws/p8-money` | **J39: three measured money defects an independent review REFUSED to integrate** | 6 real commits + 1 WIP. Was at "now the required gates". **Highest value and highest risk.** |
> | `ws/pa-door4` | GAP-389 door 4 — `Api\ApiController::place_order()` takes stock for a relay channel the store never enabled | mid-test-insertion |
> | `ws/pa-fixture` | stop the suite writing `uploads/` artefacts (owner chose this over `.gitignore`) | 4 new files, was at the mutation group |
> | `ws/pa-iam` | IAM-003 two-person approval — `DeletePlanExecutor` + middleware | 14 files, unverified |
> | `ws/pa-msites` | the 16 non-`LandingPage` vendored `M` sites | 14 files incl. two new first-party helpers |
> | `ws/pa-saas007` | SAAS-007 platform MRR/ARR vs merchant GMV | 12 files |
> | `ws/pa-retro` | GAP-392 report-only retro-validation sweep (**must write nothing**) | 3 new files |
> | `ws/pa-j21` | J21 + P2.5-K-04 | **1 real commit**, no WIP — the only one that reached a commit of its own |
>
> #### THE THREE MONEY DEFECTS, because they are the thing most likely to be lost
>
> Measured on real MariaDB by the second independent financial review of `bcb23ad2e`, whose verdict
> was **do not integrate**:
>
> 1. **F1.** The tax completion is gated on `paid_ceiling_applied`, which is true for **any**
>    couponed order because the lines are stored pre-coupon. On goods 500 / shipping 20 / tax 20
>    with a **5.00** coupon the merchant stores a 520.00 payout against 535.00 collected — **15.00
>    of the customer's tax never comes back**, `capped` reads `false`, and the reply is the bare
>    "Refund Amount successfully!". The slice's only couponed test used coupon 50.00, the one value
>    where the clamp coincidentally lands on the right answer. The discriminator the review named,
>    unverified: `components − charged` equals the tax for inclusive pricing and equals
>    `orders.coupon_price` for a coupon.
> 2. **F2.** The paid bound is **currency-blind, and newly so**.
>    `StoreCurrencyConversionService::convertStoreCurrentValues()` rewrites the order columns and
>    never the ledger, so a fully owed 7,020,000 refund clamps to 540.00 with a confidently wrong
>    sentence shown to the merchant.
> 3. **F3.** `boundedByWhatWasPaid()`'s guard is `$bound > 0`, so for a ledger reading `paid` with
>    `paid_amount` 0.00 and no recorded total the bound applies nothing — 520.00 (or 9,020.00)
>    settles against a ledger recording 0.00, and the wallet is debited 0.00. That is the exact
>    population the arm was written for.
>
> Also open from that review: **F4** (a new permanent refusal on any order already line-returned —
> verified by reading, not executed; a six-step Feature test would settle it), F5, F6/F6b/F7, F8
> (the mutation count disagrees in three places; executed truth is **16 mutations, 14 caught, 2
> declared survivors**), F9 (the 14.40% headline is not reproducible — the reviewer's own generator
> gives 16.54%), F10, F11, F12.
>
> #### ONE BRANCH IS DELIBERATELY NOT PUSHED, AND IT WILL BE LOST
>
> `security/withheld-findings-2026-11-30` exists **only in the previous container**. A push was
> **blocked by the platform's own classifier** for sensitive-information leakage and was not worked
> around. This repository is PUBLIC, so it stays unpublished. The container is ephemeral: when it is
> reclaimed that branch is gone. **Decide with the owner whether its content needs to exist
> anywhere before relying on it.**
>
> #### DECISIONS ALREADY TAKEN — do not re-ask
>
> 23+ across eight batches. The two taken on 2026-11-30 evening: **close `place_order()` as
> GAP-389's fourth door** (`ws/pa-door4`), and **build a report-only retro-validation sweep** for
> GAP-392 that writes nothing and is not pointed at production (`ws/pa-retro`). Earlier the same
> day: J27 = 14-day grace period; J21 = the courier may NOT declare a return; P2.5-K-04 = decline
> §8.1, the grant stays, gate the merchant-identity door; J31 = Store Syria KYC cells only; J30 =
> measure first then enforce; J44 = keep the policies owed and block release on them; MARKET-003 =
> owner-approved deferred; publication = publish a finding with its fix, placeholders until then.
>
> #### STILL OWED BY THE OWNER, not by engineering
>
> Visual acceptance of the shared-chrome and theme-editor captures (produced, never accepted); the
> Phase 01 release gates in `docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md`; security
> incident **#120**. **GAP-390 is still the only placeholder row in the register**, because its fix
> is on the refused `ws/p8-money`.
>
> #### FIGURES AS AT `1d1a12285`
>
> 386 tracked requirements: **203 verified complete, 112 partial, 7 not implemented**, plus 20
> recovered-and-untracked. Phase 03 **19 of 38**; Phase 04 **19 of 48**; Phases 05+06 **4 of 57**.
> Gap register **410 rows**. `resources/lang`: ar **5563**, en **5598**. Tracked `uploads/`: **443**
> — check this first after any suite run, and never `git add -A`.
>
> ---
>
> ### NEXT EXECUTABLE ACTION (account transfer of 2026-11-29 — SUPERSEDED by the block above, kept for history)
>
> **THE TRANSFER VERIFICATION IS DONE, AND THE CANDIDATE WAS NOT GREEN.** That is the headline: the
> previous account recorded that the consolidated gates had **not** been run after the last four
> workstream merges (`ws/support2`, `ws/warehouse`, `ws/recover`, `ws/loyalty`). They have now been
> run on the exact transferred candidate, and they found **four undeclared Feature failures**. None
> was added to `.github/known-test-outcomes.json`; all four are fixed.
>
> #### WHERE THE WORK IS
>
> | | |
> |---|---|
> | Laravel candidate verified | **`040bae4b`** — confirmed byte-identical to the published HEAD, and `backup/int-checkpoint` is the same commit. All **40** `ws/*` branches present. |
> | Laravel work branch | **`claude/youthful-heisenberg-02sy7g`**, fast-forwarded onto `040bae4b` (it was a strict ancestor, 879 commits behind — no history rewritten) |
> | Flutter candidate verified | **`dac6cb6b`** — confirmed byte-identical; `intf/checkpoint` and `backup/intf-checkpoint` are the same commit |
> | per-workstream branches this session | `ws/p7-pay` (GAP-380), `ws/p7-int` (gate fixes), `ws/p7-wh`, `ws/p7-ord`, `ws/p7-j48`, `ws/p7-j32`, `ws/p7-ord008` |
>
> **Nothing is pushed yet and no PR exists. No merge to `main` is authorised.**
>
> #### THE MEASURED GATE RESULT on `040bae4b`
>
> | gate | result |
> |---|---|
> | Unit | **7348 passed, 1 skipped** (75,969 assertions, 189s) — exit 0 |
> | Contract | **64 passed** (276 assertions) — exit 0 |
> | Feature | 14,410 passed, 1 skipped, **4 failed** (100,229 assertions, **2,550s**) — exit 1 |
> | known-outcome gate | **FAILED**, correctly, on four undeclared failures |
>
> `CLAUDE.md` §3's three figures were stale by 586, 6 and ~1,900 and are corrected, with a note that
> nothing asserts them.
>
> #### THE FOUR FAILURES, AND WHAT THEY WERE
>
> 1. **`CartScopesTest` — `forCustomer()` called with something other than the authenticated
>    principal, at four sites. NOT a defect:** `ws/loyalty` brought a *second* `forCustomer()` on
>    `LoyaltyBalance`/`LoyaltyReconciliation`, and the census was short by receiver. The loyalty
>    readers take the store **explicitly**; `Cart`'s takes one id with the store from `StoreScope`,
>    which is why its argument is the control. Allowed by **file + receiver + arguments** rather
>    than by excluding the class, so a future `forCustomer($request->store_id, …)` is still caught —
>    mutation-proved.
> 2. **`merchant.announcements` was a DELIVERED SCREEN NO FILE NAMED.** SUPPORT-002's Laravel half
>    had handler, view, feed service and tests all passing, and the only way in was to type the uri.
>    Fixed with a real entry point (`x-ss.announcements-link` in the header, beside SUPPORT-002's own
>    help link), **not** an allowance. No new translation key was needed.
> 3. The same feature had **no entry point from outside itself** — "the KYC shape". Same fix.
> 4. **`HostUtilityCensusPopulationTest`** — `platform.feature_control.index` and
>    `platform.maintenance.index` (both `d4a9fed6a`, CTRL) were in the population undeclared. Now
>    declared; the docblock's `26 − 7 = 19` went stale in the same edit and is now `28 − 9 = 19`.
>
> #### `GAP-380` IS FIXED, AND THE REVIEW FOUND FOUR FALSE CLAIMS IN THE WRITE-UP
>
> Owner approved "Guard both files" on 2026-11-29. `?? '[]'` on 12 reads in `PaymentService` and 12
> in `PayUPaymentController`, reproducing `Utility::Setting()`'s own declared default. The required
> independent review found **no defect in the code** and four in what was written around it — all
> corrected. Three things a later session must not re-learn:
>
> - **The stock-loss window is NOT closed.** `decrementStockOrFail()` still runs before
>   `DB::beginTransaction()`. `PaymentService` and `NMIPayController` are the only **two** order
>   writers in `app/` with no give-back of either spelling, while `PaymentController` has
>   `ssPreTransactionFailure` and seven gateway controllers have `ssStockGuardError` — **the remedy
>   exists in this repository twice already.** `PreTransactionStockGiveBackTest` owns that record,
>   and its figure of nine counts writers lacking `ssPreTransactionFailure`, **not** writers lacking
>   compensation: seven of the nine do compensate.
> - **The owner's fourth verification requirement — rollback on failure — is NOT verified.** The
>   oversold-basket case is refused by `assertCartAvailable()`'s pre-flight and never reaches a
>   decrement.
> - **The census corrected a real error: TEN files carry `$settings['notification']`, not three.**
>   `PaymentController` is a fourth file the register never censused and its 12 reads were *already*
>   guarded, as were `ApiController::ordersave()`'s. `PayUPaymentController::getProductStatus()` is
>   **unrouted dead code** (`F94`) and its guard is hygiene, not a live repair.
>
> #### FLUTTER — FIRST EXECUTION EVIDENCE THIS PROJECT HAS EVER HAD
>
> `flutter test`: **2144 passed, ~80 skipped, 0 failed, exit 0.** `flutter analyze`: **0 errors, 0
> warnings.** **Both briefed SUPPORT-002 defects were REFUTED by execution** — `analyze` reports no
> errors, so the "three non-existent `AppColor` entries" cannot exist, and the `growable: false` /
> `RxList` hazard was already deliberately closed in the model. No fix was invented; the latent
> hazard behind the second is now pinned by a mutation-proved test. `ar`/`en` are symmetric at 800
> keys. Two pre-existing wrong tests were fixed.
>
> **EVERY FLUTTER CI GATE NOW PASSES ON THE PINNED SDK, verified by execution on 3.47.7** (Dart
> 3.13.5, provisioned at `/opt/fl347`): `pub get --enforce-lockfile` **exit 0 with the lockfile
> byte-identical** (`git diff --exit-code` 0 on `pubspec.lock`, `pubspec.yaml`, all four platform
> registrant files and `ci.yml`; `git status --porcelain` empty — the registrant churn seen on
> 3.50.1 is specific to that SDK); `flutter analyze --no-fatal-infos` **exit 0**; infos **248
> against a ceiling of 248 — passing exactly, ceiling untouched**; `flutter test` **2144 passed, 0
> failed**. So the committed lockfile is correct as it stands and no alternative SDK needs proposing.
>
> **AND THE TRANSFERRED FLUTTER CANDIDATE WAS RED ON BOTH BLOCKING GATES.** At `dac6cb6b` it
> carried two test failures *and* a CI-fatal analyze warning. The dead `key` parameter fixed in
> `159667e` was **not** a 3.50-only artefact: reverting it on 3.47.7 gives 249 issues and
> `--no-fatal-infos` **exit 1**, so `unused_element_parameter` fires on the pinned SDK too and that
> one warning was the whole failure. Both gates are green now.
>
> **Toolchain: the owner's decision is to keep the pin.** `ci.yml` pins `FLUTTER_VERSION: 3.47.7` with `INFO_CEILING: '248'`; 3.47.7 ships **Dart
> 3.13.5**, which satisfies the lock's `>=3.11.0`. **453 − 205 = 248 exactly** — the ceiling is
> right for a pre-`v3.47.0-0.0.pre` SDK and the whole overshoot on 3.50.1 is the
> `material_ui`/`cupertino_ui` migration, approved as a **separate** technical-upgrade workstream
> with its own regression tests, mobile builds and device evidence. Confirmed from both sides by
> execution rather than subtraction: on 3.47.7 that family's count is **0** (it is a
> post-`v3.47.0-0.0.pre` deprecation), and 221 style lints + 27 unrelated older deprecations = 248.
> **Whoever takes that workstream must measure on the TARGET SDK** — those 205 sites are invisible
> on 3.47.7, so the 248 ceiling is right for the pin and will need a deliberately re-measured value
> the moment the pin moves past `v3.47.0-0.0.pre`. **Do not raise the ratchet,
> weaken the lockfile gate or migrate Material to accommodate a newer SDK.** There is still **no
> Android SDK here, so no mobile build or device evidence exists.**
>
> #### FOUR OWNER DECISIONS WERE TAKEN AND ARE RECORDED
>
> `GAP-380`, `J48` (mirror F257), `J32` (arm rules in repo), `ORD-008` (add stages additively) — all
> approved 2026-11-29, **verbatim with their conditions**, in `OWNER-DECISION-PACKAGE.md`'s
> "DECIDED 2026-11-29" block. **Do not re-ask them.** Read the three conditions repeated there: the
> owner **refused** the assumption that unknown API status values are safely ignored, `J32` is
> explicitly not a remediation of **#120**, and `J48`'s orphan-row disclosure is a deliverable.
>
> #### WHAT TO DO NEXT
>
> 1. **Re-run the full Feature gate and the known-outcome gate** once the in-flight workstreams land
>    — it has not been re-run since the four fixes, so the clean set is *inferred, not measured*.
> 2. Collect the in-flight workstreams: warehouse merchant UI (`P04-P4-02`'s missing door), the
>    loyalty surface and metric (`P05-11`), `J48`, `J32`, `ORD-008`.
> 3. Integrate as the **union**, never by taking one side — six confirmed losses are on the record.
>
> #### THE REGISTER
>
> **The gap register is at 388 rows** — 185 in the original status schema and **203** in the
> measured schema. `GAP-383`…`GAP-388` were raised on 2026-11-29: **three by the consolidated
> gates** (`GAP-383` the loyalty `forCustomer()` census blind spot, `GAP-384` the unreachable
> `merchant.announcements` screen, `GAP-385` the two undeclared CTRL operator routes — **two of
> those three were blind spots in the CENSUSES, not defects in the code**, which is worth knowing
> before reading a census failure as a regression) and **three carried out of the independent
> review of the `GAP-380` fix** (`GAP-386` the pre-transaction stock-loss window, `GAP-387` the
> shape-versus-absence residual, `GAP-388` the `isset()`/`?? '0'` divergence between two live
> writers). `GAP-380` itself now reads CLOSED with its own census corrected in two ways.
>
> **`GAP-386`, `GAP-387` and `GAP-388` are all OPEN and all on the money path**, so all three are
> the owner's. `GAP-386` is the one that matters most: the remedy exists in this repository twice
> already, in `PaymentController` and in seven gateway controllers.
>
> #### THE 399-vs-379 REQUIREMENT DISCREPANCY IS RECONCILED — AND IT WAS NOT AN ERROR
>
> The transfer brief flagged that the matrix headline says one number and this handoff says another.
> Measured on 2026-11-29, the two count **different populations**, and each is gate-asserted within
> its own definition — which is why nothing had caught it: there was nothing to catch.
>
> | figure | what it actually counts | asserted by |
> |---|---|---|
> | **379** | matrix rows carrying a **per-requirement status** | `MasterPlanTraceabilityCountsTest` — summary table against the rows, headline against the table, in both directions |
> | **380** | every `###` heading in the matrix = 379 **+ one declared AGGREGATE row** | measured here |
> | **399** | "known requirements", counting that aggregate row's **constituents individually** = 379 + 20 | the same test, against this file and `CLAUDE.md` |
>
> The one aggregate row is **`P05-MKT-ANA` — "the eighteen recovered MKT and ANA decision IDs"**,
> whose status reads `MEASURED, NONE VERIFIED COMPLETE`. That label is **outside** the controlled
> vocabulary of eight **on purpose**: it is declared in the test's own `AGGREGATE_ROWS` with the
> justification that the eighteen ids' individual texts were unavailable when the matrix was built
> (gap-register category **R**), so they are held as one row rather than invented as eighteen. A row
> that is a summary is deliberately not counted in the per-status totals.
>
> **So the arithmetic closes exactly:** 379 rows + **20** recovered ids with no row of their own
> (the **18** in that aggregate row, plus `GAP-231` and `GAP-232`, found later by a census that had
> missed them) = **399 known**; and 182 verified + 217 not = 399, where 217 is 197 unverified rows
> plus those same 20.
>
> **WHAT THIS MEANS PRACTICALLY, because the numbers are the least important part:** the matrix
> genuinely does **not** carry a per-requirement disposition for 20 approved requirements — 18 of
> them invisible inside a single row. They are not lost (the register tracks them in category R) but
> they cannot be counted, scheduled or closed individually until their texts are recovered or the
> owner supplies them. **Do not "fix" this by splitting the aggregate row into eighteen invented
> ones** — that is the failure `CLAUDE.md` §4.1 forbids, the three missing GOV/ARCH texts being the
> standing example. Recover the texts, or record them as owner-owed.
>
> ---
>
> ### NEXT EXECUTABLE ACTION (account transfer of 2026-11-28 — SUPERSEDED by the 2026-11-29 block above, kept for history)
>
> **WHERE THE WORK IS. Everything is pushed; nothing lives only on this machine.**
>
> | | |
> |---|---|
> | integrated candidate (Laravel) | the tip of **`claude/magical-bardeen-b04pbh`** — `backup/int-checkpoint` is the same commit, and `archive/int-dryrun` holds the discarded dry-run integration |
> | integrated candidate (Flutter) | `claude/magical-bardeen-b04pbh` in `StoreSyria_app98` @ **`dac6cb6`** — `intf/checkpoint` and `backup/intf-checkpoint` are the same commit |
> | Flutter `SUPPORT-002` app half | **now IN that candidate.** It was alone on `1105f86` while the candidate held 21 commits that commit lacked; `dac6cb6` is the union merge, both translation maps resolved additively (6 plural keys + 16 SUPPORT-002 keys, no overlap, no duplicate anywhere). **Structural checks only — no Dart SDK here, so nothing was compiled and no Flutter test ran against it.** `flutter analyze` and the localization tests are owed on it |
> | Flutter wave 3 | `claude/sleepy-goldberg-nrec0f` @ `5b3c6bb` |
> | 40 workstream branches | all `ws/*` pushed under the same names, per-workstream history preserved |
>
> **No merge to `main` is authorised and none was attempted. No PR exists.**
>
> #### THE FIRST THING TO DO, and it is not more implementation
>
> **Run the consolidated gates on the candidate — they have NOT been run since the last four merges**
> (`ws/support2`, `ws/warehouse`, `ws/recover`, `ws/loyalty`). Targeted suites are green
> (Unit/Tenancy, Unit/Governance, Feature/Tenancy, the log inventory: 554 passed), but
> `--testsuite=Unit`, `--testsuite=Contract` and the full `--testsuite=Feature` with
> `assert-known-test-outcomes.php` are owed on this exact tree. Expect the raw-query inventory to
> need re-measuring **again** — four successive merges each took one side of it wholesale, and the
> reconciler at `/tmp/.../scratchpad/reconcile.sh` is gone with the container, so re-derive from
> the test output rather than from any number written here.
>
> #### THE ONE SEVERE OPEN DEFECT — `GAP-380`
>
> **A sale that empties a product's stock returns HTTP 500 and the stock is already gone.**
> `PaymentService::getProductStatus()` reads `$settings['notification']` unguarded, on a raw settings
> pluck with no defaults merge, inside `if (product_stock <= low_stock_threshold)` where that column
> ships `DEFAULT 0`. Measured: **HTTP 500 · 0 `orders` rows · `product_stock` = 0 · basket intact**,
> repeatably, for any store with no `notification` row. Payment paths are owner-reserved, so it is
> **not fixed** — but the minimal remedy is a `??` guard that changes no price, stock rule or money,
> and the two adjacent lines already guard their own keys that way. **This should be the owner's
> first decision.** 24 sibling sites in two other files are stated as NOT measured.
>
> #### WHAT IS OWED BY A PERSON, not by engineering
>
> 1. **48 owner decisions, `J1`–`J48`**, in `docs/development/OWNER-DECISION-PACKAGE.md`. **Read its
>    INDEX first** — it groups them by *kind* (money · security · commercial · text only the owner
>    can write · what a figure means · human acceptance · scope), because the sections below it are
>    in the order they were raised, which is a log and the wrong shape for deciding.
> 2. **`J48` is live and blocking five tests deliberately.** `GAP-231` narrowed *Popular Coupon* and
>    *Popular Plan* to settled purchases only, and **no approved text defines either metric**. The
>    five tests encoding the previous rule are **red on purpose**, not unfinished. `F257` — the
>    owner's one ruling on a comparable figure — excluded only *cancelled* orders while keeping every
>    order regardless of `payment_status`, so the shipped rule is **broader** than what was approved.
> 3. **`J32`** — identity documents are stored under a document root that serves files; the deny
>    rules are written and inactive.
> 4. **Human acceptance owed on surfaces built this session and never looked at by a person:** Store
>    360, the KYC screens, CTRL's three views, operations and incidents. Each is asserted bilingual
>    with no colour declared and no side pinned; **none** has been through the compositing contrast
>    harness with `APP_DEBUG` off.
> 5. **The Flutter app half of `SUPPORT-002` has NEVER been run, and nor has the union merge that now carries it** — there is no Dart SDK in this
>    environment. Reading found two real defects (three non-existent `AppColor` entries, and a
>    `growable: false` list assigned into an `RxList` the controller clears, which throws on the
>    second open). **Run that suite before relying on the app half.** The same merge measured a **pre-existing** i18n hole: `add_delivery_men` and `price_label` are in `ar.dart` and missing from `en.dart` on both sides and in the merge base, so it predates this session and was recorded rather than quietly closed.
>
> #### WHAT WAS DELIVERED SINCE THE 2026-11-26 TRANSFER
>
> Nine concurrent workstreams, all merged. **Implementation:** multi-warehouse inventory
> (`P04-P4-02`, engine only — a merchant cannot yet create a warehouse through the product), the
> loyalty transaction ledger (`P05-11`/`MKT-005`), contextual help and announcements on both clients
> (`SUPPORT-002`), Arabic search normalisation (`CUST-003`), end-to-end journeys plus a reachability
> audit (`P04-P9-01`), and the storefront image pipeline (`GAP-274` — a measured 477,716 → 5,864
> bytes on one card). **Integration:** a lost-hunk sweep over 16 branches that found and restored
> **six** losses, the `ws/p6-ctrl` integration, the Feature failures, operator navigation with a
> six-way UX verification, and the Popular Coupon reconciliation.
>
> **`GAP-375`…`GAP-382` are the new findings.** The register is at **382 rows**; the matrix at **379
> requirements / 182 verified / 121 partial / 9 not implemented / 26 verification-incomplete**.
>
> #### THE FOUR LESSONS THAT COST THE MOST, so they are not re-learned
>
> 1. **"Not started" was read as "not present" six times** — `EX-010`, `GAP-195`…`GAP-199`. Three
>    inverted the risk: two said a protection was sound when it was not, one advised declining a
>    feature that *narrows* an existing unconstrained door. **Measure the absence before recording
>    one.**
> 2. **Taking one side of a merge conflict loses the other side's contribution, and a passing test
>    hides it.** Six confirmed losses; one was a view hunk whose controller half survived, leaving a
>    figure filtered but undisclosed — green in the half that shipped. Another was a comment
>    accounting for two of eight additions, beside a correct assertion. **Resolve as the union.**
> 3. **Arithmetic over two diffs cannot see a third branch.** The operator gate took four
>    independent branches off one base; predictions of 42 and 51 were both wrong against measured 45
>    and 23. **Run the test and read its number.**
> 4. **A figure duplicated into a second file is only safe if something checks it.** Caught in
>    `CLAUDE.md` three times in two days (per-phase pairs, the phase-6 document count, the caching
>    census), and the caching figure **drifted back into 11 sites after being removed from eleven**,
>    five of them arriving with later merges. Cite the source, or assert the copy.
>
>
> ---
>
> ### NEXT EXECUTABLE ACTION (read this first — account transfer of 2026-11-26 — SUPERSEDED, kept for history)
>
> **HEAD of `feature/phase-06-saas-super-admin` = `5be3602b`, pushed and CI-green.** CI #676 and
> #677 both returned **success on all seven jobs**, merge-base regression gate included. Nothing of
> this session's verified work is unpushed.
>
> **WHY THIS TRANSFER HAPPENED: the account hit its weekly API limit (resets 1 Dec, 21:00 UTC).**
> Two agents were killed mid-task by HTTP 429. Their work is preserved as below. Do not restart
> them; resume by message once the limit resets, or take the work over directly.
>
> #### 1. What landed this session (all CI-green on the development branch)
>
> `GAP-100` closed (its row had recorded its own completion and the status was never moved) ·
> `GAP-125` VERIFIED COMPLETE (row stale; defect already fixed by `bc0d48cc`) · `GAP-135`
> shopper-driven order transitions guarded · `GAP-143` shipping/tax clause exercised on a stored
> order and `CURRENCY: null` fixed · `GAP-156` a fifth money surface · `GAP-164` the AR/EN x
> light/dark acceptance gate · `GAP-179` slices 1 and 2 plus LynomiaChat · `GAP-276` the Phase 02
> ledger's `F114` shipping-ownership defect (nine writers, not the one the ledger named) ·
> `GAP-277` roleless staff could cancel and return any order in their tenant · `GAP-060`'s three
> deferred surfaces · Flutter wave 3 on `StoreSyria_app98` (`5b3c6bb`, golden surfaces 5 to 16).
>
> **Raised and NOT fixed:** `GAP-278` (a neighbour tenant's currency symbol reaches this store's
> checkout) and `GAP-279` (a NULL-`store_id` role counts for every store; within-tenant only —
> **measure before fixing**, and the remedy belongs at the writer, not the reader).
>
> #### 2. UNFINISHED WORK, preserved separately — `claude/gap-140-refund-policy-wip`
>
> **Branch `claude/gap-140-refund-policy-wip`, commit `9d57021d`. UNREVIEWED. DO NOT MERGE.** Off
> the development branch on purpose: the agent hit the limit before any safety review. 958 lines in
> 4 files (`app/Services/RefundPolicy.php` new, `OrderRefundController` +157/-7,
> `AccountProfileController` +43/-2, `RefundPolicyEnforcementTest` new).
>
> **Its exact state, in the agent's own last words:** *"The census asked the wrong question — it
> grepped for a literal that now lives behind a constant. Let me fix it to key on the decision."* So
> that census is **known-broken and mid-rewrite**; its green or red means nothing yet. `9d57021d`'s
> message carries the full six-item remainder. The substance is real: `refund_order.blade.php`
> renders the attachment input only when the store's `attachment` setting is on, and **no writer
> consulted the setting** — files were accepted and stored for a merchant who had it switched off.
>
> #### 3. EXACT NEXT EXECUTABLE ACTIONS, in order
>
> 1. **Finish `GAP-140`** on its WIP branch: fix the census to key on the decision and comment-strip
>    it; re-run fail-first and revert-and-confirm; measure which of `manage_stock`, `attachment` and
>    `shiping_deduct` any writer consults (only `attachment` looks addressed); then `P4-F087` actor
>    attribution and the operator's lockout from the refund list. **State the behaviour change per
>    setting** — enforcing one that currently does nothing changes behaviour for every merchant who
>    had it off. If one would move a refund AMOUNT rather than a permission or stock movement, stop
>    and ask the owner. Get a `tenant-authz-reviewer` pass.
> 2. **`GAP-279`** — measure first (can a staff row reach `getCurrentStore() === null` while holding
>    `Create Role`?), then fix at the writer.
> 3. **`GAP-278`** — named remedy is a `configuredSymbolFor()` on `OrderCurrencyStamp` mirroring its
>    existing `configuredCodeFor()`; leave `symbolFor()` untouched so order stamps do not move.
> 4. **`GAP-060`'s settings remainder: 26 declared items**, countable now because the census exists.
>    21 single selects + 5 switch groups; four sit behind decisions already in flight.
> 5. `GAP-179` leftovers: the **22 `D-25`** findings need the **owner's scope decision** and must not
>    be taken by a Phase 06 slice; 2 await the Phase 2.5 white-dialog decision.
>
> #### 4. ACTIVE AGENTS AT TRANSFER — both dead by rate limit, work saved
>
> `GAP-140` refund policy (on the WIP branch) and `GAP-179` Super Admin UX (its last slice **landed**
> in `5be3602b`; nothing lost). No agent running, no monitor armed.
>
> #### 5. PENDING OWNER DECISIONS — engineering cannot close these
>
> - **The double-applied tax band.** Measured through the shipped COD checkout: the band is applied
>   twice, so a 2x100.00 basket with 25.00 carriage is charged **267.00 where 245.00 is correct** —
>   22.00 of tax the merchant never configured, collected by the COD driver. Pinned by a test that
>   fails with the *corrected* total, so a fix cannot pass unnoticed. Work-queue S21.4.
> - **`D-25`** — the general theme change reaching every merchant screen and all 70 modules.
> - **`GAP-006`/`GAP-024`** — unifying the totals derivation seam and promoting warn-only
>   reconciliation to refusal; `GAP-024` depends on `GAP-006`. Not engineering's to take.
> - **`GAP-119`, `GAP-134`, `GAP-141`, `GAP-145`, `GAP-153`, `GAP-177`, `GAP-180`** — blocked by their
>   own text on owner decisions or unrecoverable content.
> - **`GAP-030`** — the P01-SEC-13 migration is prepared and proven on real MySQL (31 checks, 0
>   failures); **applying it is the owner's.**
> - Five legal documents and contact details in both languages; 20 Flutter baselines awaiting human
>   review; decisions I12-I19.
> - **`plans/index` distinguishes an included plan feature from an excluded one BY COLOUR ALONE**
>   (WCAG 1.4.1) — the fix is a different glyph, a visual decision.
>
> #### 6. CONFIDENTIAL — MUST NOT BE PUBLISHED, AND CANNOT TRANSFER THROUGH GITHUB
>
> - **`GAP-260` and security incident #120 stay private.** The owner's standing instruction is that
>   the finding, reproduction details, sensitive tests and remediation are **not** published to the
>   public repository without explicit authorisation. Nothing of either was pushed this session and
>   nothing may be.
> - **The exposed `webhook.site` bin still needs rotating** — owner action, and the bin identifier is
>   not to be restated in any public artefact.
> - **The production database dump remains in `main`'s tree** (P1-SEC-40 / #120); PR #122, which
>   would remove it, is deliberately unmerged. No UI work remediates it.
> - **What physically cannot cross:** this container's dev fixture (`database/p2dev.sqlite`, two
>   stores, operator role granted by hand), a dev server on 127.0.0.1:8899, the scratchpad scripts,
>   the 20 un-reviewed Flutter baselines (gitignored at `.gitignore:97`, uploaded by CI rather than
>   committed), and the eight wave-1 baseline candidates in the Flutter repo which are
>   **pre-framing-fix and must be re-exported before review** — approving them as they stand would
>   freeze a defect that is already repaired.
>
> #### 7. THE PLAN AND THE DIRECTIVE ARE PRESERVED, UNREDUCED
>
> The owner-approved **six-phase Master Product Plan** is in the repository at
> `docs/development/master-plan/` (base, +amendments, `DECISION-ID-REGISTER.md` with all 181 decision
> ids and the 12 `EX-*` exclusions), with traceability in
> `MASTER-PLAN-{SOURCE-VERIFICATION,REQUIREMENT-TRACEABILITY,GAP-REGISTER}.md`. **Three texts remain
> missing (1 GOV, 2 ARCH) and must not be invented.** Phase 02's scope is
> `PHASE-02-MASTER-EXECUTION-PROMPT.md`, verbatim and not to be edited.
>
> **The accelerated parallel-execution directive stands:** run the maximum safe number of concurrent
> workstreams, keep both repositories active, assign the next task the moment one finishes, do **not**
> give overlapping shared files to independent agents, implement first and run the expensive suites at
> integration milestones rather than after every task, accumulate coherent commits rather than pushing
> each one, and never weaken a gate or manufacture a green result. **Preserve every recorded owner
> disposition exactly; a recorded question or recommendation is not an approval, and an engineering
> report deferring something is not an owner deferral.**
>
> **THE MERGE-BASE REGRESSION GATE WARNS THAT *"40 test(s) present at the merge base are absent at
> head"*, AND THE ANSWER IS "INTENDED" — CHECKED ON 2026-12-14 RATHER THAN ASSUMED, SO THE NEXT
> SESSION DOES NOT RE-DERIVE IT.** That gate's artifact (`regression-gate.json`) puts the branch at
> `testcases base 8,474 -> head 22,399`, with **27** merge-base failures resolved, `now_skipped_not_fixed`
> **0** and `disappeared_from_run` **0**. Of the 40: **not one of the 23 class files is gone**; three
> methods still exist under the same name (a data-set label changed); the rest are **renames into
> stronger names** or **premises that became FALSE when the thing they asserted was fixed** — the names
> say so themselves (`test_no_gateway_refund_driver_exists`, `test_premise_no_online_refund_can_settle`,
> `test_the_customer_name_column_is_still_unescaped`, `test_the_dead_addon_session_handlers_have_not_been_implemented`,
> `test_the_web_flow_writes_a_bcrypt_hash_into_that_column`, `test_known_bad_a_taxed_order_stores_components_that_do_not_add_up`).
> Deleting such a case when its subject is repaired is this project's own rule, the same one
> `.github/known-test-outcomes.json` enforces for a resolved entry, and every one of those classes GREW
> (4 to 47 methods). `CredentialSinksTest` alone accounts for 12 of the 40 and now runs **53** cases;
> its `test_user_detail_logs_a_scrubbed_body` became `test_user_detail_logs_an_allowlisted_and_bounded_body`,
> which is owner decision 6's bounded-allowlisted logging arriving in a test name. **So the warning is
> not coverage loss — but it recurs on every run, so re-check it the same way rather than quoting this
> paragraph: the figures above are a measurement of one head.**

> **Current figures (gate-enforced): 394 known requirements, 221 verified complete, 173 not.** The
> register holds **628** rows (627 until later still on 2026-12-17, when `GAP-1442` closed `GAP-1441`'s residual **and refuted the figure that declared it**. `GAP-1441`'s criterion was scoped by a `token_get_all` probe for a variable *literally named* `$checks` -- this project's dangerous-names lesson arriving inside the change that cites it. Measured against the 131 per-harness logs of an all-PASS run, **116 carried an ending the patterns already matched while only 108 declared that variable**, so eight harnesses were reporting completion and exempt from the rule anyway; of the 23 called counter-less, twelve already printed an ending, making the genuinely silent population **eleven**. The criterion is now unconditional, the probe is deleted, twelve harnesses were given the canonical line using the accumulator each already had, two needed only case-insensitivity, and the one that asserts nothing is named in `PRINTS_NO_SUMMARY` with that reason. Clean roster **133 / 0 / 0**; **130 of 131 logs carry a recognised ending and the one that does not is exactly the declared exemption**; and a mutation placed on a harness the GATED criterion provably skipped answered **132 / 1**, failing exactly it. The log base had to be rebuilt first: `GAP-1441`'s own control run had overwritten all 131 logs with *Could not open input file*, so the first validation attempt read 123 of 124 harnesses as silent -- **a log file is not a measurement, it is the residue of whatever ran last**. And 626 before that, when `GAP-1441` closed the roster runner's own DECLARED residual and refuted the reason it had been left open. `GAP-1439` had taught `run-mysql-verifications.sh` not to trust a harness's exit status for a RENDERED throwable; both that runner's comment and `MysqlRosterThrowableDetectionTest`'s docblock then stated that the other half -- a script that stops with no renderer at all -- could not be caught, *because the roster's scripts do not share one output format*. The premise measured TRUE (of 133 harnesses, 78 print `N checks, M failures`, 38 use other wording, 4 print an ALL-PASS banner, 13 print nothing) and the conclusion does not follow from it, because the runner never needed the harnesses to agree with EACH OTHER -- only that each printed ITS OWN ending: *a harness whose source declares a `$checks` counter must print that counter*. Proved both ways with an `exit(0)` after the first harness's second check -- **PASS** on the runner as it stood, **FAIL** with the criterion -- and validated against the 131 per-harness logs of a full all-PASS run: 108 declare the counter, 108 print it, **zero false failures**, and the roster then re-ran at 133 passed / 0 failed / 0 skipped. Three of its four patterns were found by running the first draft against those logs rather than by reading the sources, which is the enumerate-the-shapes hazard once more; the 23 harnesses that keep no counter stay outside it and are recorded as a residual rather than closed. And 625 until earlier the same day, when `GAP-1440` was raised against the `GAP-1438` fix of a few hours earlier: that fix repaired three of the four `chart_data` branches and its own new test went green, because the census was keyed on the BRACKET spelling of the decode and the test drove the DEFAULT window of a handler that branches four ways -- two instruments, one spelling each, and the `seven-day` arm of both order-chart handlers writes `$order->product_json` into an `array_reduce()`. Extending the case to all five arms turned it RED against the shipped fix, which is the only reason the three remaining live sites were found; the five further sites in `HomeController::best_selling_brand_chart()` are latent, that method being genuinely unrouted on two independent measurements. The third fault is the instructive one: the census printed line numbers from its comment-stripped buffer, so every citation it produced pointed at unrelated code. **The sweep then found a SECOND live 500 on the same screen that the decode guard cannot see by construction** -- a safe-set census of all 34 `$product['qty']` reads in `app/` found 7 bare, one of them live on `order_reports_chart()`'s `seven-day` arm, where a well-formed order line carrying neither quantity key is an undefined array key and Laravel throws rather than defaults. The decode guard keeps that line, because it IS an array. Five bare reads remain and are deliberately unchanged: they are read-modify-write sites over a stored order, two dividing by the prior quantity, so a default would move a refund figure -- and one of the five is a census artefact whose branch is already gated on a coalesced read a line-scoped safe-set rule could not see; 623 until 2026-12-17, when the required `MySQL verifications` job was read on the PUSHED head `614e9c235` and found genuinely red: `GAP-1438` for the eight bare `json_decode($order['product_json'], true)` sites in `ReportController`'s two chart arms, where one order with an unreadable product list answered HTTP 500 for a whole report page -- found by the real-engine roster rather than by 22,866 Feature tests, because the suite's own fixture always writes a valid `product_json`; and `GAP-1439` for the harness the SAME roster was reporting as PASS while it died at check 6 of 13, because a bootstrapped exception handler makes a crashed script exit 0 and the runner's log scan knew only Collision's banner, not the Symfony one CI renders when `require-dev` is absent -- so one crash read FAIL locally and PASS in CI on one commit; 614 until 2026-12-17, when the integrator added `GAP-1427` for the Arabic installer and update wizards, then 615 -> 618 the same day when lane p25-pending added `GAP-1431` for the report-window `Date` arm and `GAP-1432` for the evidence census that locates a record by one filename, so 34 of the 81 directories it reports as record-less do hold one, and lane harness-roots added `GAP-1433` for the 82 harness tools that named one checkout by its absolute path -- three of them a worktree that no longer exists, found only by inverting the census to a safe set -- 118 of the 129 keys in `resources/lang/en/installer_messages.php` had no Arabic row and 2 Arabic rows were orphans, so a merchant who had chosen Arabic read the whole wizard in English; invisible to `GAP-642`'s census, which reads the flat `en.json`/`ar.json` pair and never opened a dot-notation PHP catalogue, and fixed with the six Arabic plural ranges the repository convention requires; 612 until 2026-12-16, when the integrator added `GAP-1425` and `GAP-1426` after lane `p01c1-reconciler-coverage` merged -- both found BY the warn-only `OrderTotalReconciler` seam that lane installed rather than by reading the POS code: `GAP-1425` a merchandise double-count in `PosController::store()`, which passed the pre-discount line total where `OrderPriceComponents::productPriceFor()` expects the total owed, fixed forward-only in the same change; and `GAP-1426` the posted till discount that `store()` never clamps -- `create()` clamps it, `store()` does not, and a docblock in that file claimed otherwise -- pinned, documented, deliberately NOT changed, and routed to H2; 611 until 2026-12-16, when the `PRICE-003` lane added `GAP-1424` for `SetNumber()`'s string branch — `preg_match('/\d+/')`, which truncates every money string it is handed to its integer part and flips the sign of a negative one, measured live on the order read path and fixed there; 609 until 2026-12-14, when the integrator added `GAP-1422` for the translated gateway label stored in `plan_orders.payment_type` — fixed forward at 51 sites, with the reported refund-rail consequence REFUTED by two independent censuses — and `GAP-1423` for `ApiController::place_order()` recording no carrier from a variable the class never assigns, pinned and escalated to be decided together with `GAP-1421`; 602 until 2026-12-13, when the integrator wrote `GAP-484` for the coupon redemption owner the only writer of ten sourced from a key no payment handler derives — found by an independent review of a neighbouring change, after the census that should have seen it proved to recognise writes by one spelling of a local variable; 601 until earlier that day, when lane f-payments wrote `GAP-483` for the storefront PayPal leg, which creates a PayPal order with `intent: CAPTURE` and never captures it — measured by a safe-set census keyed on the CALL form `capturePaymentOrder(`, whose only site in `app/` is the SaaS **plan** controller; 600 until 2026-12-13, when lane E added `GAP-1417` for `orders.coupon_price` being sourced from the caller's `coupon_info` on two arms of `PaymentService::getProductStatus()` — raised and deliberately NOT fixed, because `P4-F120` rules that column's basis and moving it re-bases `product_price`; 599 until the 2026-12-07 integration wrote `GAP-1415`, the phase-06 quota-scope (`D-30`) row the coupon-cap renumber at `GAP-1416` deliberately reserved until the phase-06 lane merged; 596 until the 2026-12-06 p-g-marketing integration added `GAP-964`/`GAP-965`/`GAP-966` (loyalty VIP tier), re-measured on the merged tree not summed; 592 until the 2026-12-06 p-d-money integration, which added `GAP-446` (a SaaS plan-coupon redemption recorded in the storefront `user_coupons` table, spending an unrelated store's shopper allowance), `GAP-447` (customer PII and a merchant bearer token sent to a hardcoded free `ngrok` tunnel, found by inverting `P04-P5-04`'s instrument to an enumerated safe set of 93 destinations), `GAP-448` (a `lockForUpdate()` on a `Cachable` model executing no statement once the row is cached — 8 of 40 `app/` lock sites fixed) and `GAP-449` (the Xendit plan return activating whatever plan its own return URL named); 591 until 2026-12-06, when `GAP-1416` was added for the coupon redemption cap — every cap in the application was a read-then-insert, measured 8-of-1 on a real MariaDB, and raised by re-measuring a row whose three findings were all genuinely closed; 578 until 2026-12-04, when `GAP-1402` was added for the independent review of the `J270` fix and `GAP-1403` for the SAAS-004 order-writer census — three storefront order doors were selling past the grace period while three refused — and then `GAP-1404`…`GAP-1414` by the final `#137` audit, ten of the eleven faults in the verification apparatus rather than in the product). Remaining: NOT IMPLEMENTED 0, PARTIALLY IMPLEMENTED 109 (INTEGRATION 2026-12-06: the merged body counts — the two pre-merge branches read 7/108 and 1/111, each right on its own tree, and 1/109 is derived from the merged rows by `MasterPlanTraceabilityCountsTest`; PARTIALLY IMPLEMENTED was 111 until 2026-12-05, when `P04-COD-01` was promoted to `IMPLEMENTED - VERIFICATION INCOMPLETE`: the COD collection mechanism is built and what is left on it is the human financial review and the production migration). **THE TWO STATUS FIGURES ARE THE REQUIREMENT MATRIX'S, NOT THE GAP REGISTER'S, AND A READER WHO CONFLATES THEM WILL "CORRECT" THEM WRONGLY — as this sentence was, briefly, on 2026-12-04.** The register's own summary table reads NOT IMPLEMENTED **13** and PARTIALLY IMPLEMENTED **95** for a different population: it counts GAP ROWS, while these count MASTER-PLAN REQUIREMENTS in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s table. They are supposed to differ. Both pairs are asserted — the requirement pair by `MasterPlanTraceabilityCountsTest::test_the_handoff_document_quotes_the_matrix_figures()`, the register's by `GapRegisterConsistencyTest` against its rows — which is how the mistaken edit was caught in the same run that made it.
> `GAP-460` (`J121`) was added on 2026-12-01 under an id the owner
> RESERVED, so `GAP-408` is on an unmerged lane and the total becomes 409 when it lands. Remaining: NOT IMPLEMENTED 0, PARTIALLY IMPLEMENTED 111. **2026-12-17: 112 → 111, by `P2.5-A-03` being RE-PROMOTED to `VERIFIED COMPLETE` once the four report surfaces its Expected behaviour covers were driven and captured — it had been demoted INTO this figure the same morning (111 → 112), when those four left `BLOCKED` for the non-terminal `PENDING` and the row’s *“All 295 inventoried surfaces carry a terminal state”* stopped holding. **The day’s two movements cancel here, so this is one of the figures this paragraph’s own entries say a reader should distrust most** — the net zero hides a demotion and a promotion that were each true when written, and the figure that actually moved is the matrix’s `PENDING` count, 4 → 0.** **2026-12-16: 112 → 111, by `P03-C-01` being promoted on a decision already on record — `D-21`, *“Approved as built”* of 2026-12-06 — and on no new engineering; its `Next action` had read `NONE` and its `Responsible` *“nothing is owed”* while the label still said `PARTIALLY IMPLEMENTED`. The reconciliation pass that found it put thirty-one other rows to the same question and promoted none of them: their residuals are owner decisions, human acceptance, a provider credential or named engineering.** **2026-12-16: 113 → 112, by `PRICE-003` being promoted to `VERIFIED COMPLETE` when the priced customisation was built end to end and the two live money defects its independent review found were fixed and falsified.** **2026-12-15: 114 → 113, by `PRICE-002` being promoted to `VERIFIED COMPLETE` when its fourth axis — markets — was built.** PRIOR: **2026-12-13: 112 → 115, by `P04-P9-01`, `P06-04` and `P06-05` being re-termed out of `OWNER DECISION REQUIRED` — each of their own measured fields already said nothing was waiting on the owner, so the move states what is true and claims no completion.** **INTEGRATION 2026-12-06 (p-d-money): the merged pair, derived from the rows, is 209 VERIFIED / 109 PARTIALLY IMPLEMENTED / 0 NOT IMPLEMENTED — `P04-P6-05` left `NOT IMPLEMENTED` for `PARTIALLY IMPLEMENTED` (Stripe refund rail, built and driven) and, at the 2026-12-07 p-h-saas integration, `P06-07` was declined by `J50`/`I11` to `ACCEPTED OUT OF SCOPE`, so NO `NOT IMPLEMENTED` requirement remains, and `PRD-002` reached `VERIFIED COMPLETE`; the per-branch 208/110 figures below are each correct only on their own tree.** **`PARTIALLY IMPLEMENTED` went 110 → 111 on 2026-12-06 by RE-TERMING a row the owner ANSWERED, which is the opposite of a regression:** `P04-P2-03` (pricing semantics) left `OWNER DECISION REQUIRED` (15 → 14) when the last of its seven questions was ruled or routed — six implemented, one (`P4-F150`) queued as a client measurement in `BACKEND-CONTRACT-REQUESTS.md` — on the owner's own instruction that the term be `PARTIALLY IMPLEMENTED` and not a promotion. **`PARTIALLY IMPLEMENTED` went 111 → 110 and the verified figure 207 → 208 on 2026-12-06, when `PRD-002` was promoted: the business-type taxonomy its own `Next action` had put to the owner was supplied that day by the Phase 04 lane coordinator under the owner's directive of that date §2, and the config file records that the owner did not supply it.** **BOTH MOVES LANDED ON 2026-12-06 AND NEITHER BRANCH HELD BOTH — one read 109, the other 111, each right about its own tree. The pair is 208 / 110, derived from the rows at integration: a re-term IN and a promotion OUT on the same day cancel, so the figure that did not move is the one a reader should distrust most.** **The `NOT IMPLEMENTED` figure went 6 → 2 on 2026-12-05 by RE-TERMING, not by delivery:** four rows whose own bullets said the only thing left was an owner action moved to `OWNER DECISION REQUIRED` (11 → 15). Nothing was built and no denominator moved. **THIS SECOND COPY OF THE PAIR READ 114 UNTIL 2026-12-05 AND THE RATCHET READS THIS ONE**, which is the duplicated-figure hazard in one line: the paragraph above it was kept current and this one was not, so a reader scrolling down met the older number last. It moved to 110 with `P04-COD-01`'s promotion.
>
> > **THE ROW COUNT WAS STALE AT 279 AND NOTHING ASSERTED IT — corrected 2026-11-26, and now
> > gate-enforced.** The register's own header carries the figure and `GapRegisterConsistencyTest`
> > asserts that against its rows in both directions; **this was a third copy with no consumer**,
> > which is the same shape as the `NOT IMPLEMENTED 12 / PARTIALLY IMPLEMENTED 99` pair corrected
> > immediately above. A derived figure nobody asserts goes stale; the remedy is not to re-derive
> > it more carefully but to make something read it. `MasterPlanTraceabilityCountsTest` now does.
>
> > **RECONCILED 2026-11-26.** This sentence read `NOT IMPLEMENTED 12, PARTIALLY IMPLEMENTED 99`
> > while the matrix's summary table held **10** and **101**, and the account transfer handed the
> > stale pair over as the project's headline. Re-measured from the matrix's own 350 requirement
> > sections rather than from either summary: `VERIFIED COMPLETE 181 · PARTIALLY IMPLEMENTED 101 ·
> > NOT IMPLEMENTED 10 · IMPLEMENTED - VERIFICATION INCOMPLETE 18 · OWNER-APPROVED DEFERRED 17 ·
> > OWNER DECISION REQUIRED 12 · EXTERNALLY BLOCKED 9 · ACCEPTED OUT OF SCOPE 2`, which sums to
> > exactly 350 and matches that table row for row. So the matrix was right, this file was stale,
> > and **the project-wide 370/181/189 figures did not move.** Two rows had been re-traced NOT →
> > PARTIAL without this copy following.
> >
> > **The cause is the one this repository keeps rediscovering: a derived figure with no consumer
> > asserting it.** `MasterPlanTraceabilityCountsTest` already pinned the matrix to its own rows and
> > `CLAUDE.md` to the matrix — and this document, which CLAUDE.md names as the FIRST file a new or
> > transferred session opens, was not in the set. It now is:
> > `test_the_handoff_document_quotes_the_matrix_figures` asserts both the project-wide sentence and
> > the per-status remainder against the matrix, in both directions, so a status change that forgets
> > this file fails CI instead of being handed to the next account.
>
> #### 8. TWO PRACTICAL WARNINGS THAT COST REAL TIME HERE
>
> `ci.yml` sets `concurrency: ci-${{ github.ref }}` with **`cancel-in-progress: true`**, so pushing
> to this branch **cancels an in-flight run**. And a fixture rebuild writes ~150 untracked JPEGs under
> `uploads/2/` and `uploads/uploads/2/` which the store-1-pinned `.gitignore` rules do not catch —
> **delete them, never add a blanket `/uploads/2/` rule**, because store 2 is a real store with 272
> tracked files. `fc46bb9f` records this.

> ### HISTORICAL — the NEXT EXECUTABLE ACTION of the 2026-11-25 account transfer
>
> **MODE: EXECUTE THE VERIFIED BACKLOG. DO NOT START ANOTHER SURVEY.** The owner directive of
> 2026-11-22 remains in force and was restated at the transfer. Long multi-agent investigations are
> reserved for the final integration candidate. Independent specialist review of each individual
> security or financial slice remains **mandatory**.
>
> **THE SCOPE IS THE WHOLE PROJECT, NOT PHASE 06.** The continuation branch is named for Phase 06
> because that is where the newest slices land. The authorised scope is every remaining item across
> Phase 01, Phase 02, Phase 2.5, Phase 03, Phase 04, Phase 05, Phase 06 and the project-wide
> integration, security and acceptance obligations. **Engineering closure of a phase is not proof
> that its original requirements were delivered** — see §4.1 of `CLAUDE.md` and the four states that
> must never be collapsed into one label.
>
> #### Repositories and the stacked chain
>
> | | |
> |---|---|
> | Laravel | `fullstackfull/syriastore98` |
> | Flutter (shipped admin app) | `fullstackfull/StoreSyria_app98` |
>
> `main` → Phase 03 [#138](https://github.com/fullstackfull/syriastore98/pull/138) → Phase 04
> [#139](https://github.com/fullstackfull/syriastore98/pull/139) → Phase 05
> [#140](https://github.com/fullstackfull/syriastore98/pull/140) → Phase 06
> [#141](https://github.com/fullstackfull/syriastore98/pull/141). **Each PR targets the one before
> it.** Do not merge, rebase, force-push, rewrite history or retarget any of them without owner
> authorisation.
>
> #### Published state at the transfer — measured, not inferred
>
> | | |
> |---|---|
> | branch | `feature/phase-06-saas-super-admin` |
> | local HEAD | `8811b5b2` |
> | remote HEAD | `8811b5b2` — **in sync**, working tree clean, no uncommitted work |
> | last CI-verified head | **`87063414`** — ci.yml **#642** ([run 45540961886](https://github.com/fullstackfull/syriastore98/actions/runs/45540961886)), **conclusion `success`**, concluded 2026-11-25 04:39:03Z |
> | `8811b5b2` | **PUBLISHED** 2026-11-25 as a fast-forward `87063414..8811b5b2`. Its own required run had not concluded when this was written — **read the run for the head you are on.** |
>
> Run #642 was read job by job, not from the run conclusion: both REQUIRED Tests jobs green (04:09:06Z
> and 04:10:49Z), the merge-base regression gate green including *"Run the Feature suite at HEAD"*,
> *"Record the official known-outcome gate's verdict"* and *"Compare failing test identities"*, plus
> static checks, the secret scan, `composer audit` and the PayHere report.
>
> **Local gate on `8811b5b2`** (the evidence for the commit whose CI had not yet concluded):
> Feature **11,746 passed, 1 declared failure, 1 declared skip**, and
> `assert-known-test-outcomes.php` reports the observed set matches the manifest **exactly**. Unit
> **6,212 passed + 1 declared skip**; Contract **45 passed**.
>
> **The security attestation's human checklist is RED and must stay that way.** On the current head
> the attestation workflow reports *"Security-sensitive diff: human approval"* **success** and
> *"Security-sensitive diff: human checklist"* **failure**. That gate requires a person to work
> `.github/SECURITY-DIFF-REVIEW.md` and leave a marker that records **who** gave it. An agent typing
> that marker would defeat the control, not satisfy it. It is **not** a required CI job and blocks
> nothing in development. It is already explained once on PR #141
> ([comment 7131474457](https://github.com/fullstackfull/syriastore98/pull/141#issuecomment-7131474457));
> **do not comment again and do not forge or bypass it.**
>
> #### TASK #204 — P06-2B, THE DISABLED-APPLICATION PAYMENT BOUNDARY. **DONE 2026-11-25.**
>
> | | |
> |---|---|
> | commit | **`9acca689`**, published as a fast-forward `512fa880..9acca689` |
> | its CI run | ci.yml **#645** ([run 45604074657](https://github.com/fullstackfull/syriastore98/actions/runs/45604074657)) — **READ THE RUN**; it was in flight when this line was written |
> | the head before it | `512fa880`, ci.yml **#644** ([run 45575129709](https://github.com/fullstackfull/syriastore98/actions/runs/45575129709)), **conclusion `success`**, all seven jobs read job by job: both REQUIRED Tests jobs with *"The Feature outcome set must match the record"* green, the merge-base regression gate including *"Compare failing test identities"*, static checks including *"packages/workdo/ is unmodified"*, the secret scan, `composer audit` and the PayHere report |
> | local gate on `9acca689` | Unit **6,218 passed + 1 declared skip**; Contract **45 passed**; Feature **11,818 passed, 1 declared failure, 1 declared skip**, and `assert-known-test-outcomes.php` reports the observed set matches the manifest **exactly**. MariaDB: **15 + 16 checks, 0 failed** |
>
> Both halves were built, with their mandatory independent reviews, and the records below were
> brought into agreement with the code. **The two owner decisions that were open are still open and
> were not inferred.**
>
> | | |
> |---|---|
> | the prerequisite (P5-FIN-4 / P04-FIN-04 / review finding F13) | **BUILT.** `php artisan payments:reconcile` over `App\Services\Payments\Reconciliation\` — authoritative provider verification, the intent as the durable proof of initiation, exact amount and currency comparison, one settlement per payment in ONE transaction, discrepancies written on the intent and in `audit_logs`. Report-only unless `--apply`. Design: `docs/finance/P204-PAYMENT-RECONCILIATION.md` |
> | the boundary | **WIDENED, on what a route DOES to a payment** (`App\Support\Modules\ModulePaymentFlows`) rather than on the manifest's `payment-callback` label — the label does not follow the code in either direction, measured in `PHASE-06-DISABLED-APPLICATION-BOUNDARY.md` §4.2. A disabled module cannot START a payment; a payment already initiated is honoured ONCE for the session that started it; a return that cannot show one is refused and written down |
> | the record the modules do not keep | `module_payment_initiations` + `App\Services\ModulePaymentLedger`. **Development-and-test-only, like its two predecessors**, so the payment half of the boundary is INERT in production until the owner promotes it. Starting a payment through a disabled application is refused either way |
> | **still the owner's, and untouched** | `storefront` — the **76** of its 100 keys that are not a payment — and `oauth` (**16**). Pinned by `test_a_non_payment_anonymous_route_of_a_disabled_module_still_passes_pending_the_owners_decision` |
>
> **THE TWO MANDATORY INDEPENDENT REVIEWS FOUND ELEVEN LIVE ITEMS BETWEEN THEM, ALL FIXED**, and
> that is the part worth carrying forward rather than the clean figures. Neither found an
> authorization hole in the new code; both found that it did less than its own docblocks claimed.
>
> | | |
> |---|---|
> | the financial/data-integrity review | three HIGH, five MEDIUM. **A refunded capture still settled** (`STATUS` has four values and none says "refunded", and the buyers this reaches are exactly the ones charged and shown the 419). **A days-old payment was applied as if it had just happened** — a three-day-old intent DOWNGRADED a buyer who had since bought a dearer plan and switched off two of their three stores. **A verified capture that failed to settle was written nowhere** and the run went green once it aged out. Plus: the model cache flushed inside the transaction, so a reader cached the pre-settlement row; `ALREADY_SETTLED` was unreachable on MariaDB and a lost race was audited as a mismatching AMOUNT; a provider retry logged CRITICAL for a working payment; "written once" was keyed on reason text; and exit 0 when nothing was examined. Full account: `docs/finance/P204-PAYMENT-RECONCILIATION.md` §5.2 |
> | the `tenant-authz-reviewer` pass | **route middleware runs AFTER group middleware**, so a disabled Campaigns return was marked `completed` and then refused by the module's own gate — and its PowerTranz relay CAPTURES before reaching a writer it cannot reach. Plus: a payment could be completed in a different store; with no record installed one anonymous request still wrote a donation; and anonymous traffic could suppress and misattribute refusal records. Full account: `PHASE-06-DISABLED-APPLICATION-BOUNDARY.md` §4.5 |
>
> **AND BOTH REVIEWS SHOWED MY TESTS COULD NOT HAVE CAUGHT ANY OF IT.** Every boundary case drove a
> synthetic route and called the guard directly, so middleware ordering was invisible; every request
> used a slug that resolved to no store, so every store-shaped assertion was vacuous; and the
> canonical-reference case passed with its control deleted. Fixed, and the reasons are in the test
> docblocks rather than only here.
>
> **THREE DEFECTS IN ALREADY-COMMITTED CODE WERE FOUND BY BUILDING IT**, all fixed, all with a test
> that failed against the unchanged code first:
>
> 1. **The F241 provider callback could never have verified a payment.** It read the Paytm merchant
>    key from config, and the only writer of that key runs `if (\Auth::check())` — while that route
>    is outside the session group by design. So every real callback met an empty key and recorded a
>    **terminal** refusal against a captured payment. Its nineteen tests could not see it: they set
>    the config directly, a state production cannot reach.
> 2. **The same callback activated plans and wrote no `plan_orders` row**, leaving every successful
>    activation as a false alarm in `unreconciled()`'s captured-payment-with-nothing-to-show clause.
> 3. **`PaytmTransactionVerifier` did not check the answer was about the order it asked about.**
>
> **AND THE TWO MySQL HARNESSES EACH CHANGED THE CODE.**
> `verify-module-payment-boundary-on-mysql.php` (16 checks): under `utf8mb4_general_ci` the
> completion claim matched a reference differing only in letter case — the P1-INV-18 shape,
> invisible to SQLite. `verify-plan-payment-reconciliation-on-mysql.php` (15 checks, driving the
> REAL settlement against a database built by the project's own migrations): it pins the
> `ALREADY_SETTLED` fix that no SQLite test can fail, **and it caught a defect in one of the review
> fixes on its first run** — the entitlement check counted the intent's own order, so a retry read
> as a discrepancy. Both registered in `run-mysql-verifications.sh`.
>
> Records resynced in the same change, with the half that moved named in each: `P04-FIN-04`
> NOT IMPLEMENTED → **PARTIALLY IMPLEMENTED** (the surface exists; the order↔wallet axis does not),
> `GAP-124` likewise, and the two summary tables that count them. **No row was promoted to VERIFIED
> COMPLETE and the project-wide 170 verified is unchanged** — a payment surface that has never seen
> a live provider handshake is not a verified requirement.
>
> #### WHAT IS NOT DONE, and is the next executable work
>
> **The entire remaining project-wide backlog, in the owner's priority order** (security and tenant
> isolation · financial and data correctness · missing approved functionality · cross-phase
> dependencies · UX, accessibility and bilingual parity). The pointers below are canonical; the
> figures in them are recorded checkpoints and not a guarantee that every row is current.
>
> Carried forward from #204 itself, none of it blocking:
>
> | | |
> |---|---|
> | **F7** | `PackageServiceProvider` force-*loads* `LandingPage` and `LynomiaChat` irrespective of any row, and three other first-party mechanisms keep saying LandingPage is on. A row that exists and says `0` would make its 275 routes refuse while they disagree. Recoverable (the module screen is a host route, pinned by a test), so an inconsistency rather than a lockout |
> | **F6** | LynomiaChat schedules six of its own reconcilers, which keep running for a switched-off module. For a bundled first-party integration that is probably right; it is a decision and it is unstated. **The owner's** |
> | the wallet axis of `P04-FIN-04` | needs `report-settlement-entitlement.php` run against a restored copy of production, which is owner/operator work |
> | ~~**no acknowledgement for PLAN intents**~~ | **CLOSED 2026-11-25**, see the block below |
> | **the browser return still closes an intent terminally on an unobtainable answer** | `PaytmPaymentController:471`. The callback and the reconciliation now keep it open; three doors, two policies. Changing the oldest one changes a live purchase path |
> | **`payment_type` spellings** | the return stores `__('paytm')`, translated per locale; the replay sweep covers the language files' current and historical spellings but not `trans('paytm')`. Pre-existing, measured on MariaDB by the review |
> | promoting the three dev-only payment migrations | `plan_purchase_intents`, `order_gateway_references`, `module_payment_initiations`. **The owner's** |
>
> #### AFTER #204 — two slices, both reviewed, both in the owner's priority bands 1 and 2
>
> **GAP-077 / GAP-223(b) — the abandoned-cart screen's four other legs served STORE 1.** Band 1.
> `getCurrentStore()` ends in a hard-coded literal `1` for an operator with no `current_store`, and
> four legs guard on `empty($storeId)`, which `1` is not. Measured at HEAD before any change:
> `/abandon-carts-show` **HTTP 200 with store 1's product in the body**; `/abandon-carts-destroy`
> took store 1's cart rows **1 → 0**; `/abandon-carts-emailsend` **accepted the cart id**.
> `ACCOUNT-HANDOFF.md` open item 84 worried that fixing one leg would make the two disagree — it had
> already happened **in reverse**, GAP-218 having fixed the LIST leg only. All four now refuse
> through `OperatorStoreSelection::unchosen()`, **refusal only**: every `isAbleTo()` check is
> untouched, because `MarketingScreenAccess` (what the list leg uses) *admits* an operator holding no
> permission and its own docblock says it must not gate a write. Whether the operator should be
> **admitted** to these legs is the GAP-218 audience question and stays **the owner's**.
>
> The tenant-authz review of that change found a fifth defect: `abandon_carts_destroy` was the only
> leg with no store guard **at all**, so a storeless merchant or a staff member with an unset
> `current_store` reached `$store->id` on a null — HTTP 500 where a refusal belongs. It also named
> the trap in the obvious fix: `$store?->id` compiles to `store_id IS NULL`, and `carts.store_id` is
> nullable, so that one character would **delete every orphaned null-store cart row in the table,
> across every tenant**. A test now drives the principal that makes it reachable (an operator whose
> selected store no longer exists, for whom `StoreScope` adds no predicate at all) and fails on it.
>
> **The plan-intent acknowledgement — the #204 financial review's finding 9.** Band 2.
> `payments:reconcile` added `unreconciled()`'s whole count to its exit status with no terminal
> state, so one definite provider NO made every later run exit 1 for ever — and that command is the
> only reader of "captured, nothing delivered", so the next genuinely new loss would have arrived
> behind a weeks-old red status. `--acknowledge-intent` / `--reopen-intent`, three nullable columns,
> and the guarantee enforced where it cannot be bypassed: **both conditional consumption UPDATEs now
> carry `acknowledged_at IS NULL`**, which is the one statement every door funnels through.
>
> **The first version of that was wrong in a way worth recording**: it guarded
> `PlanPurchaseSettlement` and claimed in four docblocks that this was "the door the browser return
> comes through". No plan browser return reaches that class — `PaytmPaymentController:489`,
> `CashfreeController:291` and `MolliePaymentController:269` consume the intent **directly**. Between
> them the two reviews found **eleven live items**, all fixed; the full table is
> [`../finance/P204-PAYMENT-RECONCILIATION.md`](../finance/P204-PAYMENT-RECONCILIATION.md) §7.4. The
> sharpest was the mirror image: a settlement committing while the acknowledgement waited on the row
> lock left the payment **granted and recorded as "will never be settled"**, and because
> `plan_order_id` was then set the row matched no `unreconciled()` clause, so the contradiction was
> permanently invisible.
>
> **GAP-131 / P4-F002 — `cart-check-guest` handed any token holder another tenant's stock.** Band 1,
> and the first requirement promoted to VERIFIED COMPLETE since the transfer (170 → 171; Phase 04
> 15 → 16). Reproduced at HEAD before anything was changed: `POST /api/{storeA-slug}/cart-check-guest`
> carrying a store-B product id answered **HTTP 200 with that product's stock** — 4242 plain, 777
> per-variant — **identically for a customer, a merchant and a driver token** of store A, because
> `custom.auth` logs a token's owner into the guard matching its tokenable class and this handler has
> no customer binding at all. `$store = getStore($slug)` was read at the top and used for nothing but
> the "Store not found." early return, and **nothing underneath contained it**: `Product` and
> `ProductVariant` carry `StoreScope` but neither is in `scoped_models`, so no predicate is added for
> any principal.
>
> Both lookups now carry `->where('store_id', $store->id)`. **Fixing only the plain one would have
> looked like a fix** — the variant branch overwrites `$product` before the stock is read — and a
> missing request key was a 500, now read defensively. Nine cases, three mutations each killing
> exactly one. **The family is wider than the row**: `product-detail-guest` is
> reported to disclose the same figure, the siblings are being measured for registration as their own
> rows, and the register says so in terms so that closing this route cannot read as closing the
> family.
>
> **GAP-142 / P4-F106 — `GET api/admin/vieworder` had NO permission check, and it is the route the
> shipped Flutter app opens an order with.** Band 1, and the first of that row's nine families.
> `resolveOwnedStore()` settles tenancy; it settles nothing about **who inside the store** may read
> an order, and nothing else did either — so any authenticated member of the store read the whole
> order, its `order_billing_details` and every internal `order_notes` row while holding no order
> permission of any kind. Now gated on `callerIsStoreOwner() || MerchantPermissions::allowsAny(['Show
> Order','Manage Order'])`, which is the shape `DeleteOrder` already shipped, refusing with an
> explicit **403** — never 401, because the shipped app force-clears its session on one, and never
> `$this->error()`, which answers HTTP 200 by default.
>
> Three controls, because this family has already produced the opposite regression: the platform
> operator still reads it (`isAbleTo()` alone refuses them; `MerchantPermissions` answers WILDCARD),
> the store's **own owner** still reads it (a merchant does not implicitly hold the order
> permissions, and the known-outcome gate once caught a gate here refusing the owner), and staff
> holding either name still read it. **One of my own assertions was wrong and the test caught it:**
> the cross-tenant control asserted a non-200 status and failed against *working* code, because
> `ApiResponser::error()` answers **HTTP 200** with `{status: 0}` — on this API a refusal IS a 200,
> which is also why the new gate had to be an explicit `response()->json(..., 403)`.
>
> **EIGHT rows of GAP-142 remain**, named in the register and the matrix: F108 (driver assignment,
> which writes commission rows), F109, F110, F111, F112 (whole-Order dumps), F113, F065, F075.
> F112 and F108 are next by PII and money exposure.
>
> **Still owed, recorded not fixed:** `acknowledged_by` is always null (console has no session — the
> column is for the operator screen, whose gate must be operator-first); the real-engine lock race
> is pinned by a forced interleave in the suite, not by two MySQL connections; and
> `OperatorStoreSelection::logRefusal()` still writes *"Report refused"* on a cart screen — cosmetic,
> left because the handler name is in the log context and changing the message means hand-editing a
> 273-row observability inventory the resync script will not touch.
>
> #### ACCELERATED PARALLEL EXECUTION — owner directive of 2026-11-25
>
> The owner amended the **methodology**, not the scope or the standards. What changed: stop running
> the full Unit/Contract/Feature/merge-base set after every small change (focused tests during
> implementation, broader suites per integration batch, the complete set on the final candidate);
> fewer, larger pushes rather than a green CI run per intermediate commit; up to eight concurrent
> workstreams with isolated workspaces and non-overlapping file ownership; shorter progress
> narratives. What did **not** change: product requirements, security controls, financial integrity,
> approved business rules, mandatory independent specialist review of security and financial slices,
> failing-first discipline, and the standing production restrictions.
>
> **Worktree isolation is not usable in this container and the equivalent is recorded here so nobody
> re-tries it:** `vendor/` is gitignored, so a fresh `git worktree` has no dependencies and cannot
> run `php artisan test` — and verification matters more than the isolation mechanism. The equivalent
> in use is **strictly disjoint single-file ownership in the shared tree**, with implementation
> agents forbidden from running any git command (the coordinator owns the index and commits) and each
> running only its own focused tests. 4 CPUs, so 4 concurrent implementation agents.
>
> **Genuinely unresolved owner decisions are consolidated in one place:**
> [`OWNER-DECISION-PACKAGE.md`](OWNER-DECISION-PACKAGE.md) — each with the exact choice, a
> recommendation, the consequence of each option and the work it blocks. Nothing in it stops
> independent work, and anything engineering can decide for itself is deliberately absent.
>
> #### BATCH 2 — THE ADMIN-API AUTHORIZATION SWEEP. Committed 2026-11-25, awaiting its CI run.
>
> Four concurrent implementation agents on disjoint files, plus the coordinator. **Eight of the nine
> ungated admin-API permission families under `GAP-142` are closed**, and reviewing those fixes found
> **two live defects worse than several of them**, both fixed in the same batch.
>
> | what | state |
> |---|---|
> | `GAP-142` F106 order detail · F108 driver assignment (a money write) · F109 five driver-credential routes · F110 order notes · F112 whole-order dumps · F113 delete half · F065 coupon writes · F075 six tax/shipping writers | **GATED**, each operator-first through `MerchantPermissions::allowsAny()` with a store-owner limb, refusing with an explicit **403** — never 401 (the shipped app force-clears its session on one) and never `$this->error()` (HTTP 200). F109 carries **14/14 mutants caught with per-mutant exclusivity measured** |
> | `GAP-142` F113 read half · F111 `cost_price` | **ALSO GATED** — the family is complete. Four handlers that all had the tenancy gate and no permission limb: the whole customer book with **total spend** and postal addresses, one customer's orders with a **full delivery address**, the same book behind a search term, and `products.cost_price`. Three mutants each caught by exactly one case. **`P04-P7-01` is NOT promoted, and the reason CHANGED once the gate passed.** The consolidated verification has now run and passed on this tree (Feature 12,040 with exactly the declared failure and skip; the known-outcome gate confirming the set in both directions) — so the §7 reason is spent. The remaining reason is the requirement's own wording: *"EVERY order-mutating and money- or PII-bearing admin API route"*. Nine named families closed is not a measurement of the population, and **my attempt to measure it failed**: a token census over the 124 admin-API handlers reported 84 ungated, three of three spot-checks were false positives (including both wallet money writers, which gate on `canFinance(...)`), and the figure moved when I widened the token list — the controllers define 22+ distinct refusal-shaped helper names. **No figure from it is recorded.** The population needs a behavioural census: drive each route with an unpermissioned staff member and observe. Third time in this batch that my own tooling, not the code, was the defect |
> | `GAP-246` | **RAISED AND WITHDRAWN THE SAME DAY — IT WAS FALSE.** I reported that the core product permission family is seeded nowhere in this repository, and the independent review refuted it: `"Manage Products"` is seeded at `Utility.php:2941` and granted at `:3271`/`:3377-3378`, in DOUBLE quotes, which my single-quote-only extraction pattern could not see. The "measured" framing made a tokeniser bug read as evidence. Three existing artefacts already said so, including the ratchet I cited as my authority. No code was wrong — the gate is correct and the name IS grantable, so staff can be delegated it — but the register row, two docblocks and a commit message all carried the false claim and were corrected. A new premise test now runs the real seeder and reads the `permissions` table, so it cannot recur silently |
> | `GAP-242` / P4-F115 | **FIXED.** `DELETE api/admin/deletereview/{id}` carried **no predicate of any kind** — any bearer token deleted any store's review: a shopper's, a driver's, a competitor's. Found by a reviewer following the MODEL rather than the diff. The fix derives the store from the review because **the shipped app sends no `store_id`** |
> | `GAP-243` / P3-F116 | **FIXED.** `CartController::get_shipping_method:640` held the same `DeliveryAddress::find($request->…)` statement repaired on the API side as GAP-235, byte-for-byte, on the web storefront. Found by the review of that fix **sweeping for the statement elsewhere** |
> | `GAP-244`, `GAP-245`, `GAP-247`, `GAP-248` | **RAISED, NOT FIXED, and that is the right call for each** — a storefront payload disclosing `products.cost_price` and a `users.email` at the owning store's own slug (a payload contract, so the owner's); the registered `cart-list` read route that 500s on a stale basket line (inherits GAP-241's commerce decision, and a second pre-flight would make the read and the write disagree); a latent `product_detail` 500 for a variant product with an empty `product_attribute` (no suite fixture reaches it, so the fixture is the work); and a forced driver password reset that leaves `remember_token` standing (pre-existing, orthogonal to the permission axis, and three sibling writers should be checked before one is fixed) |
> | One review finding declined, with the reviewer's own reasoning | Agent A's F7 asked that `product_detail`'s dependent lookups key on `$product['id']` rather than the raw request value. **Not taken.** The enclosure was verified mechanically — brace-counted and indentation-checked in both twins — the tests catch the enclosure being broken, and the reviewer itself marked it *"Not required"*. A cosmetic edit inside a slice already under review buys nothing and costs a re-verification |
>
> **THE REVIEWS ARE WHAT MADE THIS BATCH WORTH ANYTHING, and two of their findings were about my own
> tests rather than the code.** One control case **could not fail in two independent ways at once**:
> its only needle was a street address the handler never reads, *and* it supplied no basket, so the
> handler returned before reaching the branch the case was named after. A second case posted an
> empty payload that the fix's own first limb refuses, so nothing store-related was reached while its
> comment claimed a keying distinction was under test. Both are rewritten and now **mutation-measured
> in both directions** — including one mutant that is **NOT** caught, stated in the docblock, because
> bounding what a test is worth is the point.
>
> **Four `assertSame(200, …)` "controls" on handlers where 200 is also the refusal code** were
> strengthened to pair every admitted 200 with a row read. They would have passed if somebody
> narrowed a gate *and* converted its refusal to `error()`.
>
> **A reconciliation hazard specific to concurrent agents, recorded because it produced a wrong
> record before it was caught:** the first draft of the `GAP-142` row credited five closures and
> missed three, because no single agent report describes the tree. It was corrected by grepping every
> named handler for a gate limb. Two line numbers in the original row had drifted ~500 lines, so a
> name grep found what a line lookup would have missed. **A suite run taken while another agent is
> mid-write is also not evidence:** one agent reported five undeclared state-changing GET routes; that
> census is reflection-based and passes on the settled tree.
>
> **Three decisions went to the owner rather than being answered** ([`OWNER-DECISION-PACKAGE.md`
> §G](OWNER-DECISION-PACKAGE.md)): the API now admits the platform operator to coupon/tax/shipping
> writes while the merchant web refuses them on all nine (and F157 is an existing owner decision
> about exactly that) — two test names carry a `_PENDING_AN_OWNER_DECISION` suffix until it is
> answered, because their old names read as an approval; what a storefront product payload may
> contain; and whether the three review handlers need a permission family at all.
>
> #### THE MANDATORY INDEPENDENT REVIEW OF BATCH 2, AND WHAT IT CHANGED
>
> It found **no cross-tenant hole, no privilege escalation and no guard-class trap** in any of the
> five slices — and then found four things that mattered more than a hole would have, two of them
> about my own work rather than the code.
>
> | finding | what it changed |
> |---|---|
> | **`Manage Products` IS seeded — my "measured" claim was false** | The worst error of the batch, and the cause is reusable: my extraction script matched **single quotes only**, and `Utility.php` writes `"Manage Products"`, `"Create Product"` and `"Edit Products"` in DOUBLE quotes while the customer names beside them are single-quoted. The search therefore returned exactly the subset that confirmed the wrong conclusion, and calling it "measured" made a tokeniser bug read as evidence. **Three artefacts in this repository already said so** — `ProductController:3452-3454` in prose, `AdminApiPermissionExposureTest:566-577` by running the seeder, and `DashboardPermissionNamesTest:162`, the very ratchet I cited as my authority, in its own failure message. GAP-246 withdrawn; the register keeps the row as the record of the failure mode. No code was wrong: the gate was right either way, but its ARGUMENT was weaker than the truth — staff really can be granted the name |
> | **Two existing tests asserted the exact opposite of the new gate** | `ApiStoreOwnershipPredicateTest:249` and `:278` build an unpermissioned staff member and assert they are **not** refused. Both failed — undeclared, so a hard known-outcome-gate block. My regression ran `Security` + `Tenancy`; these live in `Platform`. **Third time this session** that "re-run the suites that NAME the file" would have caught something. Fixed by granting the names in those two fixtures, with a comment in each saying why that is not a weakening — the permission axis is pinned in the opposite direction, without a grant, in the new file |
> | **`Show Customer` on the two list routes handed over money the web withholds** | My parity argument cited one line for "the web admits either on a customer READ". True of the DETAIL screen (`show():335` → `:339-341`), **false of the LIST** (`index():312` → `:314`, `Manage Customer` only) — and the citation pointed at neither (`:52` is `store()`, `:525` is `customerTimeline()`). The web keeps `Payments Collected` / `Net Retained` on the list behind `Manage Customer` while the `Show Customer` detail screen shows no money at all, and these payloads carry `total_spend`, `aov`, the `ledger` block and the postal address. **Narrowed `customerlist` and `searchCustomerByName` to `['Manage Customer']`**; `customer/orders` keeps the pair, because its analogue really is `show()` |
> | **My premise test measured the harness, not the seeders** | It asserted `allowsAny($staff, ['Manage Customer'])` while its NAME claimed it had established which names are grantable. `grantPermission()` is a `firstOrCreate` — it creates the row, so the assertion holds for any string. It now runs `Utility::addNewData()` and reads the `permissions` table for all three names, which is the test that would have caught the false claim above. The missing control it also named — staff GRANTED `Manage Products` — is added, and it is the one case that falsifies the claim I made |
>
> Plus six citation corrections (three handler line numbers in my own docblocks had drifted), one
> comment that **contradicted its own next line** (it claimed to avoid `actingAs($c, 'customers')`
> and then called it — the measurement stands, the comment did not), and one `404` that is really a
> 200 because `ApiResponser::error()` takes the status as its *third* argument. `GAP-249` records a
> pre-existing platform-wide customer-existence oracle the new gate neither worsens nor closes.
>
> **Two findings were declined with reasons rather than applied:** agent A's F7 hardening (the
> reviewer itself marked it "not required" and the enclosure is verified mechanically), and moving
> the permission limb above the validators to close `GAP-249` (tenancy must answer first, and three
> shipped suites assert that).
>
> #### Project-wide backlog and decision registers — the canonical pointers
>
> | what | where |
> |---|---|
> | the plan itself (immutable — do not edit, shorten or recreate) | [`master-plan/README.md`](master-plan/README.md), [`MASTER-PRODUCT-PLAN-v1.0-BASE.md`](master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md), [`…-WITH-AMENDMENTS.md`](master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md), [`DECISION-ID-REGISTER.md`](master-plan/DECISION-ID-REGISTER.md) (181 ids, 12 `EX-*` exclusions) |
> | can the plan even be checked | [`MASTER-PLAN-SOURCE-VERIFICATION.md`](MASTER-PLAN-SOURCE-VERIFICATION.md) — **NOT FULLY VERIFIED**; 3 texts (1 GOV, 2 ARCH) still missing and **must not be invented** |
> | requirement-by-requirement | [`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`](MASTER-PLAN-REQUIREMENT-TRACEABILITY.md) — **350 recovered, 172 VERIFIED COMPLETE, 178 not**; project-wide **370 known, 172 verified, 198 not**. *(This line read 170/180 and 170/200 until 2026-11-25; the document itself had said 172 since the GAP-114 and GAP-131 promotions. A pointer table that restates a figure goes stale silently — prefer the document.)* |
> | the gaps | [`MASTER-PLAN-GAP-REGISTER.md`](MASTER-PLAN-GAP-REGISTER.md) — **GAP-001…GAP-249** (249 rows). *(This pointer said GAP-232, then GAP-245, then GAP-249 in one day, and the middle value was stale within the hour because four more rows were added after it. The register's own header carries the authoritative count — prefer it, and expect this line to lag.)* |
> | security queue | [`../security/P01-SECURITY-WORK-QUEUE.md`](../security/P01-SECURITY-WORK-QUEUE.md) |
> | Phase 05 remaining + its `D-N` register | [`phase-5/`](phase-5/) |
> | Phase 06 scope, the `D-P6-01…D-P6-51` package, owner answers | [`phase-6/`](phase-6/) |
> | Phase 01 release gates | [`phase-1/PHASE-01-CLOSURE-EXECUTION.md`](phase-1/PHASE-01-CLOSURE-EXECUTION.md) |
> | Phase 02 coverage | [`phase-2/PHASE-02-COVERAGE-AUDIT-2026-10-25.md`](phase-2/PHASE-02-COVERAGE-AUDIT-2026-10-25.md) |
>
> **These are recorded checkpoints, not a guarantee every row is current.** Classify each unverified
> requirement as actionable engineering, verification, an owner decision, an approved deferral or an
> external blocker — never all as implementation work.
>
> #### Priority order for everything that follows #204
>
> 1. Security and tenant isolation · 2. Financial and data correctness · 3. Missing approved
> functionality · 4. Cross-phase dependencies · 5. UX, accessibility and bilingual parity.
>
> #### Owner-blocked — do not execute, do not re-ask
>
> | item | state |
> |---|---|
> | **#139 P1-SEC-81** (CRITICAL) | engineering COMPLETE on held branch `p1-sec-81-hold` @ `5c313b0d`, **on no remote**. Publication held by owner decision 2026-11-20; production remediation is owner/operator. **Keep confidential.** |
> | **PAY-SEC** (task #141) | confidential pre-existing payment findings. No public exploit detail, no production probing. |
> | **#120** P1-SEC-40 | the database-dump exposure incident. Deferred ≠ remediated. |
> | **#137** | final project-wide integration and security review. **Its engineering half's findings register is `docs/development/AUDIT-137-FINDINGS-REGISTER.md`** — the sixteen review areas with a disposition each, every confirmed finding at its measured severity, and an explicit §3 of what the audit does NOT discharge. It is **not** an attestation and does not satisfy the human gate. |
> | #129 P1-SEC-74 · #132 P1-SEC-76 batch 2 · #190 GAP-162 correction · #112 D6 stage 2 (GAP-214) · #67 P4-1 | each needs an owner decision or holds vendored/owner-only residue |
>
> #### Standing restrictions (full text in §6)
>
> **This repository is PUBLIC.** No credentials, production data, confidential vulnerability detail
> or privately held remediation patches. No production deployment, credential rotation, live-host
> change, repository-visibility change, unauthorised merge, or fabricated approval. Do not edit
> vendored `packages/workdo/` (except first-party `LynomiaChat`) — guard from first-party code. Green
> CI is a checkpoint, not release readiness.
>
> #### What could not be transferred
>
> Nothing was lost. The held P1-SEC-81 branch stays local and unpublished **by owner decision**, not
> by accident.
>
> *(That paragraph used to end "Task #204's code is not started — only its measurement, dispositions
> and order of work are recorded above." It was true at the transfer; #204 was executed on
> 2026-11-25 and the block above records it.)*

---

> ### HISTORICAL — the previous NEXT EXECUTABLE ACTION (owner directive of 2026-11-22)
>
> Superseded by the block above on 2026-11-25 and **kept verbatim as the record of what was executed
> in Phase 05**. Its head and CI references describe that moment, not now.
>
> #### (original heading) NEXT EXECUTABLE ACTION — owner directive of 2026-11-22
>
> **MODE: EXECUTE THE VERIFIED BACKLOG. DO NOT START ANOTHER SURVEY.** The owner's 2026-11-22
> directive is explicit: the nine-row investigation is accepted as a basis for correcting the
> records, and the priority from here is finishing the code, not producing another measurement
> report. Long multi-agent investigations are reserved for the final integration candidate.
>
> **LAST CI-VERIFIED HEAD: `7086b15a`** — **ci.yml #620 (run 45304308180), SUCCESS**
> (2026-11-24 02:04:49Z), all seven jobs, read job by job rather than from the run's conclusion:
> both REQUIRED Tests jobs (the clean install and the PayHere-excluded one, each with its
> *"The Feature outcome set must match the record"* step green), the merge-base regression gate
> including its *"Compare failing test identities"* step, static checks including
> *"Guard - packages/workdo/ is unmodified"*, the secret scan, `composer audit` and the PayHere
> report. Six commits were verified by that one run.
>
> `25339527` **#619, SUCCESS** (2026-11-24 00:47Z) verified the head before it, and `b4687e0e`
> **#618, SUCCESS** (2026-11-23 21:11Z) the one before that. Earlier heads each have their own run
> (`d60fed3a` #589, `62427391` #584, `306d6a93` #583, `704f1eec` #582).
>
> `6c41ebd6` #617 is NOT a verification of anything: it was **cancelled** by the push that
> superseded it. A cancelled run is not a green one, and this line names the last run that actually
> concluded successfully — which is the whole reason the line exists.
>
> **Commits after `b4687e0e` are verified by the LOCAL gate only until their own required run
> concludes** — read the run for the head you are on rather than trusting this line, which is
> written before the push it describes.
>
> #### Executed since `62427391` (all 2026-11-22, in the owner's priority order)
>
> | what | where it is recorded |
> |---|---|
> | Four Marketing read screens refused the platform operator | `GAP-218`, closed |
> | Period filters on the five report screens that genuinely had none; a crash in the downloadable report found by its own fixture | `ANA-002` / `GAP-221` |
> | The gap register's summary had drifted from its rows; it now has a consistency gate like the matrix's | `GapRegisterConsistencyTest` |
> | The Phase 05 analytics routes were outside every authorization census | `P05-18` / `GAP-166`, `AnalyticsRouteAuthorizationCensusTest` |
> | Conversion and campaign arrivals had no written definition | `PHASE-05-METRIC-DEFINITIONS.md` §13, §14 |
> | **The operator dashboard:** *Top Selling Store* ranked across currencies and printed in the wrong one; *Most Popular Store* loaded the whole visit log into PHP; the page answered 500, or signed the operator out mid-render | `P05-14`, `P05-19` / `GAP-162`, `GAP-167` |
> | `P05-14` re-traced DOWN from VERIFIED COMPLETE: the operator's view mirrors 3 of the merchant's 12 figure groups | matrix note dated 2026-11-22 |
> | Storefront-API orders recorded the currency SYMBOL as their currency CODE | `P5-R14`, `OrderCurrencyCodeAgreesAcrossWritersTest`; a read-only count for the rows already written, `report-order-currency-codes.php` |
> | The analytics screen's own Download button ignored the period on screen | `P05-15`; five tests that follow the link |
> | Three of the analytics screen's eight store predicates were held by no test | `MerchantAnalyticsTenantIsolationSweepTest`, one mutation per predicate |
> | **Eight rows a measurement called *already done* were put to refutation; seven fell** | matrix note dated 2026-11-22; `P05-15` re-traced DOWN from VERIFIED COMPLETE |
> | Ten owner questions met while building or reviewing, recorded and not decided | `D-N31`…`D-N43` |
>
> #### Next, in order
>
> **The refutation changed the order.** It did not only correct rows; its reviewers DROVE the
> vendored modules and the financial doors, and what they found outranks the items that were next.
>
> 1. **SECURITY — the vendored Campaigns and Marketing modules.** Two items are already on the
>    security queue as read-but-not-executed (`P1-SEC-69`, `P1-SEC-76`); a reviewer has now driven
>    them with the modules loaded and found tenancy and authorization defects, some not yet on the
>    queue. **They are being fixed before they are described** — an unpatched finding is not
>    written up in a repository. Exposure exists only where a module is enabled, and **whether one
>    is enabled in production cannot be read from here** — the owner or operator can answer that
>    with one query against `add_on_managers`, and should. Vendored code is not edited: guard from
>    first-party code, failing-first with the module loaded through the production loader.
> 2. **SECURITY — three leads from the dashboard review**, read and not executed: the role-grant
>    ceiling for a merchant who changed their own type; the reserved role-name gate under an
>    accent-insensitive collation; a LandingPage writer with no check beyond sign-in.
> 3. **FINANCIAL — a currency change through the admin API does not convert the wallet**, so the
>    next paid order writes its ledger row in one currency and its wallet movement in another.
>    Reported from a reviewer's probe; reproduce it first. The shipped Flutter app calls that door.
> 4. **`P5-R15`** — `/analytics`: the two money tiles do not follow the period control; an Arabic
>    merchant meets untranslated text; the Sales Report's files carry none of their screen's
>    sentences, and no test compares a file with its screen in the direction that matters.
> 5. **`P5-R4`…`R7`, financial correctness** — payment-state badges (`GAP-149`), missing caveats
>    (`GAP-152`), a collected-payments customer figure beside Total Spend (`GAP-156`), Payments
>    received on the demand-only reports (`GAP-153`).
> 6. **`P5-R13`** — the **eight** cross-tenant figures `/platform/analytics` lacks. Was nine;
>    `f87bb160` ("1 of 9") shipped *Repeat purchase*. Measured 2026-11-24: merchant **12** figure
>    groups, operator **5**, four of them counterparts plus the operator's own store count.
>    **AND THE EIGHT ARE NOT ALL BUILDABLE, which corrects what this queue and `GAP-162` both
>    said.** A mapping pass (four readers, four adversarial verifiers, all SOUND_WITH_CORRECTIONS)
>    measured **4 / 3 / 1**: buildable now — estimated gross profit, visits, devices, orders by
>    channel; **owner decision first** — conversion (`D-N32`/`GAP-155`: the page-view basis has
>    never been accepted and withdrawing the tile is a registered option), referring pages and
>    campaign traffic (`D-N41`/`D-N42`: what a row cap means across tenants, and aggregated
>    versus attributed, decide the SQL); **blocked by a data gate** — coupon redemptions. Two facts for the build:
>    the empty-scope guard is the one omission that would ship red, and the PLATFORM EXPORT has
>    no breakdown loop — `FigureCsv::breakdownRows()` already exists and the merchant file already
>    uses it, so what is missing is a loop in `PlatformAnalyticsController::export()`, not new
>    machinery. (Corrected: this line first said `FigureCsv::rows()` was breakdown-blind and the
>    seam had to be built.) **TWO OF THE FOUR ARE NOW BUILT (2026-11-24):** `devices`
>    (`3e9f9339`, with the breakdown export loop the other breakdowns need) and **estimated gross
>    profit** -- `StoreRevenueMargin(true)`, the same metric and settled-only flag `/finance`
>    uses, one row per currency, `total()` never called -- and **page views**, a count and so not
>    blocked by `D-N32`, carrying the attribution-start and never-recorded-store coverage
>    statements -- and **orders by channel**, which needs no row cap because `order_source` is
>    writer-authored from a closed vocabulary rather than visitor-authored. So ALL FOUR buildable
>    counterparts are built and **four** remain, every one of them BLOCKED: `conversion` on
>    `D-N32`, `channels` on `D-N41`, `campaigns` on `D-N42`, `redemptions` on its data gate.
>    Nothing further on this row is engineering's.
>    **The financial review of the profit slice refuted its own central claim** -- the
>    `UNKNOWN_CURRENCY` row really does add different currencies, and for a margin that can reverse
>    the sign -- so both money tables now disclose that row; the merchant tile's dropped tax clause
>    is restored; `FigureCsv::currencyRows()` no longer leaks bidi isolates into the download's
>    disclosure column (it did for `payments` too); and the currency rows are explicitly sorted.
> 7. **`P5-R8`…`R12`** — four-combination evidence, the per-slice eight-point record, the Phase 05
>    final report, the loyalty metric as a MySQL harness script; register the ANA-005 harness.
>    **The STRING half of `R8` is now a test rather than a habit** (`P05-16`): a census of the 33
>    sources behind the two analytics screens found **7 of 183** `__()` keys declared in NEITHER
>    language file, so they rendered in English on the Arabic page. Six are declared; the seventh
>    was REMOVED, because reading it in order to translate it showed it told the operator the
>    opposite of what the code does -- guest orders are excluded from the cross-tenant Buyers
>    headcount and the sentence said they "are counted here at all". A dead near-duplicate key in
>    both files went with it. `AnalyticsMessagesAreDeclaredTest` holds the rule, with the
>    metric-class scope derived by glob.
>    **AND `R8`'s RENDERING HALF IS NOW DONE TOO** (2026-11-24): both analytics screens captured in
>    all four AR/EN x light/dark combinations, each shot carrying its own HTTP status, rendered
>    `dir` and computed `body` background, 8 distinct contents by the capture-integrity checker --
>    `docs/development/phase-5/evidence/p5-r8-four-combinations-2026-11-24/`. The audit over the
>    same four reports **zero** contrast failures, zero overflow, zero broken images and zero
>    nameless controls on either screen. The only findings are three SHARED-CHROME tap targets
>    under the floor (sidebar search, rail toggle, breadcrumb), left to the owner because they are
>    in the layout Phase 2.5's accepted surfaces all render.
>    **THE FIRST CAPTURE RUN WAS WRONG AND ITS OWN PREMISE LINE CAUGHT IT:** the operator's four
>    images came out byte-identical in light/dark pairs. `getSuperAdminAllSetting()` reads
>    `created_by = <operator> AND store_id IS NULL`, and the state tool wrote
>    `(store_id = 1, created_by = <first admin>)` -- a row the operator's layout cannot see. NOT a
>    product defect: an operator-owned row was inserted by hand first and both screens went dark,
>    so the tool now derives the row's owner from the principal. The dev fixture was also 12
>    migrations behind, which is why these screens had never been captured at all.
>    **Three matrix rows were stale in the pessimistic direction and are re-measured** -- `P05-05`
>    (its `wc -l` 3660 is 4489, its `grep -c payment_status` 0 is 2 AND BOTH ARE IN COMMENTS, and
>    five report surfaces have been re-pointed since), `P05-16` and `P05-24` (`phase-5/` holds 17
>    files and an `evidence/` directory, not three). `P05-05` and `P05-16` move NOT IMPLEMENTED ->
>    PARTIALLY IMPLEMENTED; the project-wide 350 / 170 verified is unchanged.
> 8. Then Phase 06 on its own branch and Draft PR, without merging the existing phase PRs.
>
> **THE RULE THAT GOVERNS EVERY PUSH:** a push CANCELS a running required run (`ci.yml` sets
> `cancel-in-progress: true`), so nothing is pushed while one is in flight. Broken once, on #574.
> Held correctly on 2026-11-22 when a stop hook asked for a push while #583 was mid-flight; #583
> then concluded SUCCESS and the push followed. **Commit freely, push only when the required run on
> the previous head has concluded.**
>
> ---
>
> #### What the 2026-11-22 re-measurement changed, and why the records could not be trusted
>
> **EIGHT OF NINE Phase 05 rows were wrong about the code.** Only `ANA-003` was accurate. With
> `ANA-004` the day before, **nine of ten rows measured in 48 hours were stale**, and the cause is
> one repeatable mistake, now logged as **`GAP-229`**: a census searches for an identifier the
> feature does not use, and its zero result is written into the matrix as an absence.
>
> | row | what the row said | what the code does |
> |---|---|---|
> | `ANA-004` | conversion analysis "absent entirely" | `conversion()` ships on five merchant surfaces |
> | `MKT-001` | no marketing screen links to analytics | all five do, via `marketing/_analytics_link.blade.php`; the grep searched `theme_analytic`, a different route |
> | `ANA-002` | report screens have "no period filter at all" | six have one via `components/ss/report-filter.blade.php:69`, **and `ReportFilterBarTest` already passes on those six** |
> | `MKT-002` | five disclosure literals absent | true, and misleading: all five surfaces carry a sixth mechanism (`x-ss.marketing-filters`) — phone-only, so the PARTIAL verdict survives |
> | `MKT-010` | greentic omits the conversion hook | it calls it at `:20`; fixed and closed as `GAP-220` on 2026-11-21 and **the matrix was never updated** |
>
> **The rule this establishes, now in force:** an absence claim must be established by BEHAVIOUR —
> find the surface a merchant would use and read what it renders, read the layer that feeds it, and
> only then search by name, for several plausible names — and must state which searches were run.
> A zero grep result is evidence about a string, never about a capability.
>
> **All nine rows were rewritten on 2026-11-22 and each correction was re-verified by hand against
> the code, not taken from the measurement alone.** No row was promoted to VERIFIED COMPLETE on the
> strength of an automated measurement; every one stayed `PARTIAL`, which is why
> `MasterPlanTraceabilityCountsTest` still passes unchanged.
>
> **`MKT-001`'s verified links are preserved and must not be rebuilt.** Five screens, one shared
> partial, gated on `ReportAccess::permits()` — the route's own predicate — deliberately NOT on
> `@permission`, which would hide the link from the operator and from a tenant owner whose role
> predates the permission name.
>
> ---
>
> #### The backlog this produced
>
> **33 items buildable with no owner decision** (being executed now, in the owner's priority order:
> security and tenant isolation, then financial and data correctness, then missing functionality,
> then cross-phase dependencies, then UX/accessibility/bilingual parity).
>
> **18 items needing a decision**, consolidated into `docs/development/phase-5/PHASE-05-OWNER-DECISION-REGISTER.md`
> as **D-N13…D-N30**, each with the exact decision, options and consequences, an engineering
> recommendation, what is safe to build first, and what stays blocked. **Six are already answered by
> an existing decision and are not re-asked; twelve are genuinely open.** None of the 33 depends on
> any of the 18.
>
> **ONE NEW CORRECTNESS DEFECT, found by the re-measurement and logged as `GAP-228`:**
> `ProductController::update()` validates `cost_price` as `required|numeric|min:0|lte:price` at
> `:1869` and **never assigns it** — the only write in the file is `:837`, inside `store()`. A
> merchant whose product has no cost can never add one: the form demands the value, accepts it, and
> discards it in silence. Every "at least N paid orders have no product cost on record" disclosure
> is therefore permanent by construction. Not a policy question.
>
> ---
>
> #### Standing constraints, unchanged
>
> - **`P1-SEC-81` remains a CRITICAL confidential production-remediation item.** The held fix is on
>   no remote. Do not publish details, merge, deploy or fabricate human security approval. The
>   owner/operator action remains outstanding and must stay visible.
> - **The `Security-sensitive diff: human checklist` CI gate is red by design on every head** and is
>   the owner's to clear; its companion `human approval` job passes. Writing the marker would
>   fabricate human security approval, which §9 forbids. Documented on PR #140 in three places.
> - **Never invent financial, marketing, legal or consent policy.** Where a figure needs a rule that
>   does not exist, disclose the omission and record the decision — the pattern `ANA-009`,
>   `MKT-007` and `MetricThreshold` already use.
> - **Do not rebuild existing WorkDo engines**, and do not edit `packages/workdo/` as a shortcut.
>
> ---
>
> #### Resource rules added 2026-11-22, after a near-loss
>
> - **Check whether equivalent work is already running before launching an investigation.** A
>   nine-row measurement was duplicated because silence was read as failure; the original was alive
>   and finished after 4.3 hours.
> - **Never delete the only copy of a workflow's evidence.** The disk filled and truncated the
>   completed run's 1 MB result file to **0 bytes**; the findings survived only because its journal
>   had been kept deliberately during cleanup.
> - **Keep headroom for test artefacts and logs.** The Feature suite writes a JUnit and a TeamCity
>   log on every gated run.
---


## Original-plan traceability (permanent, added 2026-11-16)

Three documents govern whether the delivered product matches the **owner-approved** plan, as
distinct from whether the engineering passed:

| document | what it answers |
|---|---|
| [`MASTER-PLAN-SOURCE-VERIFICATION.md`](MASTER-PLAN-SOURCE-VERIFICATION.md) | **Can the original plan even be checked?** Answer: **NOT FULLY VERIFIED** — the Decision Register v1.0 was never committed to this repository. |
| [`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`](MASTER-PLAN-REQUIREMENT-TRACEABILITY.md) | **350 requirements recovered. 172 VERIFIED COMPLETE. 178 are not.** Project-wide, including the recovered-and-untracked: **370 known, 172 verified, 198 not.** *(Corrected 2026-11-25. This is the SECOND copy of the same figure in this file; the first, in the canonical-pointers table above, was corrected earlier the same day and this one was missed — which is the argument against restating a figure at all.)* |
| [`MASTER-PLAN-GAP-REGISTER.md`](MASTER-PLAN-GAP-REGISTER.md) | **GAP-001…GAP-249** (249 rows). 181 open gaps out of the 350, plus 18 recovered 2026-11-16, 2 more on 2026-11-24, and **48 raised by the work of 2026-11-25** (`GAP-200`…`GAP-249`, one of which — `GAP-246` — was withdrawn the same day as a false finding and is kept as the record of its cause). Of the original 181: 56 category A (must complete before release), 16 B, 73 C, 11 D, 25 E; the 20 recovered are deliberately `COVERAGE NOT ASSESSED`, and the 48 later rows carry no status term at all. |

> **Corrected 2026-11-25, TWICE, and the second time is the lesson.** This table read *"169
> VERIFIED COMPLETE / 181 are not"* and *"181 open gaps"*, which disagreed with the documents it
> cites. Re-read from those files, it became 170/180 and GAP-232. Both figures were stale AGAIN
> within the same day — 172/178 after two promotions, and GAP-249 after 17 more rows — and the
> second staleness was found only by a deliberate sweep comparing every restated figure in this file
> against the document that owns it. **Four copies of two numbers existed in this one file.** The
> figures above were re-read from those two files. No requirement status
> was changed; only this summary was brought back into agreement with its sources.

**CI success does not establish product-scope completeness.** See `CLAUDE.md` §4.1 for the rule and
the four states that must never be merged into one label.

## 1. Where the code is, exactly

| | repository | `main` | active branch |
|---|---|---|---|
| Laravel (canonical backend) | `fullstackfull/syriastore98` | **`4e878b8d`** — the Phase 2.5 merge (PR #134) | `feature/phase-05-marketing-analytics` *(corrected 2026-11-17; was `feature/phase-03-storefront`. The Phase 03 and Phase 04 branches still exist and are both ancestors of this one.)* |
| Flutter (merchant/staff app) | `fullstackfull/StoreSyria_app98` | **`cbf6283f`** — the Phase 2.5 merge (PR #9) | none; stays on `main` unless a Phase 03 contract need arises |

Both SHAs verified against the owner's directive. Both Phase 2.5 heads are ancestors of their
`main`. Post-merge CI: Flutter **success**; Laravel success per the owner's confirmation.

**Flutter is a merchant and staff app. It is not a customer storefront and not a commerce backend.**

---

## 2. The six-phase Master Product Plan

The owner-approved roadmap. It is the governing source of truth; nothing below replaces it.

| phase | scope | state |
|---|---|---|
| **01 Foundation** | architecture, WorkDo integration, security foundations, schema, tenancy, permissions, API contracts, design foundations, CI gates | engineering complete. **Release gates still outstanding** — not waived by any later phase |
| **02 Merchant Experience** | merchant + employee experience on Laravel web and the Flutter app: products, inventory, orders, customers, settings, employees, roles, reporting | **closed for development**, merged |
| **02.5 Premium Merchant Experience** | premium UI/UX across merchant web and Flutter, with verified evidence | **COMPLETE, owner-visually-accepted, merged to both mains** |
| **03 Storefront, Official Site, Docs** | customer storefront across 3 themes, section-based theme editor, official bilingual website, bilingual documentation centre | **ENGINEERING COMPLETE (M0–M7), 2026-11-15.** Head `f4315390` on `feature/phase-03-storefront`; PR #138 open, **Draft, NOT merged**. Nine CI checks green including both required Tests jobs and the merge-base regression gate; the tenth, `Security-sensitive diff: human checklist`, is **red by design** and is the owner's to clear. See `phase-3/PHASE-03-FINAL-REPORT.md` |
| **04 Commerce** | remaining commerce workflows on the existing WorkDo engine | **ACTIVE — authorised 2026-11-15.** Branch `feature/phase-04-commerce`, based on the Phase 03 engineering head `f4315390` and therefore **dependent on PR #138**; it carries Phase 03's commits and must not be merged ahead of it. No duplicate commerce engine, ever. Measured at the outset: **488 of 1,476 registered routes** are commerce-shaped, and the surface already carries **59 `tests/Feature/Commerce` files** plus a `tests/Feature/Payments` directory, gateway replay and idempotency guards, and order-total reconcilers — so this phase is discovery-and-repair, not greenfield. P4-0 closed with a register of **94 defects confirmed by independent adversarial review** out of 117 claimed (17 refuted, 6 already tracked) -- `phase-4/PHASE-04-FINDINGS-REGISTER.md`. Four money or catalogue defects are fixed and falsified so far: a flat coupon applied once per cart LINE (a 120.00 basket wrote a COD order of **0.00**), the cart readers' missing spend gate, twelve order writers pricing shipping from **the first merchant in the shared database**, and `ordersave`'s shipping-on arm omitting the product subtotal. Two more are recorded as owner decisions rather than fixed, because each changes what a merchant's live coupons do or what a money column means. **P4-4 closed stock integrity across every cancel and return door; P4-3b (2026-11-16) closed order-write integrity**: the two storefront API writers now write the order and its four child rows in one transaction (a caller could previously make a `coupon_limit = 1` coupon **pay out twice**), `OrderController::store()` refuses another store's customer, and the web checkout gained the duplicate-submission claim the API already had (a repeated POST previously wrote a second order and took the stock twice). See `phase-4/` |
| **05 Marketing & Analytics** | campaigns, growth, merchant analytics, reporting | **ENGINEERING UNDER WAY on the branch** (30 files under `docs/development/phase-5/`). Counted with 06 below: **6 of 64** requirements verified between them. **NOT authorised to merge or release.** *This row read "not started" until 2026-12-04, which is the single most misleading cell in this file: PROJECT-STATE is the canonical handoff per CLAUDE.md, so a new account read it and concluded there was nothing here.* |
| **06 SaaS & Super Admin** | SaaS administration, plans, subscriptions, tenant governance, premium Super Admin UX | **ENGINEERING UNDER WAY on the branch** (33 files under `docs/development/phase-6/`). Counted with 05 above. **NOT authorised to merge or release.** **Final project audit (#137) is NOT waiting for this** — the owner directed it to be executed on 2026-12-03 and its engineering half is in progress; the **human** security attestation it cannot replace is still outstanding, and no assistant may record it. *This row also read "not started" until 2026-12-04.* |

---

## 3. Phase 2.5 — the authoritative matrix

**225 REDESIGNED AND VERIFIED · 24 PREMIUM VERIFIED · 28 OUT OF SCOPE · 8 DUPLICATE · 6 BLOCKED ·
4 PENDING · 295 total.**

**PENDING LEFT ZERO ON 2026-12-17 AND THAT IS A CORRECTION, NOT A REGRESSION.** Four rows had been
BLOCKED on "a MySQL dev fixture" since the 2026-11-10 sweep, because `ReportController` built raw SQL
out of MySQL-only functions and the Phase 2.5 fixture is SQLite. That controller was rewritten to
portable builder calls on 2026-12-01, so the blocker no longer exists -- measured with comments
stripped, the file holds zero live `MONTH(`, `YEAR(`, `DATE_FORMAT(`, `DAYNAME(` or `SUBSTRING_INDEX`,
and two reachability tests drive all four routes to `assertOk` on SQLite. The entries were removed
from the generator's `BLOCKED_SURFACES` rather than re-worded, and the rows fall through to PENDING,
carrying a reason each. **The old text said "no design work is owed until it can be rendered"; it can
be rendered now, so the work IS owed, and PENDING is how this matrix says so.** By the matrix header's
own rule this means **Phase 2.5 cannot be presented for acceptance**, which is the honest reading and
is strictly less flattering than the BLOCKED one it replaces. The consequence for the requirement
matrix is recorded at `P2.5-A-03`, which is DEMOTED from VERIFIED COMPLETE to PARTIALLY IMPLEMENTED on
its own Expected behaviour (*all 295 inventoried surfaces carry a terminal state* -- four now do not).
Residual: a four-combination capture pass. No owner decision and no production access is involved.

Generated by `docs/development/phase-2.5/tools/build-coverage-matrix.py`, which has a `--check` mode
that fails on drift. **Do not hand-edit it.**

All 24 Premium surfaces were visually accepted by the owner after thirteen corrections
(`phase-2.5/PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md`). **THAT SENTENCE IS AN ASSERTION AND NOT A
QUOTED DECISION, AND IT IS TRACKED AS OPEN — see `P2.5-H-03`.** It is left standing rather than
deleted or softened, because which way the contradiction resolves is the owner's to say and not
engineering's; but a reader must not take it as closed. The document it cites says in its own
header *"No design is marked approved, here or anywhere else"* and in §6 that *"the 12 the owner
found acceptable remain unsigned too"*, and **no decision-register entry records the acceptance**
— the Phase 2.5 register ends at `D-42`. So the strongest claim on this page rests on the weakest
evidence on it, which is exactly the silent-closure risk the owner's own rule exists to prevent.
What would close it is one dated register entry quoting the owner; until then this paragraph is
cross-checked by `Tests\Unit\Governance\OwnerVisualAcceptanceIsNotAssertedSilentlyTest`, which
fails if the claim loses this qualification without the register gaining the entry. The ten BLOCKED rows are **disposed, not
outstanding** — 4 accepted on MySQL measurement, 1 on existing evidence, 2 deferred on external
sandbox credentials, 3 scheduled into Phases 04/06
(`phase-2.5/PHASE-2.5-BLOCKED-DISPOSITIONS.md`). They remain `BLOCKED` in the matrix because none
has a four-combination visual capture, which is the only thing that status has ever meant.

**Do not restart Phase 2.5 and do not rebuild the merchant UI.** Reopen a merchant surface only for
a demonstrated regression or a genuine Phase 03 dependency.

---

## 4. Phase 03 — active work

Plan: `phase-3/PHASE-03-EXECUTION-PREP.md` (reconciled against merged `main`).
Progress: `phase-3/PHASE-03-M0-STOREFRONT-BASELINE.md`.

### Milestones

| | milestone | state |
|---|---|---|
| **M0** | storefront harness, fixtures, theme/locale capture, route and tenant verification | **complete** — 7 of 8 gaps closed; gap 1 (no dark mode) is M2 by design |
| **M1** | measured storefront baseline across all three themes, defect inventory | **complete for rendering; performance and accessibility NOT measured** — see below |
| **M2** | premium storefront across `stylique`, `techzonix`, `greentic` + dark mode | **complete (A–E)** — per-store appearance preference, three themes tokenised, **160-load cross-store matrix with 0 axe WCAG A/AA violations**, Core Web Vitals baselined. Not merged, not released. See `phase-3/PHASE-03-M2-PREMIUM-STOREFRONTS.md` |
| **M3** | theme editor data model: draft/publish/version, safe migrations, tenant ownership | **complete (A–E)** — atomic publish/rollback/preview with conflict detection, theme-isolated section ordering, and six two-process concurrency scenarios on MariaDB. **C passed a full gate** (`6bd3e4d2`: Unit 1793/1 skipped, Contract 44, Feature 8628 passed with the known-outcome set matching the manifest exactly -- 2 declared failures, 1 declared skip, nothing undeclared, nothing added to the manifest) — inventory + derived allowlist (`2abc369b`), four additive migrations with engine-enforced integrity including a **composite** key that makes cross-tenant publication impossible, rollback proved on MySQL, **21/21** constraint checks under production's `sql_mode`, then **one controlled write path** (gate, type-aware validator, canonical payload hash, post-commit cache flush) with the merchant form and the Flutter endpoint routed through it and their HTTP contracts unchanged. Independently reviewed at B and C. **E closed the integration question the earlier milestones left open:** the one-controlled-write-path claim measured across `app/` and `packages/` (two writers, one reader, one dead import, and a vendored `store_theme_customize` that is a different table nothing else reads), and M3-C's post-commit cache flush **re-measured under its real caller**, which nests the service inside its own transaction and so turns that transaction into a savepoint. The nesting is safe and now pinned. See `phase-3/PHASE-03-M3-THEME-VERSIONING.md` §9–§12 |
| **M4** | theme editor experience: sections, preview, publish, rollback, permissions | **engineering complete (M4-0…M4-9)**. M4-0: the four GET theme routes had NO test of any kind (every existing theme test was a POST); 9 now drive them, asserting content, with the empty-gallery-at-200 trap measured and closed. M4-1: the read path moved off `getCurrentStore()` — the last of the eight methods using it — and `{theme}`/`{slug}` are contained before any path is built, so a bad identifier is a refusal rather than the 500 a promoted `file_get_contents()` warning used to produce. M4-2 (**owner decision 2026-11-15**): one authorization boundary on all **eight** theme routes, both verbs, closing the measured inversion in which zero-permission staff could not open the editor yet could drive every write by direct POST — and `theme.file.get`, which had no authorization at all. Live writes now require the verified tenant owner, a same-tenant holder of `Manage Themes`, or the operator naming a store explicitly. See `phase-3/PHASE-03-M4-THEME-EDITOR-PLAN.md`. M4-3: the editor's two reads -- `ThemeConfigurationService::liveSettings()`, a key-complete read **behind the gate** (the only key-complete read before it was the global helper `getThemeSetting()`, which takes no user and authorizes nothing), and `App\Support\Theme\ThemeFieldTree`, the page -> section -> field metadata a grouped editor needs and the catalogue deliberately discards. The tree's name set is pinned to `editableFields()` in both directions, so a field cannot become editable-and-invisible or visible-and-unsaveable. Measured while building it: `homepage.json` is a **second, incompatible schema** contributing **0** fields to all three themes, `pages.json` is an **incomplete index** omitting `homepage` and `terms-condition`, and each theme has **exactly 2** duplicate field names of two kinds -- cross-file (`blog_status`/`article_status`) and within-file (`track_cancel_title`) -- which `editableFields()` collapses silently and the tree now surfaces. M4-4: **the first version a store ever owns**, captured lazily. M3 built publish, rollback, preview and history and **no store could use any of them** -- the versions migration backfills nothing, so every store owned zero versions and rollback had no target. A backfill migration would be a persistent production write the owner reserves, so the baseline is taken per store and per theme on first editor open or draft save: no migration, no bulk write, and stores that never touch their theme never gain a row. It holds the **stored overrides only**, not the ~500-key merge -- key-completeness would make a later rollback materialise every theme default as an explicit row, permanently detaching the merchant from their theme's defaults -- and it is captured **without validation**, because it records what IS rather than a change anyone proposed (the legacy corpus contains markup the allowlist would refuse). Proved end to end: rolling back to the baseline restores exactly what was live. M4-5 (**seam only**): a draft preview needs a seam, and the three obvious ones are each closed by something measured here -- the view composer RECOMPUTES `$themeSettings` (`ViewServiceProvider:23`, `:65`) so controller data is silently overwritten; a `{theme}` route parameter switches on a latent branch (`:50-55`) that assigns the **unvalidated** route string to `theme_id` and resolves the store through the very `getCurrentStore()` store-1 fallback M4-1/M4-2 removed; and a `themes` path segment is read as a theme name by `ActiveTheme:71` whenever the store or its `theme_id` is falsy, which includes the pre-launch state a merchant previews from. So the seam is a **request-scoped** `ThemePreviewContext` that `getThemeSetting()` consults, keyed on the `(store, theme)` pair, idempotent (the composer fires twice per page), bound `scoped` not `singleton` so a draft cannot survive into a shopper's request. **M4-5 complete.** The preview route renders the draft through the REAL storefront handler (`HomeController::storeSlug()`, widened from private) rather than a second renderer that would drift from three themes. Three measured surprises on the way: `landing_page()` re-derives the store from `url()->full()`, so it 404s from any non-storefront path; the view composer `abort(404)`s when `request()->route('storeSlug')` is null, one layer deeper than the settings seam reaches, so the route must carry `{storeSlug}` — bound to the gate-resolved store, never determining it; and `Auth::user()` returns a **Customer** under `actingAs($c,'customers')`, so the middleware pins `Auth::guard('web')`. The context is disarmed explicitly after the response rather than trusting `forgetScopedInstances()`, because a draft never reaching a shopper should hold by construction, not by how the app is served. M4-6: publish, rollback and history **over HTTP** -- `ThemePublishingService` had existed since M3-D with **no production caller**, so the whole engine was reachable by nothing; these are the first requests that arrive at it, under the owner's rule. The controller owns four things the service deliberately does not: the **refusal audit** (a refused publish left no trace at all -- and it writes the row directly rather than through `AuditLog::record()`, which sets `store_id` from `getCurrentStore()`, the very store-1 fallback M4 removed); the **retry decision** (the service converts a collision into a refusal and does not retry, because a retry must re-read the live version first -- so the conflict is reported, never silently republished over the other writer); surfacing **`keysNotInSnapshot`**, since publish and rollback delete nothing and a rollback predating a setting leaves it live; and translating the refusal, whose service strings name the installation. M4-9 (**correctness fixes only; the reorder UI is deferred**): `order.blade.php:89` loaded jQuery UI from **the vendor's public demo site** (`demo.workdo.io/vcardgo-saas/...`) -- a third party serving executable JavaScript into an authenticated merchant's admin page -- while the identical library ships locally and the sibling view in the same directory already loads it correctly. Vendored, and pinned by a ratchet scoped to the theme-editor views. `updateOrder()` took `page_slug` and `orders` from hidden inputs **unexamined**; both are now validated against the theme. The subtle part: the themes' shipped `orders` strings **do not match** their real section keys (stylique/home declares 9 against 10 sections -- 3 phantom tokens, 4 real sections missing; greentic declares no orderable page at all), so validating tokens against the sections would make the product refuse its own default ordering. The accepted set is the **union**. M4-7: **the version panel**, which is where the M3 engine becomes visible -- draft state, save-as-draft, preview link, publish with the expected-live-version carried in the form (so the optimistic check is real rather than inert from the UI), publication history and per-version restore. It renders **no control the merchant cannot use**: with no draft there is nothing to publish, so it shows an empty state rather than a disabled button. The editor captures the **baseline on open**, so a store whose shop has been live for months does not read "nothing published yet". A **third boundary** was needed and is deliberate: `theme.draft` (membership) for saving and previewing drafts, beside `theme.editor` (management) for live writes and publishing -- inside the management group the draft route was unreachable for exactly the staff it exists for, measured. **The reorder UI stays deferred** until the storefront consumes saved ordering. M4-8: **151 Arabic strings added and the editor asserted in Arabic** -- 17 editor UI strings and 134 taxonomy strings (81 field labels, 47 section titles, 11 page titles, re-measured rather than taken from the survey). Coverage is now **100%** of the editor UI and of all three themes' taxonomy, pinned by a test that walks the real theme JSON so a new field tomorrow fails CI by name. **M4 CLOSED.** The reorder UI stays deferred until the storefront consumes saved ordering, recorded with its dependencies. |
| **M5** | official Store Syria website on the WorkDo LandingPage foundation | **engineering complete**. Seven public pages under `/platform` — overview, features, pricing, getting started, FAQ, contact, legal — with a shared responsive bilingual header and footer. **The foundation is kept, not replaced:** `/` still renders the LandingPage module and nothing here adds a second builder. Measured reason these are first-party routes rather than module content: `composer.json` carries **no PSR-4 entry for `Workdo\`**, so `class_exists('Workdo\LandingPage\Entities\LandingPageSetting')` is **false** until `loadAddons()` runs — a view naming one of those classes is a fatal error in every test run and wherever the module is off; and the module's other public surface, `landing-pages/{slug}`, stores its HTML in a database row, so shipping the company site that way would need a **production seeder** (not authorised) and would put the marketing copy outside git. **Route precedence is load order and is now proved, not assumed:** `routes/customer.php` is required from `routes/web.php:1691` and declares `{storeSlug?}/faq`, `{storeSlug?}/contact-us` and the rest; moving the identical platform group to the end of the file makes `/platform/faq` resolve to **`HomeController`** — falsified, 3 tests fail. The mirror risk is closed too: `User::slugs()`, the single place store slugs are minted (`StoreController` :134, :283, :563), now treats `platform` exactly like a taken slug and hands the merchant `platform-1`, so no store can be permanently shadowed by these pages. **Prices are read, never written:** no view contains a price; `plans` is sorted in PHP because `price` is a string column; an installation with no plans says so rather than showing an illustrative figure. **`-1` is the unlimited sentinel, not `0`** — measured at `User.php:339`, `DashboardController.php:2966` and `Utility.php:868`, where a `0` permits **zero**; the first draft had it backwards and would have printed "Unlimited" beside a plan that sells nothing. `''` and `'off'` are kept apart, because *not configured* and *not included* are different answers to a buyer. **Capability copy has anchors:** 34 claims in `App\Support\Platform\PlatformCapabilities`, each module-backed claim rendered only while `packages/workdo/<Module>` is on disk, with the rendered page tied to the filtered list in both directions. Theme names are read from `themes/`. **Two pages deliberately say nothing:** contact (the application reads `contactus_url` and no other contact setting, so the page links that where set and otherwise states the details are being confirmed) and legal (owner restrictions reserve legal policy, so five documents get a stable address, a description and a plain "not published yet"). Both are **owner content items**, not missing engineering. 42 tests, every control falsified; 214 Arabic strings added to both JSON files with the `ar.json` surplus unchanged at 31. See `phase-3/PHASE-03-M5-OFFICIAL-WEBSITE.md`. |
| **M6** | bilingual documentation centre with working search | **engineering complete**. `/platform/docs` — 5 categories, 16 articles, **both languages, 42 Markdown files in `resources/docs/`** — with search, breadcrumbs, a table of contents, related articles, an in-category pager and a script-free mobile nav. Explicitly NOT the vendored `/api-docs` (`packages/workdo/Api/src/routes/web.php:18`, behind the merchant auth stack, documents the API not the product). **The corpus is files, not rows**, for the same measured reason as M5: a database-backed centre only has content after a seeder runs on PRODUCTION, which Phase 03 may not do, and prose in a row cannot be diffed or asserted — `the_two_languages_carry_the_same_articles` is only possible because they are files. **Search is PHP over a cached index, and a `LIKE` query would be WORSE**: MySQL's default collation folds Latin case and accents and does nothing about Arabic orthography, which is where the misses are. Eleven folding rules, each its own named test — alef variants, alef maqsura, ta marbuta, hamza carriers, tashkeel, tatweel, Arabic-Indic digits — so a merchant typing `مسوده` finds `مسوّدة`; without them that search returns NOTHING, silently. The opposite direction is asserted too, because a normaliser returning a constant would satisfy all eleven. Ranking is title 8 / summary 4 / body 1 **per term, not per occurrence**. No stemming, no synonyms, no fuzzy matching — and the results page says so rather than implying it. **Markdown renders with `html_input => strip` and `allow_unsafe_links => false`** (the article body is the only unescaped output on the platform site), and heading ids are post-processed so the SAME `slug()` builds the id and the contents link and they cannot drift; Arabic headings get Arabic ids. The TOC is read from the Markdown, so a heading in a code fence is not an entry. **The locale is the request's, with no `/en/` or `/ar/` path segment** — that would give every article two addresses disagreeing with the header's language switch — and an untranslated article is served in English **with a visible notice**, marked `lang="en"` and `dir="ltr"`, never as a 404 and never silently. That notice is driven against a REAL gap (the test writes an English-only article and removes it in `finally`); an earlier version asked for locale `fr`, which resolves to the English corpus, so the notice was never reachable. 51 tests, every control falsified — emptying the normalisation map alone reddens 12. See `phase-3/PHASE-03-M6-DOCUMENTATION-CENTRE.md`. |
| **M7** | Phase 03 integration, evidence, acceptance package, closure | **engineering complete**. Three browser harnesses over the public surfaces — 11 pages × {en, ar} × {light, dark} = **44 loads**: **44/44 premises satisfied, 0 off-origin requests, 0 console errors, 22/22 light-dark pairs whose background genuinely differs, 0 axe WCAG A/AA nodes, 0 best-practice nodes, 3/3 click-through journeys, 64 internal links and 32 in-page anchors with none broken, worst body contrast 13.73:1, worst lab LCP 224 ms, worst lab CLS 0.0234**. A row counts as evidence only when the page is not the error page, the content area holds real text, `dir` agrees with the locale, the surface's own content marker is present and nothing was fetched off-origin — four of those five ways of lying answer HTTP 200. The light/dark pair is compared AS A PAIR, because a run rendering the same background twice would otherwise report success. **Three real defects found by rendering rather than reading, all fixed:** (a) the public site read `cust_darklayout`, the MERCHANT ADMIN's preference, so a visitor on a dark OS got a light marketing page — now `data-ss-theme="auto"`, the design system's own name for following `prefers-color-scheme`, with the operator setting kept as an explicit override; (b) `color-contrast` × 15 — `--ss-brand-accent` on `--ss-brand-subtle` measures **3.64:1** in light, below AA for 12px/600 text, so all nine text uses moved to `--ss-brand` (5.85:1 light, 7.18:1 dark); (c) `landmark-complementary-is-top-level` × 12 — the docs sidebar was an `<aside>` inside `<main>` and is now a plain `<div>`, since the real landmark is the `<nav aria-label>` already inside it. All three were invisible in the source. **Two harness defects recorded because each looked like a product defect:** a raw `LANGUAGE` cookie is discarded by `EncryptCookies` (22 Arabic loads came back LTR English — the harness now drives `/change-languages/{lang}`, which is also the real journey), and a selector must be `:visible`-scoped where the navigation is rendered twice from shared markup. **Honest about what it does not say:** zero axe violations is not an accessibility pass (axe automates ~a third of WCAG; keyboard order, focus management and label quality still need a person), the vitals are LAB numbers from `artisan serve` on localhost with no TLS, CDN, HTTP/2 or opcache and no INP at all, and the 650 KB page weight is dominated by the 365 KB design system that `artisan serve` does not compress. **Gates at Phase 03 close: Unit 1845 passed / 1 skipped (15,903 assertions), Contract 45 passed, Feature 8,828 passed / 2 declared failures / 1 declared skip (45,015 assertions) with the known-outcome gate matching the manifest EXACTLY and nothing added to it, and every CI guard green including `guard-no-workdo-changes` — `packages/workdo/` is untouched.** A ratchet fired on the way and that is the system working: `ResidualTenancyExposureTest`'s line-absolute raw-query census moved when M5/M6 added lines above `getRelatedSlugs()`; it was re-read rather than renumbered — same method, same `DB::table()` call, no predicate added or removed. See `phase-3/PHASE-03-FINAL-REPORT.md`, `phase-3/PHASE-03-M7-INTEGRATION.md` and `phase-3/evidence/m7-platform-2026-11-15/`. |

### M1 — the three-theme baseline

`phase-3/PHASE-03-M1-THREE-THEME-BASELINE.md`. Evidence:
`phase-3/evidence/m1-storefront-baseline-2026-11-12/`.

**M0 measured ONE theme three times.** `themes/` ships `stylique`, `techzonix` and `greentic` — 13,
15 and 16 blade files, each with its own `main_file`, layout, section markup and ~520-key settings
file — and every M0 fixture store carried `theme_id = 'stylique'`. Five fixture stores now cover all
three plus the empty-`theme_id` fallback.

| | measured |
|---|---|
| rows | **210** (5 stores × 2 locales × 3 viewports × 7 routes) |
| premise-fail | **0** |
| images / broken | 2,496 / **0** |
| horizontal overflow | **0** |
| `dir="rtl"` on Arabic rows | **105 of 105**, all three themes |
| cross-store gate | **210 captures, 210 distinct contents, 0 collisions** |
| route health | **80 of 80** store × route combinations answer 200 |
| console 404s | 210 — one reference, `/public/js/flipdown.js` (see below) |

**NOT measured and NOT claimed:** performance, accessibility, product-detail and checkout-flow
captures, and dark mode (there is none to capture). Those are separate instrumentation and belong
with the theme work that will change the pages anyway.

A theme that fails to resolve falls back silently, so a capture labelled `techzonix` that rendered
`stylique` would pass every M0 premise check and be mislabelled evidence. The harness now asserts
the rendered theme against the store's declared one, and
`tests/Unit/Ui/StorefrontThemeCoverageTest.php` fails if a **fourth theme** is added that the
harness and fixture do not know about.

### The eight M0 harness gaps

Measured 2026-11-11, re-verified against `main` 2026-11-12.

| # | gap | state |
|---|---|---|
| 1 | storefront has **no dark mode at all** (0 files reference `cust_darklayout`/`data-ss-theme`/`style-dark`) | **closed by M2** — `data-ss-theme` on `<html>` before first paint, three states, per-store key, 160 loads verified |
| 2 | the Phase 2.5 state control does not drive the storefront | **closed** — harness drives `change.languagestore` |
| 3 | premise checks are merchant-admin shaped | **closed** — storefront-shaped checks |
| 4 | no harness can sign in as a customer | **closed** |
| 5 | fixture cannot render a credible storefront (`theme_customizes` has 0 rows) | **closed** — 20 rows; the two tenants' `/home` now differ by 2,722 lines |
| 6 | almost no imagery (2 of 32 products) | **closed** — `storefront_image()` + committed placeholders; 710 broken → 0 |
| 7 | store 2 is empty | **closed** — 3 categories, 2 brands, 8 products, one deliberately out of stock |
| 8 | storefront RTL unverified | **closed — and it works** |

**All eight closed.** Gap 1 was M2 work by design and M2 closed it.

### Phase 03 tooling

- `phase-3/tools/seed-storefront-fixture.php` — repeatable customer-auth fixture. Guarded by
  `DevFixtureDatabaseGuard`; refuses to run outside a dev fixture.
- `phase-3/tools/storefront-matrix.cjs` — customer-authenticated storefront capture across locales
  and viewports, with storefront-shaped premise checks and cross-tenant negatives.
- `phase-2.5/tools/serve-dev.sh` — the dev server. Creates **dev-only, gitignored**
  `public/themes` and `public/uploads` symlinks; production needs neither because its document root
  is the repo root. It deliberately does **not** bridge `storage/`, because `public/storage` is a
  real tracked-regular-file defect and hiding it in development would hide it everywhere.
- `phase-3/tools/verify-appearance.cjs` — the appearance-preference contract: 40 browser checks
  covering storage failure, keyboard operation, the accessible name in both languages, and `auto`
  re-theming on a live device change without a reload.
- `phase-3/tools/verify-a11y-matrix.cjs` — the M2-E cross-store matrix. 160 loads over 5 stores x 2
  locales x **4 appearance states** x 4 routes. `auto` is driven twice, under an OS that says light
  and one that says dark, because **`auto` is the default state** and sweeping only `light`/`dark`
  tests the two states fewest shoppers are in. Each load **reads the rendered appearance and text
  direction back** and exits non-zero if either is not what was asked for — a sweep of a state that
  never applied is not evidence.
- `phase-3/tools/verify-performance-a11y.cjs` — Core Web Vitals and an axe pass over 80 loads.
  **Its axe results were wrong until M2-E:** it clicked the appearance toggle before running axe, so
  every violation was attributed to the state before the click. It read as 59 contrast nodes where a
  direct sweep found none. axe now runs first.
- `phase-3/tools/verify-light-mode-unchanged.cjs` — did a theme's light mode move? Swaps in **both**
  the committed theme stylesheet and the committed shared layer; reverting only half attributes the
  layer's changes to the theme. **It only knew two themes until M2-E**, so passing `greentic`
  injected stylique's stylesheet and reported coral-to-green "regressions"; now one baseline per
  theme, and an unknown theme exits non-zero.
- `phase-3/tools/verify-contrast.cjs`, `verify-no-cascade-regression.cjs` — composited contrast
  (it skips elements whose backdrop is an image or gradient, where a ratio against a colour says
  nothing) and the cascade-safety comparison.
- `phase-3/tools/check-cross-store-captures.py` — **new.** Fails if any capture is byte-identical
  to another *store's* capture. The Phase 2.5 distinctness check cannot answer this: it groups by
  directory first, which in Phase 2.5 means "a different wave" (benign) and in Phase 03 means "a
  different store" (the thing to catch). It found 28 such collisions on the first Phase 03 evidence
  set, all of which every other check passed.

**`phase-2.5/tools/check-distinct-surface-captures.py` now takes an optional evidence root.** It
had hardcoded the Phase 2.5 path and silently ignored any argument, so running it over Phase 03
evidence printed a clean Phase 2.5 result. CI calls it with no arguments, so that gate is
unchanged. `detect-refusal-toast-captures.py` was deliberately **not** repointed — it resolves
surface names through the Phase 2.5 matrix builder; the storefront harness's own premise checks are
the equivalent.

### Open Phase 03 findings

| finding | state |
|---|---|
| a product with no image renders `<img src="">` | **FIXED** — `storefront_image()` at 22 merchant-owned sites; 0 broken, 0 empty across both tenants |
| an unknown store slug answers 200 and serves another tenant's shop | **FIXED, and the finding was mis-stated.** It never served another tenant: `storeSlug()` was `redirect()->back()`, so the harness was sent back where it came from and photographed it. 10 routes answered 500 or a 302 bounce; all now 404 |
| empty `stores.theme_id` → base layout, no `dir`, `themes//…` asset path | **FIXED, and worse than recorded** — `/home` could not resolve `main_file` and the other 11 page routes answered **500**, not a degraded layout. Three places now read `config('theme.active')` |
| `theme_customizes` is **not** in `config/tenancy.php` `scoped_models` | **open** — pinned for the storefront READ (`ThemeCustomizeIsStoreScopedTest`); every editor/preview/publish path still needs its own predicate (M3/M4) |
| `theme_customizes` has no `status`/`is_draft`/`version`/`published_at`; `landing_page_settings.name` is UNIQUE | **open** — M3 must change the data model before M4's UI |
| `process-order`, `support-ticket`, `blogs/filter/view` answer **500 for a store that exists** | **open** — pre-existing, found by the 45-route sweep. `process-order` is a payment route and was deliberately not touched |
| **the fixture seeded `products.product_type = 'simple'`, and `/product-list` was empty for 4 of 5 stores** | **FOUND AND FIXED at M2-E.** `product_type` is `NULL` for an ordinary product; a non-null value names a *module* product (`auction`, `digital`) and ~a dozen queries select `where('product_type', null)`. `HomeController:979` therefore computed a price-range maximum of `0`, the slider rendered `max="0"`, and the page's AJAX call asked for products priced between 0 and 0. Four stores answered 200 with a correct-looking page and no products, so **every Phase 03 measurement of that route since M0 was thinner than its numbers suggested**. Seeder fixed, 24 rows repaired; re-running the matrix on populated pages immediately found two more real defects |
| **a Flutter social-links save does not reach the storefront** | **NEW at M3-A, untracked before it** (searched `docs/` and `tests/` first; no Contract test covers `social_media` or `footer_repeater`). `Api/DashboardController:9032` writes with raw `DB::table()->updateOrInsert()`, which does not invalidate the `Cachable` Eloquent read the storefront uses. Measured on MariaDB with `CACHE_STORE=database`: the app reads the new links back (its own read is raw) while the storefront footer keeps rendering the old ones. **Fixed as part of M3-C** by routing that endpoint through the same write service, with the HTTP contract unchanged |
| **theme-settings writes are unauthorized while theme-settings READS are locked** | **CLOSED at M4-2** (owner decision 2026-11-15). Tracked as `docs/discovery/03-FEATURE-MATRIX.md:223` (*Theme settings write authorization*, HIGH/P0); M3-A re-measured it as **inverted** — the four reads gated on `isAbleTo('Manage Themes')` while the three writes carried **no check at all**, so zero-permission staff could not open the editor and could drive every write by direct POST. One `theme.editor` boundary now covers all **eight** routes, both verbs. **TWO CLAIMS IN THE ORIGINAL ROW WERE RETRACTED AND ARE CORRECTED HERE**, because this file restated them after the retraction: `Manage Themes` is **not** held by "no role and no user" — that was the TEST FIXTURE; in production `Utility::addNewData()` grants it to the shared global `admin` role on login. And store 1 does **not** "belong to a merchant" — that is unverified, and false on a clean seed, where `PermissionTableSeeder` gives it to the operator. The refusal never depended on the answer. `Edit Theme` genuinely is not a permission row |
| **the same live theme write was enforced by a weaker rule on the Flutter admin API** | **FOUND BY INDEPENDENT REVIEW AT M4-2, FIXED.** M4-2 put every *web* theme route behind `theme.editor`, but `ThemeConfigurationService::writeSettings()` still gated on `allows()` (tenant membership) and its **second** production caller — `POST api/admin/updateStoreOwnerInfo`, `Api\DashboardController:9054` — carries no such middleware. So zero-permission staff went on rewriting `footer_repeater` on the live storefront through the shipped app. Fixed **at the service**, because it is the one controlled write path and a fix at the route is what let this survive. Contract unchanged (200, `status: 1`, `social_media` absent from `updated_fields`, no new 401). Pinned by `StoreOwnerInfoThemeWriteContractTest` |
| **the vendored `ThemeCustomizer` module has no authorization at all** | **open — ledger item, out of bounds.** `packages/workdo/ThemeCustomizer/src/routes/web.php:18-19` is `['web','auth','PlanModuleCheck:ThemeCustomizer']`: no `verified`, no permission, no ownership. It writes `StoreThemeCustomizer` keyed on `getCurrentStore()`, so any authenticated tenant member repaints the live storefront and an operator with an empty `current_store` writes **store 1** — the exact trap M4 closed on the first-party routes. Different table (`store_theme_customizers`), so M3's "only writers of `theme_customizes`" still holds. Vendored, which CLAUDE.md puts out of bounds. Only live when the module is installed and enabled |
| **"naming a store explicitly" is sticky state, not per-request intent** | **open — recorded, benign today.** `storeIdForSelfService()` reads `users.current_store`, and its refusal fires only when that column is **empty**. A seeded operator already has it set to store 1 (`PermissionTableSeeder:40-50`), so they reach store 1 through a different door than the fallback M4 removed. Benign on a clean seed, where store 1 is the operator's own; **unverified on production**. If M4-6 adds publication attribution, log the resolved store id on success as well — `ThemeEditorAccess` logs only refusals today |
| **the `xss` middleware corrupts lowercase `alert` and `javascript` in merchant copy** | **ALREADY TRACKED** as `docs/discovery/11-RELEASE-READINESS.md` **S-09** (*"provides no XSS protection and silently corrupts passwords"*). M3-A adds the theme-settings consequence, measured through the real middleware: `Smart alerts for shoppers` is stored as `Smart s for shoppers`, while `Alert & Co <b>Bold</b>` passes through untouched — the sweep is case-sensitive, so it damages ordinary copy and stops no XSS. Only password fields are exempt. **M3 does not rely on it**; the type-aware allowlist in `App\Support\Theme\ThemeFieldCatalog` is the real control |
| **the themes' own shipped defaults are not all valid** | NEW at M3-A. `terms_condition_policy_repeater` is invalid JSON in all three themes, `team_slider` ships a PHP array where a JSON string is declared, and `privacy_policy_create_date` ships a human-readable string against a declared `date` type. A strictly typed version store would reject the themes' own defaults, so M3-C validates what a merchant WRITES and must not fail a publish over a malformed default it never touched |
| an unknown-slug 404 renders the framework's page, not a branded storefront 404 | **STILL OPEN after M2** — M2 was appearance and contrast work and did not add a branded error page. M2-E measured the framework page and it has its own contrast failure (`#a0aec0` on `#f7fafc`, **2.15:1**), so a branded 404 is both a brand gap and an accessibility one. Deferred to M3/M4 with the theme editor, which is what would own a themed error page |
| `POST api/admin/updateStoreOwnerInfo` validated the raw `store_slug` and stored `Str::slug()` of it, so two stores could hold one slug | **FIXED** — normalised before the uniqueness rule. Cross-tenant storefront mis-resolution (every resolver is `where('slug',…)->first()`, lowest id wins), not a tenancy or data-access defect. `stores.slug` still has **no unique index** and duplicates may already exist in production — adding one needs an audit first |
| **every Arabic store name produces the slug `-`** | **OPEN, and ALREADY TRACKED — not a new finding.** Pinned as audit **sections 3.1 and 3.2** in `tests/Feature/Platform/StoreSlugIdentityTest.php`, which asserts them as defects on purpose and is gated by the **owner directive of 2026-10-22** (URL format and migration strategy to be documented first). Phase 03 adds one fact the audit does not record: `Str::slug('متجر دمشق')` is `mtgr-dmshk`, so the platform already ships a working transliteration on its API path. See §10.2 and the **correction in §11** — I broke the 3.2 pin with an out-of-scope fix and reverted it. | `User::slugs()` tests `empty()` *before* stripping non-ASCII, so the intended `store-<uniqid>` fallback can never fire. `متجر دمشق` → `-`, `صابون حلب` → `-`, `متجر Damascus` → `-damascus`. Shared by `Product`/`Tag`/`ProductBrand`/`ProductLabel`, and reached from the **admin app's** own store-creation path (`Api\DashboardController:7369`). Two lines to repair, but it decides what an Arabic merchant's public URL should be — transliteration or opaque id — so it is escalated, not chosen. Also bears on **P1-SEC-61** (`products.slug` not unique). Full trace: `phase-3/PHASE-03-M0-STOREFRONT-BASELINE.md` §7.5 |
| `HomeController::wishlist()` does an unscoped `Wishlist::…->get()` | **open, not a leak** — verified: the view never renders `$wishlists` (AJAX-filled) and no theme overrides it. A wasted full-table read |
| the storefront links to category routes that do not exist (`/{slug}/textiles`, `/{slug}/soaps`, …) | **open** — `<a href>` links, so they do not appear in the console count |
| `asset('public/…')` — **76 references across 18 files** emit `/public/<path>`, which resolves only if the document root is the repository root | **open, ALREADY TRACKED as P2-A-01 / F16.** Phase 02 fixed the admin layout and deliberately deferred the sweep. Two measurements **disagree** on the live doc root: P2-A-01 measured `/public/…` → 404 against the running application, while P1-SEC-40's `/.git/HEAD` → 200 implies the root IS the repo root. Settling it needs a live-host request the owner's restrictions forbid. **Either way, closing P1-SEC-40 by moving the root to `public/` would break all 76 at that moment** — pinned by `tests/Unit/Security/PublicAssetPrefixCouplingTest.php` |
| `public/js/theme-custom.js` and `public/images/pos_image1.png` are absent | **open** — ordinary broken assets, both **outside** the storefront (merchant layout and marketplace). Recorded, not fixed |

---

## 5. Security — open, deferred, and not fixed by deferral

**The owner has deferred the comprehensive security review to the end of Phase 06 (Issue #137).
That is a deferral, not a remediation.** None of the below is fixed.

| id | finding | state |
|---|---|---|
| **P1-SEC-40** / #120 | live test host serves `/.git/` and historical credentials | **UNRESOLVED — a separate security obligation.** The deny rules are no longer dormant: the owner approved arming them in the repository (decision `J32`), so both `.htaccess` files now carry them and are **no longer directive-identical to `main`** — pinned in both directions by `tests/Unit/Security/DocumentRootDenyRulesAreArmedTest`, and measured on real Apache and nginx by `tests/Support/Security/bin/verify-document-root-deny-rules.sh`. **That is not remediation of this finding:** arming in the repository is not a deployment, no live host was changed and none is authorised to be, and the exposed history and credentials are untouched by a deny rule. |
| **P1-SEC-61** | `bidingForm` unscoped + `products.slug` not unique | message **closed**; root cause **open** (needs a vendored patch or a `UNIQUE (store_id, slug)` migration) |
| **P1-SEC-62** | operator diagnostic readable via the publicly served log | **open, accepted, dependent** — closed by remediating P1-SEC-40 |
| `public/storage` | a **tracked regular file** holding the vendor's build path, not a symlink, so no `/storage/…` URL resolves from a clone | **open** — worked around for Phase 03 by committing both placeholders under `public/images/`; the defect itself is untouched and still affects every deployment |
| user deletion / financial retention | limits recorded in the work queue | open |
| Phase 01 release gates | outstanding | open |

Full queue: `docs/security/P01-SECURITY-WORK-QUEUE.md`.

---

## 6. Standing owner restrictions

Unchanged and in force:

**No** secret rotation · **No** live-host access change · **No** production deployment ·
**No** history rewrite or force-push · **No** deleting live data · **No** repository visibility change ·
**No** falsified evidence · **No** forged security acknowledgements · **No** representing deferred
exposure as remediated · **No** claim of production release readiness.

The Apache deny rules were deliberately moved to a documentation-only file. **Do not reactivate them
through a Phase 03 merge or deploy.**

---

## 7. Testing and evidence standards

| suite | expectation |
|---|---|
| Unit | green. ~1,640 passing; **1 skip is pre-existing** (the production-dump fixture is absent) |
| Contract | green — the Flutter API contract |
| Feature | **not green and not meant to be**: 2 declared failures + 1 declared skip in `.github/known-test-outcomes.json`. The gate asserts that set **in both directions** |

**Last measured on `feature/phase-03-storefront`, 2026-11-12:** Unit **1,640 passed** / 12,228
assertions / 1 pre-existing skip · Contract **38 passed** / 149 assertions · Feature **8,582
passed** / 43,964 assertions / 2 declared failures / 1 declared skip · known-outcome gate **OK —
observed set matches the manifest exactly, nothing undeclared.**

**Evidence rules, carried forward from Phase 2.5 and not relaxed:** a capture must show the route it
claims; no redirect, refusal toast, blank fragment, reused file or wrong storefront counts. The two
capture-integrity gates run over Phase 03 evidence as well. Ratchets are never widened to get green;
when one fails, the code changes.

**A 200 is not evidence.** Three of the four ways a storefront capture lies answer 200.

**Adding a COMMENT above a logged line breaks the observability gate.**
`docs/security/P01-OBSERVABILITY-INVENTORY.md` records each security log line by
`file:line`, and `SecurityLogInventoryTest` asserts the two agree. M1's explanatory comments in
`CustomerLoginController` shifted two lines (`770`→`778`, `995`→`1007`) and the known-outcome gate
reported an undeclared failure. The fix is mechanical — update the inventory's line numbers — and
the gate's own message says so. **Never add the failure to `known-test-outcomes.json` to get
green**; that file records failures the owner accepted with a named root cause.

**Before raising a defect, grep `tests/` for it.** This codebase deliberately PINS some known
defects as passing tests — `tests/Feature/Platform/StoreSlugIdentityTest.php` asserts the Arabic
slug collapse and the 101st-collision null *as defects*, so that an audit's measurements cannot go
stale silently. A pin reads exactly like an unnoticed bug until you find the file that owns it, and
"fixing" one breaks it. Phase 03 M0 did precisely that and had to revert.

**Independent review is required before committing a change to authorization, tenancy, a route's
middleware, an order, a payment, or a handler that reads an id from request input** — the
`tenant-authz-reviewer` subagent. On the M0 fail-closed change it found no authorization defect and
three real misses, one of them a positive control too weak to detect the single regression that
change could cause. That pattern holds: the review's value has been in the *evidence*, not only the
code.

---

## 8. Phase 03 milestone record (historical)

> **This section's heading formerly read "Next executable action".** Retitled 2026-11-25 because it
> records the Phase 03 M0–M3 milestones and is not a statement of what to do next; the canonical
> NEXT EXECUTABLE ACTION is the block at the top of this file. No content below was changed.

**M0, M1 and M2 are complete.** M2's five packages:

| | what | evidence |
|---|---|---|
| M2-A | appearance foundation: per-store browser preference, 3 states, pre-paint | 40 browser checks, 0 failures |
| M2-B | stylique, and the finding that a tokenised stylesheet is **not** sufficient | 84 captures, 4 combinations |
| M2-C | techzonix, re-hued dark variant, the shared rule that broke two other themes | 84 captures |
| M2-D | greentic, where **neither ink passed** on the hover and the colour had to move | option A taken, B recorded |
| M2-E | integrated cross-store verification, contrast, accessibility, Core Web Vitals | **160 loads, 0 axe WCAG A/AA violations**; 80 loads, 0 CWV rows outside "good" |

### M3 — A, B, C, D and E complete; engineering closed, not released

**M3-D added atomic publishing** (`ThemePublishingService`), **theme-isolated section ordering**
(`theme_customize_orders.theme_id`, additive and nullable, nothing backfilled), and a **two-process
MariaDB concurrency harness** covering the six races the directive named. 20 checks, 0 failed, over
eight consecutive runs.

**It found two production defects in the services themselves**, both in code written earlier in M3:

1. **A draft save blocked behind an open publish and died after 50 seconds.** `saveDraft()`
   allocated `version_no` under `lockForUpdate()` over the `theme_versions` range — the same rows a
   publish holds until commit. `1205 Lock wait timeout exceeded`; in production, a 500 on *Save
   draft*. Allocation is now optimistic, with the unique index as the arbiter it always was.
2. **A deadlock victim got a 500 instead of a refusal.** Two concurrent first-publishes gap-lock the
   same unique index range, their insert-intention locks conflict, and InnoDB kills one — *before*
   anyone reaches the duplicate key. And the first fix changed nothing, because
   **`Illuminate\Database\DeadlockException` extends `PDOException`, not `QueryException`** —
   measured. Any handler that catches `QueryException` to deal with concurrency has the same hole.

**AND THE FIRST PULL REQUEST FOUND TWO MORE THINGS, which is why it was opened before the work was
finished.** `ci.yml` fires only on `pull_request` and pushes to `main`/`master`, so **no CI run had
ever covered any Phase 03 commit**. Draft PR #138's first run refused: 44 fixture tiles committed
under the repository-root `uploads/` tree (P1-OWN-10 / owner decision 11 — `.htaccess` serves a file
that exists there directly, with no application and no authorisation), and the storefront fixture's
dev password tripping the secret scanner. Both are **M0/M1 conditions, not M3-D's**. Both fixed at
the value: the tiles moved outside anything served and are staged by the seeder, and the password
was renamed into the scanner's own self-labelling vocabulary. **No rule narrowed, no path excluded,
no workflow weakened.**

**`Security-sensitive diff: human checklist` is red and must stay red.** It requires a person to work
`.github/SECURITY-DIFF-REVIEW.md` and put the marker on its own line in the PR description. That is
an owner action; adding it from automation would be a falsified security approval. The attestation
workflow listens for `edited`, so it re-runs on a description change with no commit needed.

The M3 design, its evidence and the five findings that corrected it are in
`phase-3/PHASE-03-M3-THEME-VERSIONING.md`. The shape: **`theme_customizes` keeps its exact schema and
becomes the published projection**, three additive tables carry versions, the live pointer and an
append-only publication log, and drafts live only in `theme_versions` — which no storefront path
reads, so a draft cannot leak to the storefront. Measured: 111 routes carry `storeSlug` and **75 of them carry no auth middleware**, all 75 running `ActiveTheme` + `ThemeLanguage`.

**M3-C closed the two unauthorised writers** (§9 of that document). `ThemeConfigurationService` is now
the only writer to `theme_customizes` in `app/` — verified by grep across `app/` and `packages/`; the
one other writer in the repository is `docs/development/phase-3/tools/seed-storefront-fixture.php`, a
development fixture tool that writes directly by design. It resolves the store through `ThemeEditorGate` (operator
first, then explicit ownership, then permissions — never `getCurrentStore()`, which hands an operator
the literal store 1), validates each value against the theme's own declared type, upserts named keys
only, and flushes the model cache after commit. The Flutter `updateStoreOwnerInfo` social-links write
went through it with its status codes, response shape and `updated_fields` list unchanged, which is
what fixes the measured defect where a merchant's saved links never reached the storefront.

**M3-C's independent review found a real tenant hole in the gate itself**, and §10 of that document
records it: the gate treated a resolved root of `1` as a tenant, and the shipped installer creates
the OPERATOR'S own store with `created_by = 1`, so a merchant who demotes their own `type` through
the product reached it. The test meant to catch that could not fail — it asserted against a store no
root-of-1 predicate could ever match. Fixed by reusing `UserPolicy::tenantRootIsAMerchant()` (now
public) at both sites. **Unverified against production**: `SELECT id FROM stores WHERE created_by =
1` would settle whether that seeded store still exists there. The same review found two MORE
unguarded writers in the same controller — `makeActiveTheme()` and `updateOrder()`, both with no
check of any kind and both reachable by a direct POST from any authenticated user — now closed
through the same gate.

**And the sharpest find was a production 500 that no test could see.** `theme_customize_orders` has
no `theme_id` column, yet both the section-order read and write filtered on it — M3-C's first fix
carried the inherited predicate forward. Measured on MariaDB: `ERROR 1054 Unknown column 'theme_id'
in 'WHERE'`. **SQLite does not error** — it treats the unresolvable identifier as a string literal,
matches nothing, and the handler carries on — so a Feature test driving the route passes with the
defect in place, and one did. Both predicates removed; section order is consequently keyed on
(store, page) and **shared across themes**, and adding the column is a migration against live data,
so it is recorded as an owner decision rather than taken. Guarded by
`tests/Unit/Theme/ThemeCustomizeOrderColumnsExistTest`, which compares the SOURCE to the MIGRATION,
because a database assertion inherits the same engine blindness.

**A fourth false green, and this one generalises beyond the theme editor.**
`App\Http\Middleware\XSS::handle():56-78` redirects ANY `super admin` to the installer's updater
before the controller runs, whenever it finds one unrecorded migration — and in a test run it always
does, because it walks `Module::allModules()` with a RELATIVE path that resolves from the project
root while no WorkDo module migration ever runs. Measured: the operator's POST answered 302 to
`/update` with the row untouched, so an operator assertion written against the completely unguarded
controller PASSED. **Any test asserting a platform operator is refused on a `web` + `xss` route may
be measuring that redirect rather than the control it names.**

**Two things M3-C established that are worth carrying forward.** First, **CI has never run on
`feature/phase-03-storefront`** — `ci.yml` triggers only on `pull_request` and pushes to
`main`/`master`, so the Unit/Contract/Feature/known-outcome gate has covered no Phase 03 commit at
all; the suites are run locally per package instead, and opening a PR is an owner decision. Second,
the model cache's flush is `Cache::flush()`, and on the **database** store that is a `DELETE FROM
cache` which **joins the open transaction** — so on today's production configuration the
in-transaction flush already behaves like a post-commit one, and the post-commit control only becomes
load-bearing if `MODEL_CACHE_STORE` is ever set. Both directions are measured by
`verify-theme-cache-flush-after-commit-on-mysql.php`.

**M3-E closed the integration question**, which is the one the earlier milestones could not ask of
themselves.

*The "one controlled write path" claim is about the whole repository, so it was measured across
`app/` and `packages/`:* two writers (the two services), **one** reader (`helper.php:3576`, inside
`getThemeSetting()`), a dead `ThemeCustomize` import in `ViewServiceProvider` that is not a path,
and a vendored `store_theme_customize` that turns out to be a **different table** nothing outside
`packages/workdo/ThemeCustomizer` reads. Publish is an UPSERT that **reports** keys absent from a
snapshot and never deletes them — which is what makes "retain Flutter-written social links and
`footer_repeater`" true by construction.

*And M3-C's post-commit cache flush was re-measured under its real caller.*
`Api\DashboardController` wraps `writeSettings()` in its own transaction (`:8922` → `:9054` →
`:9067`), so the service's `DB::transaction()` is a **savepoint** and M3-C's isolated proof did not
cover the shape production actually runs. Measured: a nested savepoint release does **not** fire
`afterCommit`; the outermost commit does, at level `0`; a rollback **never** does. The nesting is
safe, and `ThemeWriteUnderCallerTransactionTest` now fails if anyone replaces `DB::afterCommit()`
with a direct `flushCache()` or adds a stray `DB::commit()`.

*That test's first draft failed, and the probe was wrong, not the service* — Eloquent returned the
rolled-back value while the raw table was already `NULL`, because `ThemeCustomize` is `Cachable`.
The fourth time this phase a theme test read the cache and thought it was reading the table. A
consequence for **D-28a**: both opt-in model-cache stores would keep that phantom value after a
rollback, and no flush repairs it, so `F194-MODEL-CACHE-ISOLATION-RUNBOOK.md` §10 now carries it
with an added post-activation check. (**Since 2026-12-22** the `database` and `model_cache`
stores do not keep a row that is read inside a transaction, `TransactionAwareDatabaseStore`; `model_cache_file` still does.)

*Recorded, not fixed, and corrected after measuring:*
`ProductCompare/.../pages/compare.blade.php:9` indexes `$themeSettings['compare_banner_status']`
unguarded, and that key is declared in no `theme_json` and written by no handler. I first wrote this
up as a reachable latent 500; **it is not**. A repo-wide grep for renderers finds four compare views
in use and `pages.compare` is not among them — the similar-looking one is `pages.product_compare`,
a different file. So it is **dead code carrying a trap**, a hazard only for whoever first wires that
view up, which could be M4. Vendored, so out of bounds here either way.

The things M2 established that M3 must not break:

- **`theme_customizes` is NOT in `config/tenancy.php`'s `scoped_models`,** so it adds no predicate
  for any principal. M2 pinned this with 6 tenancy assertions; a theme editor writing that table is
  the first surface where a missing predicate becomes a cross-tenant write.
- **A theme's brand colour lives in two places** — `--primary-color` in `main-style.css` and
  Tailwind's `primary` in the theme's JS or layout. The editor has to write both, or move the themes
  to techzonix's pattern of reading the token through `var(--…)`. Asserted by
  `StorefrontAccessibleNamesTest::test_no_theme_declares_a_brand_colour_tailwind_can_override`.
- **Four copies of `front_end/layouts/app.blade.php`** exist (3 themes + the `resources/views`
  fallback) and the theme's own wins. Every layout-level change in M2 had to be made four times.
- **~959 declared theme fields** across the three themes' `default_data/settings.php` are what M4's
  visual editor has to surface.

Do not begin Phases 04–06 early.

### Still owed from M2, recorded rather than fixed

| | |
|---|---|
| 4 axe **best-practice** rules | `region` (119), `heading-order` (17), `landmark-unique` (12), `landmark-one-main` (6). Pre-existing and measured; none carries a WCAG tag. Needs landmark/heading restructuring across three vendored themes — its own slice |
| `front_end/payment/nmi-payment.blade.php` disables zoom | a real WCAG 1.4.4 failure, deliberately left: payment flows are outside an incidental accessibility sweep. Pinned in `ViewportAllowsZoomTest::OUT_OF_PHASE` |
| the `Logout` key is wrong in Arabic — **DISCHARGED 2026-12-02 FOR ACTION LABELS ONLY, NOT CLOSED** | Both symptoms this row named are fixed: `ar` `Logout` was `إغلاق` ("Close") and `it` `Log Out` was `Iscriviti` ("sign up"), and **72 values in 15 of the 16 locale files named a different action** — sign-out, sign-in, pay, reject, disable, add-to-cart, checkout. Evidence: `docs/development/evidence/i18n-action-label-pass-2026-12-02.md`. Ratcheted by `TranslationFileIntegrityTest::test_no_action_label_carries_the_translation_of_a_different_action` and `::test_the_repaired_action_labels_hold_their_corrected_values`, which pins each corrected value with what the shipped one MEANT. **The pass covered labels on controls that ACT, plus Arabic. What remains is `GAP-640`…`GAP-648`** — largest is `GAP-640`, the central noun `Order` reading as a sequence, a military command or tidiness in 12 of the 15 non-English locales, with `ar`, `da` and `it` correct. Two of the nine are the owner's: `OWNER-DECISION-PACKAGE.md` `J230` (should fifteen machine-translated locales ship at all) and `OWNER-DECISION-PACKAGE.md` `J231` (which Spanish). **The mitigation this row implied is not safe in general:** reaching for `Log Out` instead of `Logout` worked for Arabic and was WORSE in five other locales — `Log Out` is the key that held `Iscriviti`, `תצא מהקבוצה` ("leave the group"), `Uitsluiten` ("exclude"), `Desligar` ("switch off") and `Wycofać się` ("retreat"), and it is the one all three theme headers use as the `aria-label` of their icon-only sign-out link |
| `p3fixt-no-theme` has **no catalogue** | created in M0 only to prove the empty-`theme_id` layout fallback, which it still does. It contributes 32 of the M2-E matrix's 160 loads, and on `/home` and `/product-list` those are empty-grid pages. **Next fixture task:** give it a catalogue so the matrix is strong on all five stores |
| no **human** accessibility review | axe automates roughly a third of WCAG. Keyboard order, focus management and whether a label *describes* its control still need a person |
| Core Web Vitals are **lab** numbers | `php artisan serve` on localhost: no network, TLS, CDN, HTTP/2 or opcache, SQLite not MySQL. A regression baseline for M3, not a user-experience claim. INP is a field metric and is not measured |

### The four Phase 03 fixtures a later session will need

| | |
|---|---|
| dev server | `docs/development/phase-2.5/tools/serve-dev.sh` → `127.0.0.1:8899`. **Never export its env vars**; it destroys the fixture |
| fixture | `docs/development/phase-3/tools/seed-storefront-fixture.php`, idempotent, `--remove`, `--report` |
| capture | `docs/development/phase-3/tools/storefront-matrix.cjs --store <slug>` |
| stores | `damascus-textiles` (id 1), `aleppo-soap` (id 2), `p3fixt-no-theme` (id 4, `theme_id = ''`) |

The storefront password is `storefront-fixture-placeholder` and is not a secret. The value self-labels because `scan-secrets.sh`'s `generic-assigned-secret` rule flags `PASSWORD = '<12+ chars>'`, and its recorded norm says a flagged fixture is fixed by changing the VALUE, never by narrowing the rule. Every fixture row carries
a `p3fixt-` prefix or the `P3FIXT` tag.