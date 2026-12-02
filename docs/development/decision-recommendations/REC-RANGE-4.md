# REC-RANGE-4 — recommended answers for the 27 decisions declared as single table rows

**Date:** 2026-12-02 · **Lane:** recommendation lane 4 · **Branch:** `claude/wip3-rec4`

**What this file is.** The owner's instruction of 2026-11-25 §9 asked for every genuinely unresolved
owner decision in one package **with a recommended answer for each**. 119 decisions in
`docs/development/OWNER-DECISION-PACKAGE.md` are genuinely open; **27** of them are declared as
single table rows rather than as their own `###` sections, which is why earlier passes over the
document missed them. This file supplies the recommendation for those 27. It is grafted into the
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

