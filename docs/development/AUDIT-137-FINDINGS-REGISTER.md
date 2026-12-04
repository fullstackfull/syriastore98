# The `#137` findings register — every confirmed finding of the final project audit, with its actual severity

**What this document is.** Issue
[#137](https://github.com/fullstackfull/syriastore98/issues/137) is the owner-deferred *final
project audit & production-readiness review after Phase 06*. This file is the engineering half's
findings register: each confirmed finding, the severity the measurement supports, its current
state, and where the evidence is. It is the document
`tests/Unit/Security/OutboundTlsVerificationCensusTest` means by *"the disposition sits with the
`#137` findings register"*.

**What this document is NOT.** It is **not** a security attestation and it does not satisfy any
human gate. Issue `#137` is explicit: *"An authorized human must really inspect the sensitive diff
and personally attest before this check may be satisfied. No automated assistant may insert
`SECURITY-DIFF-REVIEW: completed` without that review."* Nothing here does, and nothing here may be
read as having done it. The human and production-only blockers are in
`docs/development/RELEASE-BLOCKERS.md` and are deliberately **not** duplicated into this file.

## The rules this register follows

1. **Severity is the measured consequence, not the alarm.** A finding that moves money or crosses a
   tenant boundary is rated on what was driven, not on what might follow. Where a bound was
   established, the bound is stated — *"trail integrity, not a wallet hole"* is a disposition, and a
   defensible one, only when something measured the difference.
2. **A recorded finding is not a fix, and a prepared migration is not an executed one.** Rows say
   FIXED only where a change is committed and a test fails without it.
3. **Deferral does not close anything.** `#137` says so in terms: *"Do not claim they are fixed by
   deferral."* The deferred security items keep their own OPEN state below.
4. **Figures that are asserted somewhere are cited, not restated.** A duplicated figure is only safe
   if something checks it; this repository has measured eleven docblocks carrying one stale number.
   So requirement totals come from `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`, finding detail from
   `MASTER-PLAN-GAP-REGISTER.md`, and this file carries the **dispositions**.
5. **An instrument failure is reported as an instrument failure.** Three findings below exist only
   because a harness or a census was wrong; two of them had been producing output that read as a
   money defect. They are recorded here at the severity of the *instrument*, with the product claim
   stated separately.

## 1. The sixteen review areas, and what each one's audit found

`#137`'s scope paragraphs name sixteen areas. Each has a disposition; none is marked complete on
the strength of a green suite alone.

| # | Review area (`#137`'s words) | Disposition |
|---|---|---|
| 1 | Phases 01–06 | **AUDITED, INCOMPLETE BY REQUIREMENT COVERAGE.** Engineering is advanced on every phase; original-requirement coverage is not. The totals are in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` and asserted by `MasterPlanTraceabilityCountsTest`; they are not restated here. No phase after 02 is authorised to merge or release. |
| 2 | Both repositories | **AUDITED.** Laravel and the Flutter admin app both reviewed; the Flutter app verifies in place on the pinned 3.47.7 with its lockfile byte-identical and the analyzer at its declared ceiling. Cross-repo contract manifests republished against the app's head so the published authority is shown to still match the client that defines it. |
| 3 | Customer storefront themes | **AUDITED, PARTIAL.** Four themes; the runtime-JIT Tailwind layer and the two-places-one-colour hazard are measured and pinned by `StorefrontDarkModeLayerTest` and `StorefrontAccessibleNamesTest`. **Visual acceptance is a human item** and is not claimed. |
| 4 | Merchant web and Flutter | **AUDITED, PARTIAL.** Same split: contracts and behaviour measured, visual acceptance outstanding. |
| 5 | Official site and bilingual documentation centre | **AUDITED.** The corpus's links are checked through the real renderer rather than a Markdown regex (`DocumentationCorpusLinkTest`), which is what caught six link shapes a regex could not see. **Legal and policy CONTENT is a human item** — see area 15 and `RELEASE-BLOCKERS.md` §1. |
| 6 | Checkout / payment / subscription / financial retention | **AUDITED — THE HEAVIEST AREA, AND WHERE EVERY MONEY FINDING BELOW CAME FROM.** Nine confirmed money findings, seven fixed, two open for an owner decision. See §2. |
| 7 | Tenancy and permissions | **AUDITED.** No new cross-tenant defect confirmed in this pass. `GAP-255` (below) is a state-machine defect with a third-party principal, which is adjacent but not a tenancy-scope failure. |
| 8 | Accessibility / RTL / performance | **AUDITED, PARTIAL.** Contrast and RTL are measured with `APP_DEBUG` off (the setting is the control, never a count of debug badges). **A browser capture that is memory-bound remains unperformed** (`P05-17`). |
| 9 | Real production deployment readiness | **NOT ESTABLISHED, AND NOT ESTABLISHABLE HERE.** No production access, migration, deployment or credential rotation is authorised, and none was performed. |
| 10 | Exposed live test-host `/.git/` and historical credentials | **OPEN — OWNER-DEFERRED, UNRESOLVED, and NOT fixed by deferral.** `/.git/HEAD` answers **200**, recorded in `docs/security/P01-SECURITY-WORK-QUEUE.md`. Remediation needs owner authorisation and credential rotation, both withheld. |
| 11 | Historical SQL dump | **OPEN — incident `#120`.** Untouched. The dump has not been opened and must not be. `guard-no-env-files.sh` reports the reachable history (`3c39c160:.env`, blob `aa5c75b8`) as an OPEN RISK on every run and deliberately has no clean-bill-of-health branch. |
| 12 | `public/storage` uploaded-image failure | **OPEN — tracked in `docs/security/P1-SEC-40-INCIDENT.md`.** Not remediated here; it is entangled with the incident in area 11. |
| 13 | `P1-SEC-62` logging dependence | **OPEN — ACCEPTED, DEPENDENT.** Zero incremental disclosure today; closed only by remediating `P1-SEC-40`. State quoted from the security work queue, not re-derived. |
| 14 | Externally blocked / sandbox-dependent testing | **MATERIALLY IMPROVED, AND THE PREMISE WAS WRONG IN BOTH DIRECTIONS.** The long-standing *"there is no MySQL in this container"* blocker is **withdrawn**: MariaDB installs and runs here, and the two acceptance criteria that rested on it (`E3`, `F4`) are now verified on 10.11.14-MariaDB. Playwright and the pinned Flutter SDK are likewise available. What remains blocked is blocked by something else, and each row now names which. |
| 15 | Any unresolved issues | **ENUMERATED in §2 and §3.** The five unwritten public policies and the human acceptance items are in `RELEASE-BLOCKERS.md`. |
| 16 | Accepted known test outcomes | **AUDITED AND CLEAN.** `.github/known-test-outcomes.json` declares `expected_failures: 0` and `expected_skips: 1`. The gate asserts the outcome set in **both** directions, so an undeclared failure and an unexpectedly-passing declared failure both fail it. An empty failure set is not a licence to park the next red test there. |

## 2. Confirmed findings

Detail, evidence and measurement for every row is in `MASTER-PLAN-GAP-REGISTER.md` under the id
given. Severity here is this register's disposition.

### 2.1 Fixed in this audit

| Id | Finding | Severity | State |
|---|---|---|---|
| `GAP-1390` | `POST api/{slug}/place-order` was HTTP 500 for every store with shipping enabled, and no order was written | **HIGH — lost sales, whole door dead** | FIXED |
| `GAP-1391` | A second 500 on the same door, reachable only once the first was gone | **HIGH** | FIXED |
| `GAP-1392` | The same inclusive-priced basket cost a signed-in shopper 18.18 more than a guest | **HIGH — overcharge** | FIXED |
| `GAP-1397` | The amount sent to every online gateway applied the tax band twice, so the card and the ledger disagreed | **HIGH — overcharge at the card** | FIXED |
| `GAP-1398` | The merchant's own till charged the band twice and recorded merchandise value from request input | **HIGH — overcharge, and a server-authority breach** | FIXED |
| `GAP-1401` (representation) | `orders.coupon_price` recorded a discount the server never subtracted, and the `net_base` identity added it back into merchandise | **HIGH — merchandise worth more than the basket** | FIXED for the representation; the component question is open (§3) |
| `GAP-1402` F3 | `collectorAuthorityRefusal()` fell through for every collector type but `courier`, **with its own config header inviting the next reader to flip the cell that opens it** | **HIGH — a merchant could have credited their own wallet on evidence the ruling reserves to a verified company** | FIXED |
| `GAP-1402` F7 | The new courier door answered a driver's phone with a message naming GATE F, the owner and a pending migration | **MEDIUM — every legitimate courier got it** | FIXED |
| `GAP-1402` F1/F2/F6 | Three test classes cited by docblocks and by `XSS::PRESERVED_KEYS` did not exist, so the whole `J270` rule surface was unasserted — reverting the predicate to `return null` left the suite green | **HIGH as an instrument failure** | FIXED |
| `GAP-1403` (b) | The selling-restriction gate's test was a list of doors somebody thought of; three storefront order doors were ungated and a lapsed store sold through all three on day 15 | **HIGH — the SaaS restriction was half-applied** | FIXED, six doors gated |
| `GAP-1403` (a)/(f) | Three sites asserted the restriction *"ships inert"* when `J27` had made it live, and the middleware's own docblock still named three doors after being wired to six | **MEDIUM — a false premise that decides whether an ungated door is a live divergence** | FIXED |
| `GAP-1403` (e) F1 | A bypass **of the guard this change had just wired**: the guard queried an untrimmed slug while the handler trims, so `POST /%20<slug>/whatsapp` failed OPEN by design and wrote the order | **HIGH — and neither new instrument could see it** | FIXED, both halves mutation-proved |
| `GAP-016` / `GAP-018` | Three roster harnesses' verdicts depended on an untracked `database/database.sqlite`; two degraded into silent partial runs (2 of 13 checks, ~10 of 19) that exited 0 and which the roster credited as PASS, because its uncaught-throwable detector was a list of **unqualified** class names | **HIGH as a quality-gate failure** | FIXED — harnesses repaired, detector re-keyed on the renderer's shape, validated 0 false positives across the whole committed all-PASS roster log |
| — | 14 `?? 0&&` precedence sites making backorder products unsellable; seven gateway-return writers storing a formatted string as the shipping amount; `(int)` shipping truncation in both cart readers; four missing storefront view slots (payment-success 500s) | **HIGH (money and dead doors)** | FIXED — see the committed slices and their censuses |
| `J8` / `GAP-288` | `carts.product_name_snapshot`'s real-engine structure was recorded as *"blocked: no MySQL in this container"*, and **its GATE F guard had never been executed against an engine that can hold an incompatible column** | **MEDIUM as a verification gap — the guard is the only thing that would notice a short column, and production truncates silently** | **VERIFIED** — 18 checks / 0 failures on 10.11.14-MariaDB. The column emits `varchar(191) NULL`, length exactly 191; the production-shaped re-run issues no ALTER and the recorded basket name survives; **both guard refusal branches fired for the first time**, each naming its disagreement and saying *"nothing was changed"*; a 60-character Arabic name written to a 40-character column is **silently cut** on the non-strict engine, which is why that branch is not theoretical; `down()` destroys nothing. `verify-cart-name-snapshot-migration-on-mysql.php`, on the roster |
| `F58` | `verify-cost-price-migration-on-mysql.php` was *"written and registered, and ... has not been run"* | **MEDIUM as a verification gap** | **RUN 2026-12-04: 13 of 13 PASS** on 10.11.14-MariaDB |
| `P01-E3` | The last-unit oversell criterion had never been measured on the engine it names | **MEDIUM as a verification gap; the property itself was never in doubt** | **VERIFIED** on 10.11.14-MariaDB: 23 checks / 0 failures, ten forked processes fired 9.6ms apart, 5 applied / 5 refused / 0 remaining, with §B racing the replaced read-subtract-write and leaving 4 of 5 so the instrument is shown able to see an oversell |

### 2.2 Open — engineering, no owner decision needed

| Id | Finding | Severity | Why it is still open |
|---|---|---|---|
| `GAP-255` | `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands, defeating `MESSAGE_CANCEL_REFUSED` from every in-flight state. The cancel arm restocks and reverses the merchant's wallet entitlement, so **stock is credited for goods in transit**; on the courier webhook the principal is a **third party** holding `users.deliverysyria_secret` | **HIGH — stock and money, with a third-party principal** | Owner decision **H4**. `H2` closed three of eight states; this is the remaining class, and the fix changes merchant-visible order-state rules. A census case records the present behaviour rather than endorsing it. |
| `GAP-1394` | A reward-point redemption reduces what is charged and is recorded in **no** order component — `orders.reward_discount` is written by nothing in `app/` — so such a row cannot reconcile and never could | **HIGH — unreconcilable financial rows** | The containment is in; writing the component is a schema-touching change on a money column, and GATE F governs those. |
| `GAP-1395` | A partial-payment deposit is written into `orders.final_price`, so the order's "total" is the deposit and the balance lives only in the module's tables | **HIGH — the order total is not the total** | As above. |
| `GAP-1393` | `Tax::TaxCount()` is a third derivation of the band with no jurisdiction filter, so a shopper outside the merchant's declared jurisdiction is **shown** a rate checkout does not charge | **LOW — display-only; censused comment-stripped, no order writer reads it** | Record only. |
| `GAP-1396` | A gateway return reads `tax_price` from stored checkout state that is `$request->except(...)` of a shopper's request | **LOW — `OrderTaxResolver` prefers the server's keys; the residual is the arm where neither survived the round trip** | Record only. |
| `GAP-1399` | `POST {slug}/process-order` with `payment_type=whatsapp` is HTTP 500 for any store with no WhatsApp number configured | **LOW — pre-existing; the door the storefront actually posts to is a different, working one** | Record only. |
| `GAP-1400` | A docblock in `app/` can cite a test class that does not exist and nothing says so — four did, for two days, naming the thing that *"asserts both halves"* of a money claim | **MEDIUM as an instrument failure** | The count is deliberately not stated: a one-line regex is wrong in both directions (a name wrapped across two lines reads as a phantom; at least one absence is disclosed on purpose). Needs the safe-set treatment, not a deny-list. |
| `GAP-1403` (g) F3 | On `api/` routes the guard's non-JSON branch is `redirect()->back()` with no `StartSession` in the group, and its JSON envelope is `{status: false}` at 403 where `ApiResponser` ships `{status: 0}` at 200 | **LOW — pre-existing and latent; no manifest endpoint names the three API doors** | Record only. Changing it is an API-compatibility question. |
| `GAP-1402` F5 | `markFinancialAsPaid()` skips the COD rule when the order row cannot be read | **NONE — theoretical** | No reachable request could be named; already declared in the method's own docblock. |
| `GAP-962` | **Referral money lives in `integer` columns, and the consequence is now MEASURED rather than inferred.** On 10.11.14-MariaDB the engine *rounds*: `2.50 → 3`, `2.49 → 2`, **`0.01 → 0`**, so a balance moves in either direction and the smallest real payout vanishes. The worse half is the rate, because it multiplies — **a merchant asking for 2.5% is silently given 3%**, applied to every future order, and a 10.50 payout minimum becomes 11 | **HIGH — merchant-visible money, on every future order of an affiliate programme** | OPEN. The premise that deferred it (*"no MySQL is reachable in this container"*) is **withdrawn**. The remediation is a column-type change on money columns the vendored module also writes, which GATE F governs and the owner reserves — a host column wider than the module's gives the two code paths different ideas of the same column. **And the obvious mitigation does nothing:** the harness's first draft asserted strict mode would refuse the write and FAILED against the server — with `STRICT_TRANS_TABLES` present it rounds identically and raises nothing, so `strict => true` would cost a production config change and mitigate none of it. The sole reason this survived is SQLite's affinity, and §D writes the same value to **both engines in one run** (SQLite 2.5, MySQL 3) so the blindness is evidence. `verify-referral-money-integer-columns-on-mysql.php`, 14 checks / 0 failures, on the roster |
| TLS residual | **Sixteen functions across eleven files, setting twenty-one cURL options**, disable TLS certificate verification on payment initiation and settlement channels | **HIGH in principle — a leaked credential and a redirectable call — but NOT the oracle a gateway-return handler trusts; the two channels that answer *"was this paid?"* were closed on 2026-12-04** | **Owner reserved.** Turning verification on in a channel that has never had it can break a live integration against a provider with a misconfigured chain — a production-affecting change. Five sites are inside a third-party SDK dropped into `app/` whose `_curlCall()` is shared by five entry points; eleven more are `planPayWith…`/`process…` pairs where host and service each build their own handle. Declared and ratcheted in both directions by `OutboundTlsVerificationCensusTest`, whose declared population is itself asserted. |

### 2.3 Open — needs an owner ruling before any code moves

| Id | The question | Why engineering must not answer it |
|---|---|---|
| `GAP-1403` (d) | Four order writers create orders with no shopper checking out and are deliberately **ungated**: `OrderController::store` (merchant panel), `DashboardController::createOrderViaApi` (the shipped admin app), `PosController::store` (the POS till), `OrderReplacement::cancelAndReplace` (exchange). Is any of them "new selling" under `SAAS-004`? | Commercial, not technical: gating the POS turns away a customer at the counter and gating the exchange strands one who has already handed goods back. Stated for the owner in `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md`. **Nothing is gated on engineering's view of it.** The eight gateway **continuation** writers stay ungated by measurement — `store.payment.status` is built as a return URL **48 times** in `PaymentService`, so refusing there would reject a sale after the shopper's money had moved. |
| `GAP-1402` F4 | The collector type binds authority *and* selects which evidence rule applies, and at the merchant door it is caller-chosen — so raising `evidence_reference_digits.courier` does not make those digits necessary | Bounded by measurement: the money outcome is identical, because a merchant attesting their own store's collection is the authorised path. This is **trail integrity and a defeated per-collector control, not a wallet hole**. Binding the type to the principal is the `J410` limb 2 decision. |
| `GAP-1401` (component) | Whether `orders.coupon_price` should keep recording the coupon's configured number when the server subtracted nothing | `P4-F135` deliberately keeps that behaviour; changing it is a displayed-semantics and API-compatibility change. |
| `GAP-255` | see §2.2 — owner decision **H4** | |

## 3. What this audit does **not** discharge

These are not engineering findings and no amount of engineering closes them. They are listed so the
closure package cannot be read as covering them.

1. **The human security attestation on the sensitive diff.** `#137`'s own words. Outstanding. The
   reviewer's checklist is prepared separately; no assistant may record the attestation.
2. **Visual and UX acceptance** on every surface built here.
3. **The five unwritten public policies** (`J44` / `CTRL-003`) — `RELEASE-BLOCKERS.md` §1.
4. **Incident `#120`** and everything entangled with it: areas 10, 11, 12 and 13 above.
5. **Production readiness** — area 9. No production access, migration, deployment or credential
   rotation is authorised, and none was performed.
6. **Original-requirement coverage.** A green gate set is never scope coverage. Totals live in
   `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`.
7. **An independent financial review by a human.** The engineering reviews recorded above —
   including the adversarial reviews that produced `GAP-1402`'s seven findings and `GAP-1403`'s F1
   bypass — are engineering evidence. They are not the mandatory independent financial review, and
   this register does not claim to be it.

## 4. How to re-verify what is written here

```bash
php artisan test --testsuite=Unit
php artisan test --testsuite=Contract
php artisan test --testsuite=Feature \
  --log-junit storage/logs/feature-junit.xml \
  --log-teamcity storage/logs/feature-teamcity.txt
php .github/scripts/assert-known-test-outcomes.php \
  storage/logs/feature-junit.xml .github/known-test-outcomes.json \
  storage/logs/feature-teamcity.txt
```

```bash
apt-get update -qq && apt-get install -y mariadb-server && service mariadb start
MYSQL_SOCK=/run/mysqld/mysqld.sock bash tests/Support/Security/bin/run-mysql-verifications.sh
```

The roster re-run is **required** on the frozen head, not routine: three of its harnesses were
truncating silently until 2026-12-04 and the runner could not see it.
