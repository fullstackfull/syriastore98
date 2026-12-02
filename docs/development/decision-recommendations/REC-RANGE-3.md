# Owner-decision recommendations — range 3 (J63 … J170)

**What this is.** One recommendation for each of the twenty genuinely-open decisions in range 3 of
`docs/development/OWNER-DECISION-PACKAGE.md` — the entries from `J63` to the end of the file that
carried no recommendation. Each recommendation is written in full, in the entry's own shape, in the
package itself; this file is the one-page brief, so **every cell below stands alone** and the package
does not have to be open beside it.

**A recommendation is not an answer.** The package's own rule governs: a recommendation in that
file is a recommendation, and only a dated approval line is an answer. Nothing here records an
approval, and nothing in the package was reworded, softened, renumbered or removed to make room for
it — 395 lines added, 0 removed.

**What `Blocks:` means here**, because the word is doing three different jobs across the package:

| value | the test applied |
|---|---|
| `IMPLEMENTATION` | a named piece of engineering work is waiting and cannot proceed — including a measured defect whose remedy engineering may not choose |
| `RELEASE` | no engineering work waits, but something that must be true before release cannot be closed: a required CI gate, a release-checklist item, or a tracked requirement's disposition under `CLAUDE.md` §4.1 |
| `NOTHING` | neither — the answer settles a choice that is already shipped, or a forward-looking policy |

Where both of the first two are true, the **larger blast radius** wins and the recommendation says so
in words. Four classifications disagree with an entry's own blocking claim; each disagreement is
stated as one in the entry rather than taken quietly (`J68`, `J73`, `J85`, `J111`).

---

## The twenty

