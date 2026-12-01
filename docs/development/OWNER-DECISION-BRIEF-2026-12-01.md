# Owner decision brief — 2026-12-01

**What this is.** The owner asked for *one concise consolidated decision package* giving, per
decision: the ID, the exact unresolved question, the available options, a recommended choice, the
consequences of that choice, and whether it blocks implementation or only release.

**What this is NOT.** It is not a new decision register. `OWNER-DECISION-PACKAGE.md` remains the
authoritative record and every row below points into it; nothing here is new, and no option has been
invented — each is quoted or summarised from that file's own entry. Decisions already taken are
absent by design: **J17, J20, J21, J27, J31a, J32, J39, J48, J69, J70, J71, J72, J73, J74** and the
rest of the DECIDED batches are closed and must not be re-asked.

**Standing rule this brief obeys.** Engineering does not invent financial, commercial, legal,
consent or authorization policy. Where an option would do that, the recommendation says so and the
work stays unbuilt rather than guessing.

**Nothing below is blocking the lanes that are running now.** Seven implementation lanes are working
requirements that need none of these answers. This brief exists so that the work which *is* waiting
stops waiting, not to pause anything.

---

## A. The four that block Phase 06 implementation outright

These are not "release polish". In each case the mechanism is **built, tested, and inert**, and the
blank is the owner's.

### A1 · `J31` — KYC: which identity documents, and what does a lapse cost?

| | |
|---|---|
| **Exact question** | Which identity documents are required, per subject type **and** per authority; what validity period each carries; who may approve beyond "the platform operator"; and what happens when one lapses. |
| **State today** | `config('kyc.document_kinds')` ships **empty**, and an empty list **refuses every upload**. So no merchant can be verified at all. A lapse costs **nothing** — measured and asserted. Nothing in the product depends on a verification: no payment method, no plan. |
| **Options** | (a) Name the document set now, with validity periods, and leave lapse consequences at nothing. (b) Name the set **and** attach a consequence to a lapse (which is a commercial decision about restricting selling). (c) Keep KYC inert for this release and record it as owner-approved deferred. |
| **Recommended** | **(a)**, with the lapse question split off. It unblocks the whole family for the smallest possible commitment, and `KYC-003` already separates authorities structurally (unique on `(store_id, authority)`, `authority ∈ {store_syria, payment_provider, government_licence}`), so naming Store Syria's own cells does not commit the other two. |
| **Consequence of (a)** | Merchants can be verified; the screens stop being decorative. Nothing starts restricting anyone, because no product behaviour depends on verification yet — that stays a separate, later decision. |
| **Blocks** | **IMPLEMENTATION.** Every KYC surface is unreachable until the list is non-empty. |

### A2 · `J30` — Support access: enforce at the door, and three numbers

| | |
|---|---|
| **Exact question** | Whether to enforce support access at all, plus three values: grant duration (placeholder 1440 min / 240 emergency), the scope set (five, derived from existing permission families), and the approver count (placeholder 2). |
| **State today** | The mechanism is complete and both modes run in CI. `support_access.enforce` ships **`false`**, because `true` against an empty grant table would refuse **every** support login on first deploy, and the merchant consent screen is not built. |
| **Options** | (a) Measure first, then enforce — enforcement being off is **not silent**: every ungranted support login already writes a `support_access_ungranted` row, so the size of the gap is countable before you commit. (b) Enforce now and build the consent screen under time pressure. (c) Leave it off and record it as deferred. |
| **Recommended** | **(a).** This is also the already-recorded engineering position ("measure first then enforce", 2026-11-30). It costs nothing and turns a guess into a count. |
| **Consequence of (a)** | You get a real number for how many support logins would have been refused, before any support engineer is locked out. The decision on the three values then rests on evidence. **One caveat worth knowing before you settle `2`:** the `emergency` path authorises a cross-tenant reach with **no merchant involvement at all**, and its entire strength is "two distinct eligible operators, neither of them the grantee" — so what that number buys depends on how many eligible operators exist. |
| **Blocks** | **IMPLEMENTATION** of the consent screen; **RELEASE** of the enforcement itself. |

