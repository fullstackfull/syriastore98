# REC-RANGE-4 — recommended answers for the 27 decisions declared as single table rows

**Date:** 2026-12-02 · **Lane:** recommendation lane 4 · **Branch:** `claude/wip3-rec4`

**What this file is.** The owner's instruction of 2026-11-25 §9 asked for every genuinely unresolved
owner decision in one package **with a recommended answer for each**. 119 decisions in
`docs/development/OWNER-DECISION-PACKAGE.md` are genuinely open — a figure measured for the
consolidation task and **relayed here, not re-measured by this lane**. **27** of them are declared as
single table rows rather than as their own `###` sections, which is why earlier passes over the
document missed them; that set I did verify, row by row, against the package. This file supplies the recommendation for those 27. It is grafted into the
package by the integrator; **nothing in the package was edited to produce it.**

**The scope is exactly:** section I's rows `I2`, `I3`, `I4`, `I5`, `I6`, `I8`, `I9`, `I10`, `I11`,
`I13`, `I14`, `I16`, `I18`, `I19`; and section J's table rows `J1`…`J13`. `I1`, `I7`, `I12`, `I15`
and `I17` are closed and are not recommended on.

**A recommendation is not an approval.** Only a dated `DECIDED` block in the package is an answer.
Each block below gives five things: the question in one line, the recommended answer, why, the
consequence *including the cost*, and what the answer unblocks.

---

## The standing rule this file obeys, and where it bites