| id | the question in one line | recommended answer | blocks |
|---|---|---|---|
| J63 | Should a payment gateway's own error text reach the shopper's browser? Both Paymera failure paths flash the gateway's `ErrorMessage` field, whose content cannot be established from this repository — a gateway echoing an invalid field back would echo the merchant's `terminalId`. | **A generic refusal plus a reference the merchant can quote to support**; keep the gateway's words in the operator-read log. A payer-visible string of unknown content on a payment path is the one case where "unknown" resolves to "do not print it". **Cost:** the payer loses a real diagnostic, so some will retry a payment that cannot succeed and support contact rises; the log keeps text of unknown sensitivity — accepted by this choice, not closed by it. | IMPLEMENTATION |
| J65 | Flutter: convert the three 39dp Cupertino switches on merchant coupon sheets to `Switch.adaptive`, or keep the hit-area repair and the hand-tuned colours? | **Keep as built** — the measured defect is already closed by `kMinInteractiveDimension` without touching the painted control, and the colours are pinned by an existing contrast test. **Cost:** two switch appearances ship on merchant-facing surfaces indefinitely, and the next UI review re-raises it as an inconsistency finding; converting later stays small but carries a contrast re-measurement. | NOTHING |
| J68 | `StorePolicy::administerIdentity()` asks `isAbleTo('Edit User')` before operator status. Drop the permission conjunct (a), or grant the operator that permission in the test fixtures (b)? | **(b), as a ratification — it has already landed, as a FIXTURE repair.** The lockout was refuted on 2026-12-01 against a seeded MariaDB (the seeder grants the `super admin` role 29 permissions including `Edit User`; 21 checks, 0 failures), the policy is byte-identical, and (a) is refused in terms by the owner instruction of 2026-11-10 quoted verbatim in that policy's own docblock. **Cost:** a provisioning precondition remains — on a database with no `super admin` role row the door is dead for everyone — and it belongs on the release checklist as a pre-deploy read. | NOTHING |
| J69 | Should CI run the browser contrast harness, now that its cost is measured (≈7.3 min, about +20% of CI's ~37 minutes) rather than estimated? | **Yes, in the cheap shape:** a pinned `npm i playwright@1.63.0` and a node step driving the runner's own Chrome (`channel: 'chrome'` produced 147 of 148 cells byte-identical), not Playwright's 392 MB build. The deciding argument is that the harness's verdict was stable while its **coverage** varied 15/15/13 on one surface. **Cost:** a new dependency class and new per-run egress in a workflow with neither; runner-side `npm i` is unmeasurable from here so +20% is a floor; and it buys "somebody ran it", not that the instrument is sound — the completeness half is already guarded in the blocking Unit suite. | NOTHING |
| J70 | `SUPPORT-003`: accept the review's verdict of "keep both support desks and fix in place"? | **Accept** — the row completes on evidence that already exists, and the four first-party defects the review closed (including cross-tenant support replies) stay closed whichever desk survives, so declining buys no safety and reopens an uncosted replacement question. **Cost:** two support desks permanently — two code paths, two sets of tenancy predicates to keep honest, two surfaces to learn — and `GAP-349` stays open on its own schedule. | RELEASE |
| J71 | `MARKET-004(b)`: three module-trust checks that the requirement's own words place «في الإنتاج». Leave them on a Phase 06 engineering row, or move them to the release checklist? | **Move half (b) to the release checklist and leave half (a) closed.** All three residual items are reads on a production host and production access is explicitly unauthorised in this project, so no engineering change can close them. **Cost:** moving a row improves a figure without verifying anything, so the three reads must travel **verbatim** or the obligation is lost in the move — and what is being checked is the *absence* of a check, since the original defect was a missing predicate rather than a wrong one. | RELEASE |
| J73 | `GAP-404`: the newsletter insert writes `newsletters.user_id`, which no migration declares — so it 500s for every caller in CI, staging and every new tenant database — and never writes the declared `store_id`. Repoint the write, or declare the column? | **Repoint the write to the declared `customer_id`, and yes, populate `store_id`.** Measured: the only two in-tree readers already read `customer_id`, and declaring `user_id` requires its type measured on a restored production copy — which the declared skip's own note demands and incident #120 forbids bringing here — so only one of the two repairs can start. **Cost:** live data splits (new rows identified, historic ones still resolving as guests) until a backfill you must separately authorise, and the Feature gate's single declared skip must be deleted in the same change or CI fails. | IMPLEMENTATION |
| J75 | `P03-M0-01`: three Phase 03 decisions the plan reserved to the owner were taken by engineering *during* execution. Ratify, or name which you overrule? | **Ratify all three**, and say in the ratification that decision 3 approves an approach the question did not offer. Decision 2 rests on a measured fact (no `Workdo\` PSR-4 entry, so a module-class reference is fatal in all test runs). **Cost:** overruling decision 1 (dark mode in scope) is the only one that costs rework, at roughly half of Phase 03's rendered evidence; and ratifying does not make the timing right, so the row's `Responsible` needs correcting either way. | NOTHING |
| J76 | A shopper signed in at store B is refused at store A's add-to-cart. Should that refusal explain itself and offer the store-A sign-in? | **Yes — option 3, "Refuse, but tell the shopper."** The architecture is already settled by engineering on four measured grounds; the cart slider has an `error` callback, so a refusal here is legible and only the words are missing. **Cost:** more work than either alternative, and one constraint that is easy to get wrong — the message must describe the shopper's own **session** and must not assert that an account exists at the store being browsed, which would be the cross-tenant e-mail bridge that is yours to rule on. | NOTHING |
| J80 | `P2.5-G-03`: 81 evidence directories hold no machine-readable record and 4 under-record what they vouch for; the renders are gone and cannot be reproduced. Is "satisfied going forward, with an enumerated historical exemption" enough? | **Yes** — the 85 are already declared by name and asserted in both directions, so the exemption is an assertion rather than an intention, and a repaired directory must be pruned rather than left as an exemption outliving its reason. **Cost:** a permanent hole — 85 directories whose "0 findings" stays **attested rather than evidenced**, which nothing will ever upgrade — and the exemption must state explicitly whether the four under-recorders are inside it, since three of those four are new findings nobody has examined. | NOTHING |
| J81 | The merchant's Top Category and Top Brand cards rank by revenue **including cancelled orders**. Extend the owner's `J48` ruling to them, or declare the current behaviour the rule? | **Extend `J48`** — cancelled excluded, payment status still ignored, so the merchant's ranking agrees with the operator's. Re-measured with comments stripped: zero `payment_status`, `order_status` or `delivery_status` predicates in the computation. Declining is not the cheap option: it means approving "every order, cancelled included" as a stated definition. **Cost:** merchant-visible figures change — a different leader and every position moving, as `J48`'s own fixture measured — needing a disclosure line in both languages; and `aov` stays unresolved alongside `total_spend`. | NOTHING |
| J82 | `OPS-001` («monitor servers, databases, queues and integrations»): does it oblige a failure record for mail and SMS too, or is the payment rail enough? | **The payment rail is enough** — the reversible reading that builds nothing — **but say which legs of that rail you mean.** Payment *start* failures now write a durable row; callbacks, verification and webhooks record nothing, because the verification record is written into the SESSION and is gone at the end of the request. **Cost:** three named holes (mail, SMS/WhatsApp, post-start payment legs), and the third is the one with money behind it, so a bare "the rail is enough" would close it by a reading rather than a decision. | NOTHING |
| J85 | `KYC-002`: how often should the verification-expiry sweep run, and who runs it? | **Daily, on the application's scheduler**, beside the four commands already scheduled there — measured: `kyc:expire` is registered and appears in no schedule entry, so this is one line and invents no mechanism. **Engineering recommends nothing on whether a lapse should notify anybody**: that is a communication to a merchant about their standing and would invent a notification policy with a compliance edge. **Cost:** every deployment of this branch starts doing compliance housekeeping unprompted (a staging copy will mark its copied records lapsed); without it, the operator's review queue shows merchants as verified after their documents expired. Entitlements are unaffected either way, measured in both directions. | IMPLEMENTATION |
| J110 | `P01-D2` — *"replay of a gateway return cannot produce a second order or a second charge"* — does it cover **subscription** purchases, or only storefront orders? | **It covers plan purchases: ratify the scope engineering has already had to ASSUME.** Measured at this head, the plan-side replay guard has five call sites and the Tap rail closed on 2026-12-01 after two independent reviews — all without any ruling that D2 reaches `plan_orders`. **Cost:** four rails (CinetPay, Flutterwave, Khalti, Xendit — measured as carrying no guard) move onto **Phase 01's** acceptance path, so that set grows; and Powertranz's safety rests on a UNIQUE index proven only from this repository's migrations, never on the 2023 live table. | NOTHING |
| J111 | `GAP-441`: a merchant pays for a legacy-duration plan, gets no expiry, and is downgraded at their next login. Which of four remedies? | **(d), the one-off data decision** — you name how many live plans carry a word outside `Month`/`Year`/`Unlimited` and what each should become. Engineering recommends **against** (a), (b) and (c): each embeds a billing rule engineering would be inventing, and (d) is the shape `H1`'s second clause left room for. **Cost:** (d) cannot start without a production count nobody here may take, so the defect stays live meanwhile; and it repairs **rows**, not merchants already downgraded — whose remedy (honour, refund or re-grant) is a separate commercial choice that stays yours and must not be read as answered by this one. | IMPLEMENTATION |
| J113 | `P03-MP-01(b)`: `robots.txt` sits at the shared host root, so a per-store one is a file no crawler ever requests. Add a platform-wide `Sitemap:` line, submit per store through Search Console, or close the limb? | **Close the limb as not applicable to a path-based multi-tenant host**, with the reason recorded; option 1 stays raisable later as its own slice. The basis is a property of the web, not a preference, and the shared 24-byte file governs every tenant and the platform's own marketing site at once. **Cost:** the per-store sitemaps stay undiscoverable without Search Console, so manual submission per store remains the default operational path; and the record must say *not applicable* or a later reader counts the limb as shipped SEO. Per-route indexability is unaffected. | NOTHING |
| J83 | `GAP-381`: may a marketing email carry its unsubscribe link **before** consent enforcement is switched on? | **Keep it as built** — links appear when enforcement reaches `report`, your step 5. On the *send nothing misleading* axis this is the safer half: an **absent** link promises nothing, while a link that records a withdrawal and does not stop the mail is a false promise, and decoupling **lengthens** that window by a stage rather than removing it. **Cost:** until step 5 marketing mail carries no unsubscribe link and no `List-Unsubscribe` header at all. Whether a send may lawfully go out with no withdrawal mechanism is a **legal** view, not an engineering one; if yours is that it may not, that overrides this and option 2 is the answer. Interim posture: send no campaign while the mode is `off`. | NOTHING |
| J120 | `OrderController@store`: may the platform operator create a manual order — with a stock decrement and financial rows — inside a merchant's store on their own authority? | **Engineering recommends neither `safe` nor `proposed`, and recommends keeping `owner_decision`** as the holding classification: choosing would invent the rule about what one member of platform support may do inside a merchant's books. It is the only option that does not decide the money question in order to make a test green, and the census stays honest in both directions. **Cost:** the door stays **ungoverned** — one operator, alone, no second person and no approval record; the only mitigations are that the merchant can see the order row and reverse it. | NOTHING |
| J150 | `MARKET-005`: removing an app cascades its permission out of the merchant's **own** staff role, and a re-install does not give the merchant's assignment back. Is that «إتلاف بيانات التاجر»? | **Engineering recommends none on part 1**, because answering it defines **what counts as a merchant's own data** — the operative phrase of the whole requirement — and the behaviour is the schema's `onDelete('cascade')` rather than any recorded decision. On part 2, engineering endorses not building the record-and-restore table on a guess. **Interim posture:** the behaviour stays measured and pinned in both directions. **Cost:** a merchant silently loses their own staff grants, with no record and no notice, and experiences it as staff losing access for no reason. | NOTHING |
| J170 | `INV-007`: what does an authorised warehouse override MEAN once the sale has already sourced the units? | **Option 1, "the pick record stays a log"** — what ships, the most reversible, and it creates no new stock accounting. By pick time the units have already left, so an override there could only re-attribute between depots after the fact, which is a new behaviour rather than delivery of an existing one. **Cost:** the recorded pick and the depot allocations may disagree **permanently**, with no reconciliation path and nothing reporting the disagreement, so a warehouse figure can drift from the shelf and still look authoritative; and `INV-007`'s «تعديل مصرح به» stays undelivered — read keys with no writer. | NOTHING |

**Totals: 20 recommended on. 4 `IMPLEMENTATION`, 2 `RELEASE`, 14 `NOTHING`.** Three of the twenty
are recommendations to recommend **nothing** on a part of the question, each naming the policy that
choosing would have invented (`J120`, `J150` part 1, `J85` part 3); `J111` recommends the one option
of four that creates no commercial rule.

---

## ALREADY ANSWERED

**None of the twenty.** Every dated owner-approval block above line 320 of the package was read
first, and no id in this range appears in one: the ids settled there are `ORD-008` (and its
migration promotion), `J39` (and its four completion rulings), `I15`, `I17`, `J43`, `J31`, `J30`,
`J44`, `MARKET-003`/`J33`, `GAP-380`, `J48`, `J32`, `J27`/`SAAS-004`, `D-25`+`P05-16`, `J21`,
`P2.5-K-04`, `H1`–`H5`, `J1`…`J9`, plus `I7`, `I1`, `I12`, `EX-010` and `EX-011` resolved by
evidence rather than by ruling.

**One near miss, recorded because it is the interesting case.** `J68` *arises from* a closed
decision — `P2.5-K-04`, approved 2026-11-30 — but is not answered by it: that decision asked for *"a
permission and a policy"* on the merchant-identity door and said nothing about the limb order, which
is what `J68` asks. It is nevertheless the one entry in this range whose **state of play** has
changed since it was written, and the recommendation says so in a new dated line rather than editing
the old claim away.

---

## NOTES

### Three state-of-play claims measured as stale

Each is recorded in the package as a **new dated line**; no existing sentence was edited away.

1. **`J68` — the premise is gone.** The entry opens *"THIS IS CURRENTLY TWO RED TESTS IN THE
   BLOCKING FEATURE GATE"* and argues the platform operator is locked out of the store-identity
   door. **Refuted on 2026-12-01** (commit `992a59c56`, two lanes independently):
   `PermissionTableSeeder` calls `Utility::addNewData()`, which grants the role named `super admin`
   29 permissions **including `Edit User`**, so on a seeded database both limbs pass — measured on a
   throwaway MariaDB 10.11 by `verify-operator-edit-user-grant-on-mysql.php`, **21 checks, 0
   failures**. The **fixture** was the defect: `makePlatformAdmin()` builds a `users` row with no
   role, a state a seeded database never produces. Both fixtures now call `addNewData()` rather than
   copying its list, mutation-proved five ways, and `StorePolicy` is **byte-identical** — nothing
   was reordered and nothing was seeded. `.github/known-test-outcomes.json` declares **zero**
   expected failures and asserts that set in both directions, so neither case can be red at this
   head without the required job failing. The `Blocks:` classification therefore reads `NOTHING`
   rather than the `RELEASE` the entry's own opening implies, and the recommendation states that as
   a correction.
2. **`J110` — the stated blocker was refuted, and the guard has moved.** The entry says *"The remedy
   itself still waits on `B1`"* and names five unguarded rails. Measured at this head:
   `GuardsPlanActivation::refusePlanActivationReplay()` has **five call sites** (Cashfree, Tap,
   Paytm, Benefit, Mollie), and `TapPaymnetController`'s own docblock records the `B1` dependency as
   **false** — *"`B1` was never implicated"* — because the guard's refusal arms never call
   `assignPlan()` and its same-buyer arm calls it only when the buyer does not already hold the
   plan. The real blocker was narrower and in that file: `txn_id` was written and then overwritten
   with `''`, leaving no reference for any guard to key on. Of the entry's five rails, **Tap is now
   guarded and the other four are not** (CinetPay, Flutterwave, Khalti, Xendit — measured, zero
   calls each). This is also why the recommendation is a ratification: the wider scope has been
   applied **by inference**, and nobody ruled it.
3. **`J73` — the entry is missing the fact that decides it.** The only two in-tree **readers** of
   `newsletters` already read the **declared** column: `NewsletterDataTable::query()` filters on
   `newsletters.customer_id` for its identified/guest split, and `TableFilterMemory` records the
   same three columns. And the alternative repair is blocked on a read nobody here may take — the
   declared skip's own note says the `user_id` column's type *"was never measured"* and that closing
   it means measuring it on a restored copy, which incident #120 forbids bringing here. So of the
   two repairs the entry presents as symmetrical, only one can start.

### Claims re-measured and confirmed unchanged

`J63`'s two Paymera flash sites, built over the gateway's own `ErrorMessage` field with
`Http::post()` called without `->throw()`; `J81`'s computation at 0 `payment_status` / 0
`order_status` / 0 `delivery_status` with comments stripped by `token_get_all()`; `J85`'s
`kyc:expire` registered and present in 0 schedule entries against exactly four in
`routes/console.php`; `J111`'s `assignPlan()` understanding exactly three duration words with the
fall-through leaving `plan_expire_date` untouched; `J113`'s `public/robots.txt` at **24 bytes**;
`J150`'s `permission_role.permission_id` carrying `onDelete('cascade')`; `J170`'s two
fulfilment-stage routes present (both line citations still accurate) with no writer of either
warehouse evidence key; `J82`'s payment-start failure writing a durable row and keeping the
provider's message out of it; `J69`'s `package.json` declaring no `playwright`.

### One census caveat, in the paragraph that warns about it

`J69` states there is *"no node, npm, npx, `setup-node` or browser step anywhere in `ci.yml` —
measured, zero occurrences"*. That is **right about steps**, but a raw grep returns **2** hits, both
inside comments, and one of them is the very passage the entry quotes. Recorded because it is
`CLAUDE.md`'s census-reads-comments trap arriving inside the verification of the claim, not a defect
in the entry — a later reader re-measuring with a bare grep will think the entry is wrong.

### What I refused to recommend, and the exact policy I would have had to invent

| id | refused on | the policy choosing would have invented |
|---|---|---|
| J120 | whether `OrderController@store` is `safe` or `proposed` | **what one member of platform support may do inside a merchant's books** — a money and authorization rule. Recommended instead: keep `owner_decision`, which records the danger without asserting that one operator may act alone, and names the ungoverned door as the cost. |
| J150 | part 1 — is a lost staff role assignment «إتلاف بيانات التاجر»? | **the definition of a merchant's own data**, which is the operative phrase of `MARKET-005` and carries whatever obligations are attached to it elsewhere in the plan. The cascade is the schema's, so there is no in-tree precedent to read it off. |
| J85 | part 3 — should a verification lapse notify anybody? | **a notification policy with a compliance edge** — telling a merchant their verification has lapsed is a communication about their standing. Interim posture recommended: the sweep logs and tells nobody, as it ships. |
| J111 | the remedy for merchants already downgraded | **a commercial rule** — honour the term, refund it, or re-grant it. The recommendation deliberately picks the only one of four options that changes no billing behaviour and leaves all three remedies open. |
| J83 | whether a marketing send is lawful with no withdrawal mechanism | **a legal position on consent.** The recommendation gives the engineering-safe shape (the shorter misleading window) and states that a contrary legal view overrides it and makes option 2 the answer. |

### What was not executable here

This worktree holds no `vendor/` directory, so `tests/Unit/Governance/OwnerDecisionPackageIntegrityTest`
— the ratchet that guards the package, and a member of the **blocking** Unit suite — could not be run
from it. Its two declaration regexes were therefore applied to the edited document directly: **109
heading ids, 32 table-row ids, zero duplicates.** The additions contain no table row at all (zero
pipe characters) and no heading, so neither declaration shape can have been created by this change,
and the word that marks a closed decision appears zero times in the added lines. Whoever integrates
this should still run that class in a worktree that has dependencies installed; this is a measurement
of the assertion's input, not of the assertion.