### A3 · `J42` — Alerting: five values, and nothing alerts anybody today

| | |
|---|---|
| **Exact question** | Five values: incident **thresholds** (queue depth, oldest waiting job, failures per hour, disk used, connections in use), **recipients** and channel, whether any severity carries a **response commitment**, whether a merchant ever **sees** a platform incident, and **retention**. |
| **State today** | Incidents, an append-only event trail, a declared state machine and two operator screens all ship. `PlatformIncidentPolicy::isAlertingConfigured()` returns a hard-coded `false` **and a test asserts that it does**, so the day somebody wires an alert the screens that say "nothing alerts anybody" go red rather than quietly lying. The policy file is asserted to contain **no numeric literal at all**, so no threshold can arrive by accident. Retention today is **for ever, by default**. |
| **Options** | (a) Answer all five now. (b) Answer thresholds + recipients only, and record response targets, merchant visibility and retention as deferred. (c) Ship with alerting off and record the whole family as deferred. |
| **Recommended** | **(b).** Thresholds and recipients are what make the feature exist; the other three are commitments to merchants (a response time in a label is a promise) and are safer taken deliberately and late than quickly. |
| **Consequence of (b)** | Operators get alerted. No response-time promise is made to anyone, and retention stays "for ever" until you choose — which is a cost, not a neutral default. |
| **Blocks** | **IMPLEMENTATION.** A threshold invented by engineering would become the platform's definition of "broken", which the standing rule forbids. |

### A4 · `J44` — The text of five public policies

| | |
|---|---|
| **Exact question** | The words of terms of service, privacy notice, acceptable use, billing-and-refunds, and customers'-data handling. |
| **State today** | `PlatformContent::LEGAL_DOCUMENTS` carries all five marked `owed => true` with **no built-in copy**. The editor, the public page and the operator-only write guard all exist and are tested. |
| **Options** | (a) Supply the five texts. (b) Supply a subset and name which are deferred. (c) Obtain them from counsel. |
| **Recommended** | **(a) or (c).** Engineering cannot draft these: the words bind the business. This is the clearest case in the whole package of a blank only the owner can fill. |
| **Consequence** | Until they exist the public pages render an empty policy, which for a live SaaS is a legal exposure rather than a cosmetic gap. |
| **Blocks** | **RELEASE.** No engineering work waits on it. |

---

## B. The money decision that today's work made sharper

### B1 · `J23` — Should a Benefit/Tap return be refused when the charged amount does not match?

| | |
|---|---|
| **Exact question** | When a verified provider reports a captured charge whose amount does not match the plan's server-owned price, should the activation be refused? |
| **Why it is sharper today** | `GAP-440`'s **free-activation** arm and its **replay** arm were both closed on 2026-12-01 (the replay half at integration today, after two independent reviews refuted the stated reason for deferring it). What is left on that rail is exactly this: the charge is verified `CAPTURED` but bound to **neither the plan nor the amount**, so a merchant who really pays for the cheapest plan can present that charge once and name the dearest. `J23` is now the only thing standing between a verified charge and plan substitution. |
| **What changed in the argument** | The handler used to defer this because *"the unit Tap posts back cannot be established from this environment"*. That was refuted from inside the same file — `planPayWithTap()` sends `'amount' => $price` in major units from the same computation. So the unit **is** known. The honest reason to defer is narrower: per-currency rounding, and a BHD store carrying **3 decimals**, which means a blind comparison can refuse a payment that really moved. |
| **Options** | (a) Refuse on any mismatch. (b) Refuse only when the charge is **less** than the price, with a currency-aware tolerance. (c) Record the mismatch and activate anyway. (d) Leave unbound and accept substitution. |
| **Recommended** | **(b).** It closes substitution (the attack is always "pay less, claim more") while never refusing an overpayment or a rounding artefact. (a) risks refusing real payments on a live integration, which is the worse failure. |
| **Consequence of (b)** | Substitution stops. A tolerance has to be stated per currency, and getting it wrong refuses a genuine payment — so the number is the whole decision, not a detail. |
| **Blocks** | **IMPLEMENTATION** of the last open half of `GAP-440`. Nothing else waits on it. |