Engineering does not invent financial, commercial, legal, consent or authorization policy. That is
the rule at the top of the package and the owner restated it in the transfer directive (*"Do not
invent cash, collection, shipment or refund policy"*). This set is unusually dense in exactly that,
so where an option would invent policy the recommendation takes one of two shapes, **both of which
are real recommendations**:

* **the most reversible option that creates nothing new** — named, with what stays unbuilt; or
* **"engineering recommends none, because choosing would invent &lt;the named policy&gt;"**, followed by
  the smallest safe interim posture, and the statement that the choice remains the owner's.

**Six rows take the second shape** and they are named together in `NOTES` so they are not lost in
the list: `J1`, `J7`, `I11`, `I13`, and the *whether* halves of `J6` and `J2`.

---

## A FINDING ABOUT THIS SET, BEFORE THE RECOMMENDATIONS

The package has a heading *"Already decided — do not re-ask"* whose second sentence reads
*"`J1`…`J9` are recorded in section J's table with their reasoning."* Section J's table has four
columns — `| id | row | the question | why it is yours and not engineering's |` — and the fourth is
**the reason each decision is the owner's, not a decision.**

**Measured 2026-12-02**, searching every Markdown file under `docs/` for each of `J1`…`J9` beside a
decision marker (`DECID`, `APPROV`, `ANSWERED`, `CLOSED`, "owner answered"): **not one of the nine
carries a decision marker anywhere.** The only hit is that sentence itself, at
`OWNER-DECISION-PACKAGE.md:312`. Under that heading a reader closes nine open decisions, **six of
which are money.** The integrator is correcting the sentence; this file supplies what the correction
exposes — these nine have never had a recommendation put to anybody.

**Only one of the 27 turns out to be genuinely closed:** `J13`, by the *DECIDED 2026-11-30 (batch
six)* block. It is recorded under `ALREADY ANSWERED` below and not recommended on.

---

# Section I — scope questions that block a NOT-IMPLEMENTED requirement

Package lines 705–724. Section I's own preamble divides these into two kinds: `I1`–`I5` are blocked
because *the original text is lost*, `I6`–`I11` have a recoverable requirement with a genuine product
or commercial choice inside it. **That division is the single largest stale premise in this set.** The
master plan was recovered verbatim into this repository on 2026-11-16 — nine days before section I was
collected — and `J50` records the same correction for its own limbs. Four of the rows below rest on
"the text is lost" and I measured each against `docs/development/master-plan/`. Two are refuted.

---

## I2 — what does the word "channels" mean in the Decision Register?

*(`P04-CH-01`, `GAP-119`)*

**Recommended answer.** No new definition is needed. Adopt the recovered plan's **§04-G
"القنوات والتكاملات التجارية"** as the meaning, and re-key `P04-CH-01` onto `CHAN-001`…`CHAN-004` at
**family level**, measuring it against that section's five verbatim obligations. The row states no
alternatives, so this is the smallest and most reversible answer available: it adds no requirement and
invents no scope.

**Why.** **Measured 2026-12-02 — the row's premise is refuted.** The row says both the meaning *and*
any work against it are *"unrecoverable here"*. `MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-G carries the
decision ids `CHAN-001 إلى CHAN-004` and five obligations verbatim: a central catalogue with
per-channel visibility, publication and pricing rules; governed two-way sync with clear data
ownership; conflict detection; importing external orders without duplication; and isolating
not-ready integrations so they cannot stop the store. `DECISION-ID-REGISTER.md:408` classifies the
family as **FAMILY-LEVEL ONLY** — five bullets against four ids, so no per-id pairing is derivable —
and says in terms: *"The family's obligations are recovered in full; which id carries which is not."*
So the meaning is recovered; only the pairing is not.

**Consequence, and the cost.** Engineering is unblocked on `P04-CH-01`'s *meaning* at no cost — but
what it is unblocked to build is five substantial Phase 04 obligations, none of which exists, the
largest being governed bidirectional sync with conflict detection. **This answer therefore converts a
scope question into a schedule, and the schedule is not small.** What stays unavailable is a *per-id*
completion claim: because the pairing is not derivable, `CHAN-001`…`CHAN-004` can only ever be
reported at family level, so any future "`CHAN-003` is complete" statement would be invented. Say
family-level in the traceability row rather than splitting the five bullets across four ids by guess.

**Blocks:** NOTHING — the block this row describes was already lifted on 2026-11-16 and nobody noticed.

---

## I3 — resupply the definitions of commerce end-to-end journeys A, B, D, E and F

*(`P04-P9-01`, `GAP-145`)*

**Recommended answer.** The row asks you to resupply a list and states no alternatives. The smallest
and most reversible answer is **not to resupply anything invented, and instead to record the five
unnamed journeys as an owner-authorised exception, explicitly provisional** on the Phase 04 directive
surfacing. If you still hold that directive, supplying it reopens them at near-zero cost, because the
harness pattern already exists.

**Why.** **Measured 2026-12-02 and NOT stale.** The lettered list came from a Phase 04 owner directive
that is not in this repository: `PHASE-04-FINAL-REPORT.md` records *"the lettered list came from an
owner directive that is not in this repository, and five of the six letters have no definition anybody
can recover."* The recovered master plan does not carry them either — a search for رحلة / "journey"
across both plan files returns only مرحلة ("phase"), which shares the letters. **Journey C is the one
exception and it is already covered:** it is the concurrent-checkout oversell case, and
`tests/Feature/Journeys/` runs 32 tests / 417 assertions with a MySQL harness beside it.

**Consequence, and the cost.** `P04-P9-01` must be reported as met at **1 of 6**, and the five must
carry a disposition grounded in *your* decision — CLAUDE.md §4.1 is explicit that an engineering
report deferring something is not a deferral, so engineering cannot close them by writing them off.
The cost of the exception is that Phase 04 has no end-to-end acceptance evidence for five of its six
named journeys, and a phase cannot be accepted on evidence that does not exist; the cost of the
*alternative* — letting engineering invent five journeys under a real requirement id — is worse, and
`P04-P9-01-REACHABILITY-AND-JOURNEYS.md` already says so: *"putting a fabricated scope under a real
requirement id is worse."*

**Blocks:** RELEASE — Phase 04 acceptance, not any implementation.

---

## I4 — what do the platform words "controls" and "operations" cover?

*(`P06-04`, `GAP-177`)*

**Recommended answer.** **No answer is required from you.** Rule the mapping instead: `P06-04`
*"controls, operations"* → **§06-H `CTRL-001`…`CTRL-004`** and **§06-D `OPS-001`…`OPS-003`**, and
measure against those verbatim texts. That is the smallest answer and it creates nothing.

**Why.** **Measured 2026-12-02 — the row's premise is refuted, and this was already known inside the
package.** The row says these are *"two words in a derived summary with no original behind them"* and
that inferring scope would be engineering inventing the requirement. The recovered plan specifies
both. §06-D *التشغيل والمراقبة* (`OPS-001 إلى OPS-003`) carries three obligations verbatim: monitor
servers, databases, queues and integrations; real resource measurements; incident, alert and
diagnostic management. §06-H *التحكم بالمنصة* (`CTRL-001 إلى CTRL-004`) carries four: feature
enablement by plan, store and pilot group; gradual rollout and safe stop; public policies,
maintenance announcements and a change log; and do not delete a feature's data merely because its
availability was switched off. `J50` withdrew this limb **the same day it was raised**, stating the
words *"were true when written and stopped being true on 2026-11-16"*, and `J72` records that
`GAP-174`'s re-keying was **executed on 2026-12-01** — all seven `OPS`/`CTRL` requirements now have
their own traceability rows naming the Arabic obligation each is measured against.

**Consequence, and the cost.** Nothing to build under this answer and nothing is deferred by it. Two
costs are real and both are bookkeeping. First, `P06-04` still reads `NOT IMPLEMENTED` while every
requirement it stands for is tracked separately and several are partly verified, so **the published
figures count the same obligations twice** — that is `J72`'s open counting question, not this row's,
and it should be taken together with this one. Second, the obligations themselves are not all built:
`J42` (alerting — *"nothing on this platform alerts anybody"*) is one of the three `OPS` rows, so
answering I4 makes a real gap visible rather than closing one.

**Blocks:** NOTHING.

---

## I5 — official-website content: accept code-owned marketing copy, or schedule a managed-content path?

*(`P03-C-05`, `GAP-104`)*

**Recommended answer.** **Schedule a managed-content path** — the row's second alternative — and build
it by extending the existing WorkDo LandingPage rather than by adding a second CMS.

**Why.** The approved amendment already constrains this and the row does not cite it. **Addendum B** of
`MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` ("Official Website and Documentation Centre inside Phase
03") states: *"Existing WorkDo LandingPage is the starting point: assess and extend it rather than
creating redundant CMS or landing engines"*, and requires *"content administration and permissions"*
for the documentation centre. The second reason is `J44`: the owner ruled on 2026-11-30 that the five
public policies *"Keep them owed, block release on them"*. **Code-owned copy makes every policy
correction a code deployment**, which is the worst possible publication mechanism for text whose words
bind the business and which the owner has just made a named release blocker.

**Consequence, and the cost.** This is real Phase 03 work that nobody has scheduled, on a surface the
owner's own plan says must not be rebuilt — so the extension has to be host-side or first-party,
because `packages/workdo/` must not be edited as a shortcut (CLAUDE.md §2; only `LynomiaChat` is
first-party). And it **supplies no words**: `J44` stays the blocker on the five legal documents and the
contact details whichever way this goes, so this answer buys the *publication surface* and not the
content. The cheaper alternative's cost is the one to weigh against that: code-owned copy ships
sooner and makes the owner's own text hostage to a release train.

**Blocks:** IMPLEMENTATION — `P03-C-05`, and the publication surface `J44`'s five policies will need.

---

## I6 — are gateway refunds in scope?

*(`P04-P6-05`, `GAP-141`)*

**Recommended answer.** **Not in scope now — defer it explicitly, as a recorded owner decision**, in
exactly the shape `MARKET-003`/`J33` took on 2026-11-30 (*"Defer it explicitly, as a recorded
decision"*). That is the most reversible answer and it creates nothing.

**Why.** The row's own measurement is the argument: building gateway refunds needs provider
credentials, so **verification stays externally blocked even once built**. `GAP-141` says the same
(*"building them needs provider credentials, so VERIFICATION would be externally blocked even once
built"*), and Phase 02's `E13` records the identical blocker independently. An unverifiable money path
on a refund rail is the worst combination available: the one place where "it compiles and the tests
pass" is furthest from "it moves the right amount".

**Consequence, and the cost.** The cost is operational and must be named in the deferral rather than
hidden by it: `D-15` condition 6 keeps **refusing every gateway-collected payment** at the refund door,
so a merchant who must refund a card payment does it out of band in the gateway's own console, and the
platform holds no record of it. That means `orders.final_price`, the merchant's wallet and the
settlement figures all stay at the pre-refund amount for a refund that really happened — a reporting
divergence that grows with volume and that no in-product report will ever show. If that is
unacceptable, the answer is "in scope", and then it needs provider credentials, an independent
financial review, and an accepted verification gap.

**Blocks:** NOTHING once deferred — the deferral *is* the disposition. IMPLEMENTATION if the answer is
"in scope".

---

## I8 — scope storefront SEO, and assign it to a phase

*(`P03-MP-01`, `GAP-117`)*

**Recommended answer.** **The phase half needs no answer — the plan already assigns it.** Take the
recovered plan's **§03-B** final bullet as both the scope and the phase: *"تحسين SEO والفهرسة والأداء
والصور والبيانات المنظمة"* — improve SEO, indexing, performance, images and structured data — under
`CUST-001`…`CUST-008`, Phase 03. Of the five artefacts the row lists, **four follow from the plan's own
two words** (sitemap, robots and canonical are *الفهرسة*/indexing; structured data is *البيانات
المنظمة*), and **hreflang ar/en is the only genuine addition** — so that is the one item needing a yes.
Recommend yes on it, because the product is bilingual by requirement and hreflang is what tells a
search engine so.

**Why.** **Measured 2026-12-02.** The row says this is *"an owner-approved Phase 03 scope item the
execution plan omitted"* and asks you to assign it to a phase; the plan assigns it in §03-B and
Addendum B separately requires SEO on *every* official-site page. So "which phase" was never open —
only the artefact list was, and most of it is derivable from the approved text rather than from a
preference.

**Consequence, and the cost.** `GAP-118`'s per-store meta half is under way; the rest is an unscheduled
Phase 03 slice. The cost is of a kind nothing else in this set has: **canonical tags and a sitemap on a
multi-tenant storefront change what search engines index for every store at once, and the effect is
outside the product and slow to reverse** — once a canonical is crawled, undoing it is weeks of
re-crawl, not a revert. So this slice needs a staged rollout and a real browser capture per theme, not
a flag flip. hreflang additionally assumes every store serves both languages at stable URLs, which has
not been measured here and should be before it ships.

**Blocks:** IMPLEMENTATION — `P03-MP-01`.

---

## I9 — should the theme editor's saved section ordering drive the storefront at all?

*(`P03-B-06`, `GAP-099`)*

**Recommended answer.** **Yes — keep it driving the storefront.** This is now the shipped behaviour,
so "yes" is the answer that creates nothing and "remove the control" is the answer that changes
something.

**Why.** **Measured 2026-12-02 — the row's state of play is stale, by one day.** The row (collected
2026-11-25) says the control *"still changes nothing a shopper sees"*, which is the whole basis for
considering its removal. `docs/development/phase-3/PHASE-03-SECTION-ORDERING-STOREFRONT-CONSUMPTION.md`
is dated **2026-11-26** and its title is *"the storefront now renders the merchant's saved section
order"*; `app/Support/Theme/StorefrontSectionOrder.php` exists and `themes/stylique/views/main_file.blade.php`
consumes it. `I18`, written later, states the corrected position in its own first sentence (*"The
storefront now honours a saved ordering, so the control works"*) — so **the two rows in this one table
contradict each other**, and a reader taking `I9` at face value would be ruling on a control that does
nothing when in fact it paints shops.

**Consequence, and the cost.** Confirming "yes" costs nothing and removes a live question. The real
residual is not this row but `I18`: a merchant can reorder only **5 of 9** top-level sections on
stylique and **6 of 9** on techzonix, and greentic declares no orderable page at all — so the control
drives the storefront *partially*, and a merchant who reorders expects more movement than they get.
Ruling `I9` "yes" without ruling `I18` leaves that mismatch in place.

**Blocks:** NOTHING.

---

## I10 — name a documentation owner and the documentation release process

*(`P03-D-04`, `GAP-107`)*

**Recommended answer.** The row states no alternatives. The smallest and most reversible answer is
**appoint the platform operator as documentation owner, and make the release process the editorial
screen's existing draft → published transition.** It names the role the built mechanism already has
and adds no new one. (`I19` asks the same question with three more parts; the two should be answered
together, and the answer here is `I19`'s first part.)

**Why.** The row's own words: *"Working documentation exists; an editorial workflow does not"*, and
*"who drafts, who reviews the Arabic, who approves, how a change reaches production is an
organisational answer, not a code change."* The mechanism is built and enforced — drafts are invisible
to readers on all four read paths, every article must declare a recognised status in both locales, and
the operator gets an editorial screen with preview. **What it lacks is people, and only one role
already holds the door.**

**Consequence, and the cost.** Say the cost plainly rather than present this as free: one person
becomes a single point of failure for both languages, and **a drafter who is also the Arabic reviewer
is not an independent review** — which is the thing a review process exists to provide. If the Arabic
must be reviewed by somebody other than the person who wrote it, this answer does not deliver that and
`I19`'s delegation part has to be answered yes instead, which costs a permission seeded in
`Utility.php::$arrPermissions`.

**Blocks:** RELEASE — `P03-D-04` cannot be closed without a named owner. No implementation waits.

---

## I11 — may merchants configure payment gateways from the Flutter admin app at all?

*(`P06-07`, `GAP-180`)*

**The row's question cell reads only *"Stated on the row"*, which states nothing, and `GAP-180`'s own
cell is equally circular (*"The product decision and the work behind it"*). The question above is
recovered from `J50`, which restates `P06-07` in full.** That recovery is the only reason this row is
answerable at all, and it is recorded in `NOTES`.

**Recommended answer.** **Engineering recommends none, because choosing would invent the policy on who
may configure a payment gateway and from which device.** That is financial configuration, which the
standing escalation rules reserve to you, and the row says exactly that. **The smallest safe interim
posture** is the shipped one: leave the six Flutter files as they are — **815 lines, 100% commented
out, 0 live** — so no financial configuration is exposed from the app, and do **not** record the Phase
2.5 deferral as owner-approved, because `J50` found no evidence that you approved it. The choice
remains yours.

**Why.** Reviving those editors exposes COD, Stripe and bank-transfer configuration to whoever holds a
merchant's phone, on a client whose Sanctum tokens never expire and have no refresh path
(CLAUDE.md §1). Either answer is policy: "yes" decides that gateway credentials and collection
settings are phone-editable; "no" decides merchants may not self-serve them at all. Neither is
engineering's.

**Consequence, and the cost.** `J50` calls this *"the largest open scope question in the project"* and
says it has never been put to you. The interim posture's cost is threefold: **three Phase 06
requirement rows stay `NOT IMPLEMENTED`**; 815 lines of dead code stay in the app repository where a
future reader may revive them believing the deferral was approved; and the Phase 2.5 row keeps a
disposition CLAUDE.md §4.1 does not accept (*"an engineering report deferring something is not"* an
owner decision). If the answer is **no**, `J50`'s own consequence applies — the six files should be
deleted rather than left commented out, and the Phase 2.5 row re-dispositioned as **declined** rather
than deferred. If **yes**, it is a Phase 06 slice with an independent financial review attached.

**Blocks:** IMPLEMENTATION — `P06-07`.

---

## I13 — decide the shipping cost arm from `calculation_type`/`shipping_requires` instead of from three hardcoded English method names?

*(`P04-P8-02`, `GAP-262`)*

**Recommended answer.** **Engineering recommends none, because choosing would invent pricing policy —
specifically whether a shipping method whose name the code does not recognise charges the shopper or
ships free.** The row says it in terms: *"starting to charge shipping that is not being charged today
is a price change, which the standing rules reserve to you."* **The smallest safe interim posture** is
the shipped one, unchanged: both doors stay exactly as they are, both pinned by tests, with the
existing assertion that fails if they ever converge — and **neither is "tidied" toward the other**,
because tidying either way silently picks the price. The choice remains yours.

**Why, measured 2026-12-02 and confirming the row.** The web door knows three literal English names —
`CartController.php:817` `'Delivery Syria'`, `:868` `'Flat Rate'`, `:878` `'Local pickup'`. The
storefront API door knows **two** — `Api\ApiController.php:6722` `'Flat Rate'`, `:6727` `'Local
pickup'` — and its `else` branch assigns `$charge_amount = $shipping_method->cost`, which is why the
two doors disagree about the same merchant's row: the row's measurement of `0.00` on the web and the
configured `25.00` on the API is reproduced by the code shape. The zone form's method control is a
`tagsinput` with no `in:` rule, so the name is free text, and **every method named in Arabic falls
through the web door** — on a bilingual product that is the ordinary case, not an edge case.

**Consequence, and the cost.** This posture's cost is the largest in section I and it is being paid
today: a merchant whose method is named `استلام من المتجر` **collects no shipping on the web**, keeps
collecting it in the app, and the same basket therefore totals differently in the two clients. The
merchant is not told. Correcting it is a price *increase* for every such store, which is why it is
yours; and note the asymmetry the corrected input established — *"merchants would start charging what
they do not charge today"* is true of the web door and **already false of the API door**, so one of the
two is already charging what the other refuses to. One thing engineering could do without touching a
price, offered as my suggestion and **not** as an option the row states: make the method form disclose
that an unrecognised name ships free, so the behaviour stops being silent while you decide.

**Blocks:** IMPLEMENTATION — `P04-P8-02`.

---

## I14 — which entitlement states may the finance door accept: may a merchant declare `cancelled` or `refunded` by hand?

*(`P05-01`, `GAP-149`; carried as `D-N43` in the Phase 05 register)*

**Recommended answer.** **Option (a) — leave the pair engine-written, as today.** Named from
`D-N43`'s own three options: (a) leave them engine-written; (b) admit them to the dropdown; (c) admit
them behind a separate permission and a mandatory reason, as a reconciliation override. (a) is the
most reversible and the only one that creates nothing. **`D-N43` itself records "No recommendation --
this is a finance rule", so take this as a recommendation to make no change, not as a finance
ruling.**

**Why.** `cancelled` and `refunded` are written by `OrderEntitlementReversal` (`P4-F124`, `P4-F127`),
and `P5-FIN-3` already settled that **a refund REQUEST is not a refund COMPLETION**. Option (b) would
let the finance screen declare a completion the refund engine never recorded — i.e. contradict a
shipped financial decision from a dropdown. Option (c) invents a reconciliation-override concept,
with a new permission, that nobody has asked for. The duplication that made this risky is already
gone: the offered set, its labels and the validator all read `EntitlementStateLabel::selectable()`,
so whichever answer comes back is **one edit to one list**.

**Consequence, and the cost.** `P05-01` asks for those states to be *"admitted to the finance screens
**and validators**"*. The screen half shipped — all six states have a tone and a label, and a state
the form cannot offer renders as a disabled selected option so the merchant reads the truth. **The
validator half does not, and this answer keeps it that way, so `P05-01` must be reported as HALF met
and not closed.** The operational cost: a merchant whose row needs correcting must use the
cancellation or refund path that writes it, and if no engine event ever produced the state there is
**no in-product way to correct that row at all** — it goes to support or to the database. Both
directions are pinned by tests, so the restriction cannot drift silently.

**Blocks:** NOTHING — the reading half shipped and the restriction is pinned both ways.

---

## I16 — what should a merchant with no resolvable store see: a store-creation screen, an explanatory page that keeps the session, or the present sign-out?

*(`P01-DEFECT-REG`, `P02-A-01`, `GAP-264`)*

**Recommended answer.** **The explanatory page that KEEPS the session** — the row's second of three
alternatives.

**Why.** The row's measurement is an indefinite loop: `HomeController::index()` signs out any merchant
whose `current_store` resolves to nothing and sends them to `/login`; they sign in, and are bounced
again, forever. **Keeping the session is the minimum that ends the loop**, and it is strictly smaller
than the store-creation screen, which adds a provisioning path and therefore a new way to create
tenant rows. The present sign-out is the only option that leaves a merchant with a door that closes
every time they open it.

**Consequence, and the cost.** The cost is small but not zero: a new view and an AR/EN string pair,
plus a change to a redirect that is pinned by its own test, so the diff is visible rather than silent.
And the honest part — **this buys very little.** Registration always creates a store, so the reachable
population is a merchant whose only store was deleted or whose `current_store` was cleared; the row
says the behaviour *"PREDATES GAP-013"*, that GAP-013 only replaced an HTTP 500 on the way, and that
**nothing is urgent**. The merchant still cannot self-serve a new store, so support must create one —
if that is unacceptable, the answer is the store-creation screen and the cost rises accordingly.

**Blocks:** NOTHING.

---

## I18 — align each theme's declared `orders` tokens with its real sections, and does greentic gain the reorder control at all?

*(`P03-B-06`, `GAP-099`)*

**Two questions in one row.** Recommending on each separately, because they have different answers.

**Recommended answer.** **Align the tokens: yes. Give greentic the control: no.**

**Why.** Aligning is a *correction*: the declared tokens *"list four names that match no block and omit
four blocks that exist"*, which is a declaration disagreeing with the theme it describes, and the
proposed strings already exist in
`docs/development/phase-3/PHASE-03-SECTION-ORDERING-STOREFRONT-CONSUMPTION.md` §7. Giving greentic a
control it has never had is a **new capability**, which the row itself distinguishes (*"giving greentic
the control is a NEW capability rather than a correction"*) — and a new capability on a third theme is
not a correction's cost.

**Consequence, and the cost.** Aligning changes what the merchant editor *shows*: a stylique merchant
goes from reordering 5 of 9 sections to 9 of 9, so **four sections that have never been movable (logo,
collection, blog, service) become movable, and a shop a merchant then reorders will paint differently
from how it paints today.** That is merchant-visible and shopper-visible, which is why it is yours
rather than a tidy-up. Nothing in the delivered mechanism has to move and **stored rows stay valid
either way**, so this is reversible. Declining greentic's control leaves greentic merchants with no
reordering at all — a visible capability gap between themes on the same plan, which a merchant may
read as a defect. Name it as an accepted gap rather than let it be discovered.

**Blocks:** IMPLEMENTATION — the remainder of `P03-B-06`.

---

## I19 — who owns the documentation, who reviews the Arabic, may review be delegated to a non-operator, and what version should an article say it describes?

*(`P03-D-04`, `P03-D-05`, `GAP-107`, `GAP-108`)*

**Four questions in one row.** This is the row whose question cannot be stated in one line without
losing a part of it; the line above is the closest honest compression, and it is recorded in `NOTES`.

**Recommended answer.** The row states no alternatives. The smallest, most reversible answer, part by
part: **owner — the platform operator** (as `I10`); **Arabic reviewer — the platform operator**;
**delegation to a non-operator — no**; **version — articles declare none** until the product versions
itself, leaving `version:` parsing in place and unpopulated.

**Why.** Each part is grounded in something the row measured. Delegation *"additionally needs a
permission seeded in `Utility.php::$arrPermissions`, which was deliberately NOT added because an
unseeded permission refuses everybody"* — so answering yes costs a seeded permission and a migration
of the permission set, while answering no costs nothing and stays reversible. On the version:
**nothing in this repository carries one** — `composer.json` and `config/app.php` both have none — so
populating `version:` would mean inventing a version string that no artefact can confirm, which is a
claim rather than a fact. A test re-measures that and will say so if the product ever starts
versioning itself.

**Consequence, and the cost.** Two costs, both real. First, the same single-point-of-failure as `I10`,
sharpened: **the person who drafts the Arabic also approves it, so `P03-D-05`'s review clause is
satisfied in form and not in substance** — if that is not acceptable, delegation must be yes and the
permission seeded. Second, readers get **no version context at all**, so an article that goes stale
cannot be dated against a release and a reader cannot tell whether a screenshot predates the screen
they are looking at. That is the known cost of not inventing a version, and it is the right trade,
but it should be recorded rather than discovered.

**Blocks:** RELEASE — closure of `P03-D-04` and `P03-D-05`. No implementation waits.

---

# Section J — the 2026-11-26 accelerated parallel batch

Package lines 742–754. **Six of the thirteen are money.** The section's own preamble states two things
that govern how these are recommended on: `J9`, `J11` and `J13` exist *"because a measurement refuted
something this repository already believed"* — old answers that stopped being true, not new questions
— and **`J5` is a question with one missing fact rather than a choice between options**, so its
recommendation is **how to obtain the fact**, not which way to answer.

---

## J1 — should the refund engine honour the store's "deduct shipping" setting, and what happens to refunds already issued under the present behaviour?

*(`P04-P6-04`, `GAP-140`, `shiping_deduct`)*

**Two questions in one row**, and the second is the harder one. Recorded in `NOTES`.

**Recommended answer.** **Engineering recommends none, because choosing would invent refund policy —
specifically whether a shopper bears the outbound shipping cost when goods come back, and whether
refunds already issued are restated against a rule that was not in force when they were paid.** The
row names itself as the furthest-out case: *"It moves a refund AMOUNT, which is the one thing the
standing rules put furthest out of engineering's reach."* **The smallest safe interim posture** is the
shipped one: leave `shiping_deduct` unenforced, so **no refund amount moves and no already-issued
refund is restated**, and recompute nothing retrospectively. The choice remains yours.

**Why.** The chain was measured rather than assumed: `RefundAmonut()` zeroes `orders.delivery_price`
on `isTrendingChecked` and then recomputes `orders.final_price` **from that column in the same
transaction**, and `final_price` is what `OrderEntitlementReversal::reverse()` debits. So honouring
the toggle changes what a shopper is refunded, by the shipping amount, through two hops. The
comparison that makes the restraint legible: the other two toggles in the same setting group were
enforced — `manage_stock` gates a stock movement and `attachment` gates whether a file is stored, and
**neither changes a figure.**

**Consequence, and the cost.** The interim posture has a cost that is itself a kind of dishonesty and
must be named: **the setting is visible to merchants and does nothing.** A merchant who ticks "deduct
shipping" believes shipping is being deducted from refunds and it is not, so their refund figures are
higher than they intend and they will not find out from the product. Against that, enforcing it makes
every shopper's refund smaller by the shipping amount on a live rail. **Decide this together with
`J39`'s shipping residual**, which is the same term of the same figure: `J39`-c (2026-11-30) ruled
*"Drop tax from the recomputation on a full refund"* and stated that *"the **shipping** half of the
same residual is pre-existing and stays, by this decision's own wording"* — so a `J1` answer that
honours the toggle and a `J39`-c that leaves shipping in the recomputation would move the same number
in two directions. And `J39`'s standing condition applies here verbatim: *"use the original recorded
order amounts, not current tax settings"* — by the same reasoning, a toggle flipped today must not
re-price a refund issued last month.

**Blocks:** IMPLEMENTATION — `P04-P6-04`.

---

## J2 — should Store Syria consume MyFatoorah webhooks at all?

*(`P04-P5-04`, `SAAS-007`, `GAP-283`)*

**Recommended answer.** **Not on this configuration — keep the four routes answering 404, and treat
"build the consumer" as a scheduled slice conditional on your supplying a webhook secret, with an
independent financial review attached.** That is the row's "no, not now" arm and it creates nothing.
**On the capability itself — whether the platform should book a plan purchase from a gateway webhook
rather than from a browser callback — engineering recommends none**, because the handler that closes
the gap must **write a payment record**, and when the platform recognises a payment is a financial
rule.

**Why, measured 2026-12-02.** `config/myfatoorah.php:32` ships `'webhook_secret_key' => ''`. The
vendored sample `webhook()` returns **404 when that key is empty**, so the four routes answering 404
host-side reproduce the vendored integration's own answer for this configuration — **the HTTP 500
that was there was a trap for whoever pastes a key in later, not a capture dropped in flight.** And
there is nothing to switch on: the package's `changeTransactionStatus()` **writes nothing** — its four
steps are comments. `dont-discover` is ruled out because three live payment call sites read a constant
the same `register()` defines.

**Consequence, and the cost — and it is customer money.** The measured gap stays open: **a payer who
closes the tab after paying is charged and never activated.** A plan purchase is booked only on the
browser callback (`paymentCallback()` creates the `PlanOrder` and calls `assignPlan()`), so an
abandoned tab is a completed payment with no entitlement — the platform keeps the money and the
merchant gets no plan. Until a consumer exists those have to be reconciled by hand, and **there is no
report that lists them**, which is why `A3` (scheduling `payments:reconcile`) is the instrument that
would make the size of this knowable and is itself still open. **Decide `A3` first if you want the
count before the capability.** The cost of the other answer is that a webhook consumer is a second
writer on a money path, and two writers on one payment is where double-booking lives.

**Blocks:** IMPLEMENTATION — `P04-P5-04` / `SAAS-007`.

---

## J3 — should the eSewa failure callback exist at its own URI, and which URI?

*(`P01-D4`, `P04-P5-02`, `GAP-282`)*

**Recommended answer.** **Do not re-route anything on inference.** This is answerable only from a fact
outside the repository: **read the failure URL actually registered in the eSewa merchant account and
declare that URI.** If eSewa is configured with a single return URL, the answer is "no separate URI",
and then `@failure` should be **deleted** rather than left name-resolvable to a handler that never
runs. Either way the answer comes from the gateway's configuration, not from a preference.

**Why.** The row's own restraint is the argument and it is correct: *"It looks like a missing `s`,
because the Sofort pair three lines above uses two different URIs — and 'looks like' is no basis for
re-routing a payment callback."* Measured 2026-12-02, that precedent is real but is itself only a
trailing letter: `routes/web.php:858` declares Sofort's failure at `/plan-pay-with-soforts` and `:859`
its success at `/plan-pay-with-sofort`. **Copying a one-letter distinction into a live gateway's POST
path, on the strength of its resembling a different gateway's spelling, is exactly the inference the
row refuses** — and the remedy *"starts executing a handler that has never executed."*

**STATE OF PLAY CORRECTED 2026-12-02 — the row's two line citations are stale and now point at the
block it contrasts against.** The row cites `routes/web.php:857` for the `Route::post(... 'failure')`
and `:858` for the `Route::any(... 'success')`. Measured today they are at **`:863` and `:864`**, and
**`:857`–`:859` is now the Sofort trio**. The claim is intact — both declare the same URI
`/plan-pay-with-esewa`, `Route::any` includes POST and is second so it takes the slot, while
`route('plan.esewa.payment.failure')` still resolves by name to that URL — but a reader following the
citation lands on Sofort and may conclude the finding is wrong. This is the line-keyed-citation class
CLAUDE.md records, arriving in a money row: **cite `ESewaPaymentController::failure` and the route
name, not a line.**

**Consequence, and the cost.** Until the gateway's real configuration is read, `route('plan.esewa.payment.failure')`
keeps resolving to a URL that executes `@success`, so **any template or code that generates a failure
link sends a payer to the success handler.** The row records that this is declared, driven and pinned,
so nothing drifts silently — but the misleading name stays, and the next person to meet it will be
tempted by the same one-letter fix. The cost of acting on inference instead: a failure callback moved
to a URI eSewa does not post to means the handler still never runs, and now nothing records that it
doesn't.

**Blocks:** IMPLEMENTATION — `P01-D4` / `P04-P5-02`.

---

## J4 — which capture predicate should every Benefit rail share: `response->code == '00'`, or `status === 'CAPTURED'`?

*(`P5-FIN-6`, `GAP-138`)*

**Recommended answer.** **`status === 'CAPTURED'`** — named from the row's own two alternatives.

**Why.** The row's independent review established a **measured dominance rather than a trade-off**:
`CAPTURED` rejects authorised-but-uncaptured and pending states that `'00'` accepts, **while every
genuinely captured charge was also approved** — so unifying on `CAPTURED` *"would tighten the plan
rail, never loosen the storefront one"*, and no genuine capture is excluded by it. Because one option
is a strict subset of the other with no loss of real captures, choosing it is not picking a financial
policy between two defensible rules; it is taking the one that cannot admit an uncaptured charge.
Engineering left the divergence standing because changing a *second* rail's behaviour was not its
call, which is why the row is yours and not because the direction is unclear.

**Consequence, and the cost.** Three, and the first two are real. (1) **It tightens a live payment
rail**, so a plan purchase that is authorised but not yet captured stops activating at the moment of
the callback — a payer who currently gets an instant activation on an authorised-only charge would
wait for capture, which is a user-visible behaviour change on a payment path and needs the
independent financial review this project requires on money changes. (2) `'00'` is the *plan* rail;
the merchant-facing effect is on plan purchase and therefore on entitlement, so it interacts with
`J29` (what allowance a merchant with no readable plan gets) — a tightened rail makes the
no-readable-plan state reachable for a few more seconds per purchase. (3) **`CAPTURED` alone does not
make the predicate complete**: the row flags that *"a refunded Tap charge can still read `CAPTURED`"*,
and that sub-case belongs to `J5`, so this answer settles the shared predicate and not the refunded-
charge hole behind it.

**Blocks:** IMPLEMENTATION — `P5-FIN-6` asks for one shared predicate and today there are two.

---

## J5 — what is a BHD store's stored `cartlist_final_price`?

*(`GAP-285`)*

**This is one missing fact, not a choice** — the section's preamble says so, and the recommendation is
therefore **how to obtain the fact**, not which way to answer it.

**Recommended answer.** Obtain it by reading it. Cheapest route first: **(1) `SHOW CREATE TABLE` for
the column plus one `SELECT` of a real row from a BHD-configured store** on production or staging —
one command each, and only you or the operator can run them, because nothing in a container reaches
production. **(2) Failing that, stand up a BHD store on a real MariaDB in development and put one
Benefit basket through `processBenefit()`**, recording what the column actually holds at three
decimals. Route 2 is available in this project — CLAUDE.md records MariaDB 10.11.14 working in a
container when the unix socket is passed, and `tests/Support/Security/bin/verify-sec13-migration-on-mysql.php`
is the committed pattern, creating and dropping its own throwaway database. **Route 2 answers the
TYPE question and not the live-data question**, because it measures a fresh schema — the same limit
`J9` records, and CLAUDE.md's standing rule that the migrations are not the schema.

**Why.** The arithmetic leaves no room to guess: `serverPayableAmount()` rounds to **2** decimals,
`OrderTotalReconciler::amountsMatch()` compares at **SCALE=4** and **refuses rather than rounds**,
Benefit is the Bahraini network and **BHD has 3 decimals**, while `processBenefit()` sends the
**unrounded** `cartlist_final_price`. So the comparison's tolerance has to be set from what the column
really holds: *"Too loose a comparison is theatre; too tight refuses real Bahraini payments."* The row
says that **given the fact it is three lines** — so the whole cost of this decision is one reading.

**Consequence, and the cost.** The single-use claim half already shipped (one `Cache::add` on store +
`tap_id`, reusing `claimGatewayReturn()`'s contract), so a captured charge now pays for exactly one
order. **What stays unbuilt is the binding of that charge to its order's AMOUNT** — so a charge
captured for one amount can still settle an order for a different one, which is the half that matters
on a payment rail. Guessing instead has two costs and both are bad: too tight refuses real Bahraini
payments at checkout (visible, immediate, and a lost sale), too loose ships a check that passes
everything and tells you it is protecting you. `J23` is the **same missing fact** on the return side,
so one reading answers both.

**Blocks:** IMPLEMENTATION — `GAP-285`, and `J23` with it.

---

## J6 — `tax_methods.priority` is a VARCHAR: cast the sort, or migrate the column — and what should an existing non-numeric `priority` become?

*(`P04-P2-03`, `GAP-293`)*

**Three questions in one row.** The answer splits cleanly, and the split is the point.

**Recommended answer, on the half engineering owns: cast the sort, not the column** — named from the
row's two alternatives. A cast changes only the ordering expression, is revertible in one commit, and
**does not have to decide the non-numeric case at all**, which is the main argument for it; a column
migration is persistent and must rewrite merchants' own data to a value somebody invented.
**Recommended answer on whether to make the change at all: engineering recommends none, because
either remedy changes what an order is CHARGED for existing stores, and that is pricing policy.** The
smallest safe interim posture is the shipped one: leave the text sort in place and change no tax band.
The choice remains yours.

**Why, and the row's claim was worth re-checking — it holds.** **Measured 2026-12-02:**
`database/migrations/2023_12_25_040519_create_tax_methods_table.php:22` declares
`$table->string('priority')->default(0);` and **no later migration alters `tax_methods`** — so the
column is still a VARCHAR. Comment-stripped with `token_get_all()`, the text sort reaches **15 live
`orderBy('priority')` sites on `TaxMethod` in `app/`**, across `Cart`, `Product`, `Tax`,
`PaymentService` and eight payment controllers. The defect was proved to be the sort rather than
insertion order on 10.11.14-MariaDB: `ProductPrice()` sorts a VARCHAR as text, so `'10'` precedes
`'9'`, and with bands at 9 (25%) and 10 (10%) the engine returns the 10 row — **20.00 of tax where the
merchant's own lowest-numbered band says 50.00, a 30.00 difference per order.**

**Consequence, and the cost.** The cost is the reason the *whether* is refused: **a merchant with
bands numbered 9 and 10 currently charges 20.00 and after the fix charges 50.00 — the shopper pays
30.00 more per order, with no notice to either party.** That is a price increase on live orders, which
the standing rules reserve. A merchant who numbers bands 1–9 sees nothing change, so the affected
population is specifically merchants with ten or more bands, or any band numbered 10 or above. The
mechanism cost is 15 edits; the project has consolidated exactly this shape once before
(`EntitlementStateLabel::selectable()` in `I14`, where three copies of one list became one), and doing
the same here would make the next answer a one-line change — offered as my observation, **not** as an
option the row states. The migration's own extra cost is the third question: it must decide what a
non-numeric `priority` becomes, and a wrong decision silently re-prices tax for whoever holds such a
row.

**Blocks:** IMPLEMENTATION — `P04-P2-03`.

---

## J7 — what does a NULL `orders.final_price` mean, and what should the refund ceiling be for such an order?

*(`P04-P6-04`, `GAP-294`)*

**Recommended answer.** **Engineering recommends none on what a NULL MEANS, because choosing would
invent refund policy — the row says the two obvious defaults are both wrong in opposite directions,
and it is right: treating NULL as zero refuses a legitimate refund, treating it as unbounded uncaps
one.** **The smallest safe interim posture is the shipped behaviour, which already fails closed**: a
NULL caps every refund at zero, so nothing over-refunds today and a merchant who meets one gets a
refusal rather than a silent overpayment. The choice remains yours.

**But there is a recommendation that may dissolve this decision entirely, and it is one query.**
**Count the population before ruling:** `SELECT COUNT(*) FROM orders WHERE final_price IS NULL` on
production. **Measured 2026-12-02:**
`database/migrations/2024_01_23_061635_create_orders_table.php:26` declares
`$table->float('final_price')->nullable()->default(0);` — **nullable, but with a default of 0.** So a
NULL is **never produced by omitting the column**; it requires an explicit NULL write. That reshapes
the question: the population is not "orders created before the column existed" but "orders something
deliberately nulled", and **it may be empty.** If the count is zero the ruling is free — "treat NULL
as zero and fail closed" affects no live order — and the decision can be taken without weighing
anything. Only you or the operator can run it, and it is the whole cost of settling this row.

**Why the expression is not the question.** The ceiling demonstrably works where the value exists: a
500 request on a 267 order caps at 267, and an in-range request is not capped. So nothing is wrong
with the arithmetic; the open question is what the data means, which is why engineering should not
pick.

**Consequence, and the cost.** If the population is non-empty, those merchants **cannot refund those
orders at all**, and the refusal does not tell them why — so the cost of the interim posture is a
silent dead end on a refund path, paid by whichever merchants hold such a row. The cost of ruling
"unbounded" without the count is the mirror image and worse: an uncapped refund ceiling on an unknown
number of orders. **Get the count first; it is the cheapest input in this whole package.**

**Blocks:** IMPLEMENTATION — `P04-P6-04`.

---

## J8 — should `carts` carry a denormalised product name, or the basket a snapshot, so a delisted product can be named to the shopper?

*(`P04-P1-06`, `GAP-288`)*

**Recommended answer.** **Neither now.** Leave `GAP-241`'s remedy half-delivered **and recorded as
half-delivered**, which is what the register already does. Both alternatives are persistent schema
changes on a live table — a new column, or a snapshot that needs its own column or table — and the
standing rules reserve persistent migrations. This is the most reversible answer and it creates
nothing.

**Why, measured 2026-12-02 — and I checked the one thing that could have dissolved this row.**
`carts` holds `id, customer_id, product_id, variant_id, qty, price, store_id, timestamps`, plus
`cookie_session_id` and `size_data` from two later migrations: **no product-name column**, confirmed.
The obvious escape would be to read the name from a soft-deleted product row — so I measured it:
**`app/Models/Product.php` has no `SoftDeletes` trait and no products migration declares
`deleted_at`.** A deleted product is gone and its name is unrecoverable from the database, so the
row's premise holds and the remedy really is **half deliverable by construction**: a deleted
**variant** can be named, a deleted **product** cannot, and *"a merchant delisted a product"* is
precisely the scenario `GAP-241` exists for — so the nameless case is the common one.

**Consequence, and the cost.** The shopper-facing cost is exactly what `GAP-241` was meant to fix and
this answer does not fix: a stale basket line is dropped and the shopper is told **something** went,
not **which thing** went, in the commonest case. On a multi-item basket that is a genuinely poor
experience and it will generate support contacts. Against that, a denormalised name on `carts` is a
permanent duplication of a value that can go stale the moment a merchant renames a product — so the
column introduces a second truth about a product's name, and the snapshot alternative introduces a
whole basket's worth. Both cases are already pinned by tests, including an assertion that the nameless
wording is what a deleted product produces, so the shortfall cannot be quietly reported as met.

**Blocks:** IMPLEMENTATION — `P04-P1-06`, and the remaining half of `GAP-241`.

---

## J9 — `MetricCaveat::FLOAT_PRECISION`'s basis is refuted: re-ground the caveat on a production reading, or withdraw it?

*(`P05-04`, `ANA-007`, `GAP-287`)*

**Recommended answer.** **Re-ground it — take the production reading first, then withdraw if it reads
`double`.** One command settles it: `SHOW CREATE TABLE orders` on production. Named from the row's two
alternatives, and it is the one that converts a judgement into a measurement. If production's column
really is a `FLOAT`, the sentence's stated basis is restored for that column and the caveat stays as
it is; if it is a `double`, withdraw the sentence as written. **Do not withdraw before the reading**,
because CLAUDE.md's standing rule is that the migrations are not the schema, and that rule is what
makes the reading the deciding input rather than a formality.

**Why, and the brief asked me to check whether the caveat is still attached — it is.** **Measured
2026-12-02**, comment-stripped with `token_get_all()` so prose about the caveat cannot satisfy the
census: it is attached at **four files**, pinned by
`tests/Unit/Metrics/FloatPrecisionBasisIsRecordedTest::ATTACHED` —
`GrossMerchandiseValue.php` (1), `CouponRedemption.php` (1), `ReportFigureNote.php` (3),
`StoreInventoryValuation.php` (1) — and `MetricCaveat.php:346` still carries the exact sentence,
*"This figure is stored at limited precision and may differ from the ledger in the smallest units."*
So nothing was withdrawn, the question is live, and the ratchet refuses a fifth attachment meanwhile.
**The refutation is already recorded in the vocabulary**: `MetricCaveat.php:173` states that
`$table->float()` emits a MySQL `double` on a fresh schema from this repository, which CLAUDE.md
confirms independently (`2500000.49` round-trips exactly on MariaDB 10.11). The file therefore carries
both the refutation and the refuted sentence, which is the honest-but-uncomfortable middle the row
describes — and the reason it cannot simply be left.

**Consequence, and the cost — and it is a trust cost, paid daily.** The sentence tells merchants on
**eleven surfaces** that a money figure may differ from the ledger "in the smallest units". The
measured accumulation error over 10,000 rows is **0.0000111163 on 253,136,425.00** — about a
thousandth of a cent, three orders of magnitude below what the sentence promises, needing roughly
450× more accumulation than a merchant performs to reach half a cent. **So the disclosure overstates
its own risk by a thousandfold, which damages confidence in figures that are correct** — the opposite
of what a disclosure is for. The cost of withdrawing before the reading is the mirror: if production's
column is a true `FLOAT`, you would have removed a true warning from eleven money surfaces, and
CLAUDE.md records a caveat being attached and withdrawn on exactly this point once already. Hence:
measure, then act. `J24` is the **same gap** (`GAP-287`) under a second id and carries the fuller
state of play, including the 18-check MariaDB measurement — see `NOTES`.

**Blocks:** NOTHING — nothing waits on it and the ratchet holds the line. It is a release-quality item
rather than a blocker, and the cost accrues every day it ships.

---

## J10 — should the theme editor's generated form controls move onto the design system, or does the shell stay on host Bootstrap now its contrast failures are closed?

*(`P03-B-02`, `GAP-098`)*

**Recommended answer.** **Stay on host Bootstrap for now**, and record the contrast half as **done** —
the row's second alternative, and the row's own engineering recommendation (*"keep this row open on
this branch alone and record the contrast half as done"*).

**Why.** The measurement says a conversion buys nothing measurable: the editor shell's **14 contrast
findings are down to 2**, and both are the excluded `D-25` item, so there is no legibility left to
win. And the precedent is measured rather than assumed — **23 of a previous slice's 30 conversions
closed nothing measurable, and one produced byte-identical captures.** Converting on a slice's own
authority would start a merchant-visible visual change across all three themes, through generated
markup, for no measured gain.

**Consequence, and the cost — and one input points the opposite way from the plan.** About **498 host
class tokens across five views** stay off the design system (23 `form-control` fields built from theme
JSON, 122 field labels, 73 section titles, 29 page titles), so the editor shell stays visually
inconsistent with the rest of the merchant admin and will cost something to convert eventually.
**The plan's own cost estimate for this package is stale in the direction that matters:** the shell as
built has **no tabs and no modals**, which was the plan's single largest named cost — so a "too
expensive" ruling given on the plan's figures would be given on figures that are too high, and the
real conversion is cheaper than the plan says. The other cost is a bookkeeping one: **declaring the
whole shell out of scope would now be false**, since its contrast is clean, so this must be recorded
as *deferred with the contrast half done* and not as *out of scope*.

**Blocks:** NOTHING.

---

## J11 — is `P06-05` a derived duplicate of `ADM-001` + `ADM-002`, or does it name something additional?

*(`P06-05`, `P06-01`, `GAP-178`, `GAP-174`)*

**Recommended answer.** **Yes — rule it a derived duplicate.** `P06-05`'s entire text is the two words
*"platform admin"*, and they map to the recovered plan's **§06-A**, whose decision ids are `ADM-001`
(platform command dashboard) and `ADM-002` (Store 360°), already tracked as `GAP-231`/`GAP-232`.
**Rule the mapping and the requirement dissolves rather than needing a scope answer** — which is
exactly what the row predicted it might do.

**Why, measured 2026-12-02.** §06-A exists in both plan files under the ids `ADM-001`…`ADM-002`;
`GAP-174` established on 2026-11-25 that **`P06-01`…`P06-08` appear nowhere in the recovered plan**,
because that numbering belongs to a summary somebody wrote *about* the plan (`P06-05`'s `Source` is
`CLAUDE.md §4` and `PROJECT-STATE.md`, not the owner's plan). `J50` withdrew this limb the same day it
was raised and stated *"there is no decision here, there is unexecuted bookkeeping"* and **"Nothing is
owed from you for either limb."** `J72` records that the re-keying `GAP-174` specified was **executed
on 2026-12-01** — all nine `ADM`/`OPS`/`CTRL` requirements now have their own rows naming the verbatim
Arabic obligation each is measured against.

**Consequence, and the cost.** No engineering waits on this and nothing is built or deferred by it.
**The cost is arithmetic and it is `J72`'s, not this row's: ruling the mapping moves the denominator.**
Both derived rows still read `NOT IMPLEMENTED` while every requirement they stand for is tracked
separately and several are partly verified, so the published figures **count the same obligations
twice**. `J72` recommends retiring four such rows (`P06-02`, `P06-03`, `P06-04`, `P06-05`), taking the
denominator from 386 to 382, each kept as a redirect so the audit trail survives. **Take `J11` and
`J72` as one act** — and heed `J72`'s own amendment: **`P06-06` must NOT be retired with them**,
because despite its `(derived)` heading it is the **sole tracking of Addendum C**, and retiring it
would be the silent scope reduction §4.1 forbids. One measured input the row supplies and that
survives this answer: `D-P6-36`'s candidate list was written from screen **names** and predates four
operator screens, understating the set by six routes — so any later scope work on 06-A should use the
real partition the row records (`PlatformOperatorOnly` 37 routes, `can:manage-platform-addons` 7),
not that list.

**Blocks:** NOTHING.

---

## J12 — should the Flutter app's Arabic and the web's Arabic be unified, and on whose wording?

*(`P2.5-I-02`, `GAP-270`)*

**Recommended answer.** **Unify, on the WEB's wording** — named from the row's own two axes.

**Why.** **Measured 2026-12-02:** `resources/lang/ar.json` spells these as completed actions —
`"Order Refunded": "تم استرداد الطلب"` — and uses **استرداد** for refund throughout
(`"Refund": "استرداد"`, `"Refund Request": "طلب استرداد"`). The app's `ar.dart` glosses the same nine
as verbal nouns and uses **استرجاع**. The row measured that **only `withdrawal_request` agrees
exactly.** Two reasons for the web's set: a wallet transaction type labels **a thing that happened**,
not a thing being done, so the completed-action register (تم إلغاء الطلب, تم استرداد الطلب) is the
correct one for a transaction log; and the web's nine are already internally consistent, so unifying
on them re-words four values rather than nine.

**Consequence, and the cost.** It **re-words four values already shipped in the app**, on a screen
under review, in a released client — so it needs a coordinated Flutter release with Arabic captures,
and it is precisely the pattern `H3` settled on 2026-11-25: *"option (a) now, option (b) with the
appropriate Flutter release"*, because a client change the shipped app does not expect is a
user-visible regression. Engineering has already added the five **missing** app keys in the app's own
house terminology so the nine read as one set there, and deliberately did **not** re-word the four
that shipped — so today both halves are self-consistent and disagree with each other. The row's own
warning is the real cost of waiting: this is *"the kind that is cheap now and expensive after a
release"*, and every further release adds four more shipped strings to re-word.

**Blocks:** NOTHING — both read correctly in their own house today. The cost rises with each release.

---

# ALREADY ANSWERED

## J13 — `D-25`: unchanged question, corrected inputs

*(`GAP-179`)*

**ANSWERED by *DECIDED 2026-11-30 (batch six)*, package line 275:** `D-25` + `P05-16` shared chrome —
**"Fix both — contrast now, tap targets now."** The ruling authorises repainting *"the ONE colour pair
behind all 22 remaining contrast findings (`span.dash-mtext` and the settings tab rail, 2.58:1 dark
against a 4.5:1 floor, re-measured over 27 surfaces × 4 combinations, 108 of 108 cells,
`APP_DEBUG=false`)"* and raising the three shared-chrome tap targets to the 44px floor, with the cost
accepted explicitly — *"this changes the appearance of every merchant's screen across all 70
modules"* — and AR/EN × light/dark captures that **the owner looks at before it is called done.**

**Why this closes `J13` rather than merely overlapping it.** `J13` declares *"No new question"*: it is
`D-25` with two corrected inputs and a root cause. The root cause was located **2026-11-27**, three
days before the ruling, so the owner decided with it in hand — and it is the cheapest possible way to
deliver what the ruling authorises: one character. `resources/views/layouts/app.blade.php`'s
first-in-body luminance script writes **`--ss-onbrand`** while every live rule in `public/css/` reads
the hyphenated **`--ss-on-brand`** (10 live rules; every occurrence of the unhyphenated spelling in
`public/css/` is inside a comment), so the producer and the consumers disagree by one hyphen. Writing
the script's own value to the hyphenated name took the active sidebar label from **2.58:1 to 6.42:1**
in a live browser. Same colour pair, same ratio, same surfaces as the ruling names. **No
recommendation is offered on it.**

**Two residuals the ruling does not reach, recorded as information rather than as open decisions.**
(1) The ruling names `span.dash-mtext` and the settings tab rail; `J13` measured **a fourth site that
is not a Blade file at all** — the admin chrome builds a `btn btn-sm btn-primary` inside a
**JavaScript template string** on every admin page, at the same 2.58:1, invisible to a DOM harness.
(2) The population may be incomplete: `GAP-179`'s surface list derives from `PlatformOperatorOnly`, so
surfaces behind other middleware were never measured, and a re-derived census was under way. (3) And
one thing `J13` deliberately does **not** claim, which should not be read as settled by the ruling:
`.btn-primary`'s label did not move under the same override, and CDP matched-styles confirms
`body .btn-primary { color: var(--ss-on-brand, #fff) }` is the winning declaration — **why the
override does not reach it is unresolved and said to be unresolved.** So the ruling's *"all 22"* may
not be all of them, and the captures the owner will look at are the instrument that will say so.

---

# NOTES

## 1. What I measured as STALE, with today's date

Each of these was checked because a recommendation resting on a stale state of play recommends the
wrong thing. **Five of the 27 rest on a premise that has moved, and a sixth has a stale citation.**

| row | the row's claim | measured 2026-12-02 |
|---|---|---|
| **`I4`** | *"controls" and "operations" are "two words in a derived summary with no original behind them"*; inferring scope would be engineering inventing the requirement | **REFUTED.** `MASTER-PRODUCT-PLAN-v1.0-BASE.md` §06-D *التشغيل والمراقبة* carries `OPS-001 إلى OPS-003` with **three** obligations verbatim, and §06-H *التحكم بالمنصة* carries `CTRL-001 إلى CTRL-004` with **four**. `J50` withdrew this limb the day it was raised; `J72` records the re-keying **executed 2026-12-01**, so all seven now have their own traceability rows. Nothing is owed from the owner. |
| **`I2`** | the meaning of "channels" **and** any work against it are *"unrecoverable here"* | **REFUTED in its load-bearing half.** §04-G *القنوات والتكاملات التجارية* carries `CHAN-001 إلى CHAN-004` with **five** obligations verbatim. `DECISION-ID-REGISTER.md:408` classifies the family **FAMILY-LEVEL ONLY** (5 bullets, 4 ids) and states *"The family's obligations are recovered in full; which id carries which is not."* So the meaning is recovered; only the per-id pairing is not, and that is bookkeeping. |
| **`I9`** | the reorder control *"still changes nothing a shopper sees"* — which is the whole basis for considering its removal | **STALE BY ONE DAY.** The row was collected 2026-11-25. `docs/development/phase-3/PHASE-03-SECTION-ORDERING-STOREFRONT-CONSUMPTION.md` is dated **2026-11-26** and titled *"the storefront now renders the merchant's saved section order"*; `app/Support/Theme/StorefrontSectionOrder.php` exists and `themes/stylique/views/main_file.blade.php` consumes it. **`I18`, in the same table, states the corrected position** — so two rows of one table contradict each other, and a reader taking `I9` at face value would rule on a control that does nothing when it in fact paints shops. |
| **`I8`** | *"Scope it … **and assign it to a phase**"* | **The phase half was never open.** §03-B's final bullet — *"تحسين SEO والفهرسة والأداء والصور والبيانات المنظمة"* — assigns SEO, indexing, performance, images and structured data to `CUST-001`…`CUST-008`, **Phase 03**, and Addendum B separately requires SEO on every official-site page. Four of the row's five named artefacts follow from the plan's own two words; **hreflang ar/en is the only genuine addition.** |
| **`I5`** | *"Accept code-owned marketing copy, or schedule a managed-content path?"* | **An approved text already constrains the answer and the row does not cite it.** `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` **Addendum B**: *"Existing WorkDo LandingPage is the starting point: assess and extend it rather than creating redundant CMS or landing engines"*, plus *"content administration and permissions"* for the documentation centre. |
| **`J3`** | cites `routes/web.php:857` and `:858` for the two eSewa declarations | **BOTH CITATIONS STALE, and they now point at the block the row contrasts against.** Measured today the declarations are at **`:863` and `:864`**; **`:857`–`:859` is now the Sofort trio**. The claim is intact — same URI, `Route::any` second, takes POST — but a reader following the citation lands on Sofort and may conclude the finding is wrong. This is CLAUDE.md's line-keyed-citation class arriving **in a money row**. Fix by citing `ESewaPaymentController::failure` and the route name. |

**`J9`'s and `J6`'s claims were checked because the brief named them, and BOTH HOLD** — which is the
other half of the lesson: re-measure rather than believe *or* dismiss.

* **`J9` — the caveat is still attached.** Comment-stripped with `token_get_all()` so prose about the
  caveat cannot satisfy the census: **four files**, pinned by
  `FloatPrecisionBasisIsRecordedTest::ATTACHED` (`GrossMerchandiseValue` 1, `CouponRedemption` 1,
  `ReportFigureNote` 3, `StoreInventoryValuation` 1), and `MetricCaveat.php:346` still carries the
  exact overstating sentence. **A naive grep reports 12 files and 34 lines in `app/` — almost all
  comments**, including this project's own prose about the refutation, which is the
  census-reads-comments trap landing on the row that documents it. The refutation is already recorded
  at `MetricCaveat.php:173`, so the file carries both the refutation and the refuted sentence.
* **`J6` — `tax_methods.priority` is still a VARCHAR.**
  `database/migrations/2023_12_25_040519_create_tax_methods_table.php:22` declares
  `$table->string('priority')->default(0);` and **no later migration alters `tax_methods`.** New
  measurement the row does not carry: the text sort reaches **15 live `orderBy('priority')` sites on
  `TaxMethod` in `app/`** (comment-stripped) across `Cart`, `Product`, `Tax`, `PaymentService` and
  eight payment controllers — which is the cost of the "cast the sort" arm, and the argument for
  consolidating the sort the way `I14`'s `EntitlementStateLabel` was consolidated.

**Also confirmed NOT stale, each checked rather than assumed:** `I3` (the lettered journeys come from
a Phase 04 directive absent from this repository; a search for رحلة/"journey" across both plan files
returns only مرحلة, which shares the letters; only Journey C is identifiable and it is covered by
`tests/Feature/Journeys/`, 32 passed / 417 assertions) · `I6` (`GAP-141`: *"building them needs
provider credentials, so VERIFICATION would be externally blocked even once built"*) · `I13` (web door
three literal names at `CartController.php:817`/`:868`/`:878`; API door **two** at
`Api/ApiController.php:6722`/`:6727`, whose `else` assigns `$charge_amount = $shipping_method->cost` —
so the two-door divergence reproduces from the code shape) · `I14` (`D-N43`'s three options, and the
register's own *"No recommendation -- this is a finance rule"*) · `J2`
(`config/myfatoorah.php:32` → `'webhook_secret_key' => ''`) · `J7`
(`create_orders_table.php:26` → `$table->float('final_price')->nullable()->default(0)` — **nullable
with a default of 0**, which is a new and useful fact: a NULL requires an explicit NULL write, so the
population may be empty) · `J8` (`carts` has no name column, and — the check that could have dissolved
the row — **`app/Models/Product.php` has no `SoftDeletes` and no products migration declares
`deleted_at`**, so a deleted product's name is genuinely unrecoverable) · `J12` (`ar.json` spells the
types as completed actions and uses استرداد) · `J13` (the batch-six ruling does cover it; see
`ALREADY ANSWERED`).

## 2. What I refused to recommend on, and the exact policy I would have had to invent

**Six, five of them money.** In each the recommendation names the smallest safe interim posture and
states that the choice remains the owner's — which the brief treats as a real recommendation, not an
abstention.

| row | the policy I would have had to invent |
|---|---|
| **`J1`** | **Refund policy:** whether a shopper bears the outbound shipping cost when goods come back — and, separately, whether refunds already issued are restated against a rule that was not in force when they were paid. Measured chain: `RefundAmonut()` zeroes `orders.delivery_price` and recomputes `orders.final_price` from it in the same transaction; `final_price` is what `OrderEntitlementReversal::reverse()` debits. |
| **`J7`** | **Refund policy:** what a NULL `orders.final_price` entitles a merchant to refund. Zero refuses a legitimate refund; unbounded uncaps one. Both are rules about money, neither is an expression. |
| **`I13`** | **Pricing policy:** whether a shipping method whose name the code does not recognise charges the shopper or ships free — i.e. whether every Arabic-named method starts charging what it does not charge today. |
| **`J6`** *(the whether, not the how)* | **Pricing policy:** whether live stores' tax bands start resolving to the merchant's own lowest-numbered band. Measured: **20.00 of tax becomes 50.00 — the shopper pays 30.00 more per order.** Engineering *did* recommend on the half it owns: cast the sort, not the column. |
| **`J2`** *(the capability, not the posture)* | **Financial policy:** when the platform recognises a payment. Closing the gap needs a handler that **writes a payment record** from a gateway webhook rather than from a browser callback. Engineering *did* recommend the posture: keep the four routes at 404 while the secret ships empty. |
| **`I11`** | **Financial-configuration and authorization policy:** who may configure a payment gateway, and from which device. Reviving six Flutter files (815 lines, 100% commented out, 0 live) exposes COD, Stripe and bank-transfer configuration on a client whose Sanctum tokens never expire. |

**`J5` is not in this table and is not a refusal.** It is *"one missing fact, not a choice"* — the
section's own words — so its recommendation is **how to obtain the fact** (a `SHOW CREATE TABLE` plus
one `SELECT` on a BHD store, or a BHD store on a real MariaDB in development), not which way to
answer. **`J7` carries the same shape as a second half**, and it is the cheapest input in the package:
`SELECT COUNT(*) FROM orders WHERE final_price IS NULL` **may dissolve the decision entirely**,
because the column defaults to 0 and a NULL therefore requires a deliberate write.

**One recommendation on a money rail is NOT a refusal, deliberately, and the reason matters.** `J4`
(`'00'` versus `CAPTURED`) is recommended on, because the row's independent review established a
**measured dominance rather than a trade-off**: `CAPTURED` rejects states `'00'` accepts while
**every genuinely captured charge was also approved**, so one option is a strict subset of the other
with no loss of real captures. There is no policy to invent between them — only a direction to take —
and the recommendation still names the cost (it tightens a live rail, so an authorised-but-uncaptured
purchase stops activating at the callback, and it needs the independent financial review).

## 3. Rows whose question cannot be stated in one line without losing meaning

Information, not a failure — the brief asks for it explicitly.

* **`I11` — the worst case, and it is not a compression problem.** The row's question cell reads only
  **"Stated on the row"**, which states nothing, and `GAP-180`'s own register cell is equally circular
  (*"The product decision and the work behind it"*). **The question exists nowhere in section I.** I
  recovered it from `J50`, which restates `P06-07` in full as *"may merchants configure payment
  gateways from the Flutter admin app at all?"* with both arms (yes → a Phase 06 slice with
  independent financial review; no → delete the six files and re-dispose the Phase 2.5 row as
  declined). **Without `J50` this row is unanswerable as written**, and `J50` is a `###` section, so a
  reader working the table alone would never find it.
* **`I19` — four distinct questions:** who owns the documentation; who reviews the Arabic; may review
  be delegated to a non-operator; and what version should an article declare. The fourth is a
  different kind from the first three (it asks whether the product versions itself at all), so the
  one-line form in this file is a compression and is marked as one.
* **`J13` — the row has no question of its own.** Its question cell reads *"No new question"*; it is
  `D-25` with corrected inputs. That is also why the batch-six ruling closes it.
* **`J6` — three questions:** cast the sort; migrate the column; and what an existing non-numeric
  `priority` becomes. The third only exists under the second, which is itself an argument for the
  first.
* **`I18` — two questions with different answers:** align the tokens (a correction) and whether
  greentic gains the control (a new capability). The row says the distinction itself.
* **`J1` — two questions:** honour the toggle going forward, and what happens to refunds already
  issued. The second is the harder one and must be answered in the same ruling, because honouring the
  toggle prospectively makes historical refunds inconsistent with the setting that was ticked at the
  time.

## 4. Two cross-references a reader of these 27 will want, and will not find in the rows

* **`J9` and `J24` are the same gap (`GAP-287`) under two ids.** `J24`'s index cell was updated
  **2026-12-01** and carries the fuller state of play: `verify-money-column-precision-on-mysql.php`,
  MariaDB 10.11.14, **18 checks, 0 failed** — `orders.final_price` and
  `order_coupon_details.coupon_discount_amount` are declared `$table->float()`, which Laravel emits as
  a MySQL `double` (`DATA_TYPE=double`, `NUMERIC_PRECISION=22`), every money value from 0.01 to
  **2,500,000.49 round-trips exactly**, and the 10,000-row accumulation differs from the exact decimal
  total by **0.0000111163 on 253,136,425.00**. **A ruling on one is a ruling on both**, and `J24`'s
  cell names the single unmeasured input: production's own column type.
* **`J5` and `J23` are the same missing fact (`GAP-285`).** `J23` asks whether a Benefit/Tap return
  should be refused when the charged amount does not match; `J5` asks what a BHD store's stored
  `cartlist_final_price` actually is. **One reading answers both**, which is worth knowing before
  either is scheduled.

## 5. What this file deliberately did not do

* **No character of `docs/development/OWNER-DECISION-PACKAGE.md` was edited.** Three lanes were
  editing that file in disjoint ranges; these 27 rows sit between two of them. The package was read
  only.
* **No application code, test or configuration was changed.** Every measurement above is a read —
  `grep`, `sed`, and two throwaway `token_get_all()` comment-strippers written to the scratchpad, not
  to the repository. No test suite was run; none was needed, and running one would have risked the
  one-process-per-worktree rule.
* **No option was invented and presented as a row's own.** Where a row states alternatives the
  recommendation is named from them. Where a row states none, the recommendation is the smallest
  reversible answer and says what it leaves unbuilt. Two suggestions that are **mine and not any
  row's** are marked as such in place: disclosing the free-shipping behaviour on the method form
  (`I13`) and consolidating the 15 tax sort sites (`J6`).