**Also open on the same rail, recorded rather than fixed, and NOT asking for a decision yet:** the
Tap secret key is the platform operator's single setting row, so any captured charge in that one
account verifies for any caller — the new replay guard binds a *spent* charge to its buyer, but an
unspent one is bounded only by being unguessable.

### B2 · `J57`, `H4`/`GAP-255` — COD cash, and stock credited for goods in transit

| | |
|---|---|
| **Exact question** | `J57` (`P04-COD-01`/`GAP-400`): a COD order can be marked Paid with **no cash recorded**, and doing so credits the store wallet. The adjacent `H4`/`GAP-255` is the same family: a cancelled order credits stock for a parcel that is still in transit. |
| **State today** | Detection is implemented. The remedy is a cash/collection/shipment policy. |
| **Options** | Recorded per entry; all of them are statements about when cash is deemed collected and when goods are deemed back. |
| **Recommended** | **None offered.** This is cash policy, and the standing rule forbids engineering inventing it. The transfer directive says the same: *"Do not invent cash, collection, shipment or refund policy."* |
| **Consequence** | Until answered, a merchant's wallet can be credited for money nobody has recorded collecting, and stock can be credited for goods nobody has recorded receiving. |
| **Blocks** | **IMPLEMENTATION** of the remedy only. Detection ships and all unrelated commerce work continues. |

---

## C. Phase 2.5 — five decisions, all of them acceptance rather than engineering

Phase 2.5's residual is almost entirely "a person must look", and no measurement substitutes.

| ID | Exact question | Options | Recommended | Blocks |
|---|---|---|---|---|
| `J51` | **80 golden images over 20 surfaces** are capturable and **asserting nothing**: the suite's 80 skips are all golden cases, skipping because no reviewed baseline exists. Only the owner can release them as the baseline. | (a) release as baseline (b) re-capture first (c) leave unasserted | **(a)** — the capture pipeline was executed end to end on 2026-12-01 (`flutter test --tags golden --update-goldens`, exit 0, 80 PNGs written; with baselines present the compare run is 91 passed / 0 skipped against 80 skipped without). Leaving them unasserted means the next visual regression is invisible. The images were then **deleted**, because releasing a baseline is this decision. | RELEASE |
| `J77` | `P2.5-B-02`: accept the existing merchant-admin captures, or re-capture? **The terms have changed** since they were taken. | (a) accept as-is (b) re-capture under current terms | **(b)** if the changed terms affect what the captures show; the entry states what changed | RELEASE |
| `J79` | `P2.5-F-03`: the "no emojis as interface icons" rule has **one conditional exception**. Record it, or drop the flag? | (a) record the exception (b) drop the rule's flag | **(a)** — an unrecorded exception is how a rule decays | RELEASE |
| `J80` | `P2.5-G-03`: 85 evidence directories **cannot** be made to satisfy the rule. Is "satisfied going forward" satisfied? | (a) accept going-forward (b) require retrofit | **(a)** — retrofitting 85 historical directories buys nothing a reader needs | RELEASE |
| `J59` | 4,293 controls are below the 44px touch target, **656 of them below WCAG's own 24px floor**. | (a) fix the 656 only (b) fix all 4,293 (c) accept with a recorded caveat | **(a)** — the 656 are a real WCAG failure; the remaining 3,637 are a design-density preference | IMPLEMENTATION of the fix |

---

## D. Phase 01 — what is still owed, and none of it is engineering's

| ID | Exact question | Recommended | Blocks |
|---|---|---|---|
| `E3` | The security attestation's **human checklist**. It requires a person to work `.github/SECURITY-DIFF-REVIEW.md` and put the marker on its own line in the PR description. | A person does it. **Adding it from automation would be a falsified security approval** and must not happen. The workflow listens for `edited`, so it re-runs on a description change with no commit needed. | RELEASE |
| `P01-G9` | Human acceptance of every surface built. | A person looks. | RELEASE |
| `GAP-030`/`GAP-050` | `APP_KEY` is in git history and unrotated, so `Crypt::encrypt()` is an encoding and not a control. Rotation needs owner authorisation. | Authorise rotation, with the re-encryption plan the entries carry. | RELEASE |
| `#120` | The exposed database dump. Unresolved security incident. | Owner-coordinated. **Engineering must not open the dump** and no UI work remediates it. | RELEASE |
| `P04-FIN-04`, `D-N40` | Need a **restored production copy**, which incident #120 forbids bringing into this container. | Stays blocked; not engineering's. | RELEASE |

---

## E. Three questions whose answers would each discharge a tracked requirement in one sentence

Cheapest value in the package.

| ID | Question | Why it is cheap |
|---|---|---|
| `J112` | `P03-MP-01(a)`: `hreflang` for Arabic and English, when **one URL serves both languages**. The store's language is a **cookie**, so every alternate would point at the same URL and a crawler with no cookie sees only the default. | Three of its four options **change a published public URL contract**, which is why engineering may not pick. Renumbered today from `J82` at integration (id collision). |
| `J113` | `P03-MP-01(b)`: `robots.txt` sits at the **shared host root** across every store and the platform's own site, so `{slug}/robots.txt` is a path no crawler requests. | Same renumber. Either answer is one sentence. |
| `J110`/`J111` | Whether "replay of a gateway return" covers **subscription** purchases as well as storefront orders (`J110`); and which remedy for a merchant who pays for a legacy-duration plan, gets **no expiry**, and is downgraded at next login (`J111`, `GAP-441`). | `J110` settles the scope of a control that is otherwise applied by inference. `J111` is a live money defect with a named, bounded population. |

---

## E.1 · One figure in this brief was corrected after it was written

**`J51` said "80 golden images" when it was first written, and the surface count was the part that
mattered.** Measured 2026-12-01 on the Flutter repository: the committed
`test/golden/goldens/README.md` promised *"the eight PNG files"* and carried a two-surface table,
while the suite renders **80 images over 20 surfaces**. That README is the only route-1 artefact a
PERSON reads, and its step 2 is *"look at every image"* — so **a reviewer who stopped after the
eight they were promised would have shipped seventy-two unreviewed**. The README is corrected and
guarded by a test that was driven RED against the stale set first.

Recorded here rather than silently fixed, because the understated figure had already reached this
brief: the size of what `J51` asks you to review is ten times what the artefact described.

---

## F. What engineering is NOT asking

Stated so the list above is not read as larger than it is.

* **No blanket approval** of unresolved business or financial decisions is sought, and none would be
  accepted as one.
* **J33** (the marketplace's commercial model) is **not actionable by the plan's own words**, which
  make it conditional on an approval that is nowhere in the repository. It is not in this brief.
* **J36, J38, J45, J46, J47, J53, J55, J56, J58, J61, J62** and the other scope-and-mapping
  questions are real but block nothing that is running. They are in the full package.
* Anything already decided is closed. The transfer directive's instruction — *"Do not ask questions
  the owner has already answered"* — is why the DECIDED batches are not restated here.

---

## Where each entry lives

Every row above is a pointer. The full text, with the measured evidence behind each state-of-play
sentence, is in `docs/development/OWNER-DECISION-PACKAGE.md` under the same ID. Where this brief and
that file disagree, **that file is authoritative** and this one is stale.
