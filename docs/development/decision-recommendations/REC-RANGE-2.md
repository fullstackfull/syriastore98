# Recommended answers — `OWNER-DECISION-PACKAGE.md`, range 2 (`J37`…`J62`)

**What this file is.** One row per decision, written to be read **without the package open beside it**.
Twenty-one decisions were assigned to this lane and **all twenty-one now carry a recommendation** in the
package itself; this is the index into them, for the owner's one-page brief.

**What a row is NOT.** A recommendation is a recommendation. Nothing here is an answer, and nothing here
should be read as one — only the owner's own dated line in the package is an answer. Three rows below
recommend **no choice at all**, because choosing would invent policy the owner reserves; those rows name the
interim posture instead, and the interim posture is not the decision either.

**Date measured:** 2026-12-02. Every state-of-play claim marked *(re-measured)* in a row was executed in this
worktree today; the three that had moved, or that were narrower than the package's paraphrase, are in `NOTES`.

---

| id | the question in one line | recommended answer | blocks |
|---|---|---|---|
| `J37` | Activate the vendored customer-refers-customer referral engine, or leave referrals unbuilt? | **Leave referrals unbuilt.** All four pieces of its substrate have no host migration, so the code cannot be verified by any test here, activated or not. Cost: `MKT-005` stays NOT IMPLEMENTED and named VIP tiers with benefits stay unavailable; waiting saves nothing, because a later yes needs the same four migrations anyway. *(re-measured)* | IMPLEMENTATION |
| `J38` | What does «فلاتر ديناميكية» (dynamic filters) mean, and how far should Arabic product search normalise? | **Split the row: take the search half only** — a stored normalised-name column, a writer hook and a backfill — and leave the filter reading to the owner, because the two readings are different projects. Cost: the column is a persistent migration the owner must authorise. **The second cost this row used to state is WITHDRAWN as measured false (2026-12-05):** it read *"the hook cannot reach product writers inside the vendored packages, so module-created products will be missing from normalised search"*, which assumed a per-writer hook. The build keyed on the DATA — one `Product::saving` observer — and a model event fires for a vendored writer too, so no `packages/workdo/` edit is needed and module-created products are NOT missing. Proven by execution: the ImportExport CSV importer's `new Product([...])->save()` shape is driven by `ProductNameIndexObserverTest::test_a_mass_assigned_name_is_folded_too`. **And the search half is BUILT** (2026-11-27, extended 2026-12-05); what is left for the owner is the filter reading, a curated synonym dictionary, and the Persian/Urdu letter variants — see `J38` in `OWNER-DECISION-PACKAGE.md`. *(re-measured)* | IMPLEMENTATION |
| `J40` | Must a returned item be inspected before it can be restocked? | **Do not mandate inspection** — the most reversible option, and it creates nothing new. The entry measured that mandating it stops every restock on day one, because every store has zero verdicts. Cost: an uninspected return still re-enters sellable stock, and a merchant who wants mandatory inspection cannot ask for it. Engineering recommends no rule on when returned goods are fit to resell. *(re-measured)* | IMPLEMENTATION |
| `J41` | The exchange: which price do replacement goods carry, who pays the difference, and may a delivered order reopen? | **Engineering recommends none of the three values** — each decides what a customer is charged or refunded. Interim posture is what ships: no exchange engine, the pre-shipment correction path stays scoped to its own requirement, a delivered order stays closed, and the five money columns stay asserted identical so a silent difference fails a test. Cost: a swap costs the customer a return plus a re-order, and the merchant carriage both ways. *(re-measured)* | IMPLEMENTATION |
| `J42` | Alerting: thresholds, recipients, response targets, merchant visibility, retention — five values, and nothing alerts anybody today. | **Keep all five as shipped** — merchant visibility nothing, retention unchanged — and **engineering recommends none** of thresholds, recipients or response targets, because a threshold becomes the platform's definition of "broken" and a response target is a promise to merchants. Cost: nobody is told when the platform degrades, so an incident is found by a merchant complaining; and unbounded retention is a default, not a decision. *(re-measured)* | IMPLEMENTATION |
| `J45` | May a maintenance announcement be aimed at a subset of merchants? | **Keep announcements platform-wide with no audience targeting.** The announcements table carries no audience column and its own migration says adding one would invent a requirement. Cost: an operator cannot announce to a pilot group first, so a staged rollout has no staged notice — and a Flutter-only merchant sees no announcement at all either way. Adding the axis later is additive. *(re-measured)* | IMPLEMENTATION |
| `J46` | Is the change log the operator's own record, or merchant-readable release notes? | **Keep the operator's-record reading**, which is what was built: the mechanism records and reads and has no delete. Cost: merchants get no release notes, so a change in their panel is unannounced unless somebody writes an announcement by hand; and the append-only guarantee has a measured limit — a raw table delete still works — so it must never be described as immutable. *(re-measured)* | IMPLEMENTATION |
| `J47` | May a merchant see which pilot groups they are in? | **Keep it invisible to the merchant for now.** Only one table records membership and only the feature-control layer reads it, so nothing leaks and a merchant view is purely additive later. Cost, and it is the whole question: a merchant can get different behaviour from their neighbour, notice it, and have no way to find out why. *(re-measured)* | IMPLEMENTATION |
| `J50` | May merchants configure payment gateways from the Flutter admin app? | **No — and delete the six dead files rather than leaving them commented out**, re-dispositioning the Phase 2.5 row as declined rather than deferred. Re-measured at exactly 815 lines, 100 per cent commented, 0 live. Reviving them exposes gateway configuration on a client whose tokens never expire. Cost: a merchant must open the web panel to switch COD on or change a key, and a later yes starts from git history. *(re-measured)* | IMPLEMENTATION |
| `J51` | 80 golden images assert nothing; review and release a baseline, or declare visual regression unwanted? | **Review and release a baseline — but correct one specimen first.** The error-state capture still uses a box height that clips the retry button, against a constant the golden harness already corrected, so approving it would freeze a defect the product does not have. Cost: a person must look at 80 images in both themes and both directions, and every later design change costs a re-review. *(re-measured)* | RELEASE |
| `J52` | Accept the deepened/lightened brand-ink token for brand-coloured text? (The contrast question itself was withdrawn.) | **Accept the token family.** Re-measured: all three themes already declare it with light and dark arms, and the fix is a variable indirection that touched no brand colour — 8 failing nodes to 0. Cost: brand-coloured text is a near-match to the brand hex rather than a match, and a future theme that omits the token silently falls back and reintroduces the failure. *(re-measured)* | NOTHING |
| `J53` | Does a merchant's collapsed-navigation layout follow them between devices? | **Authorise the small workspace-preferences table**, on the isolated dev-and-test footing the owner already granted the favourites table. The device-local argument is refuted by measurement: below 1024px the collapsed class changes nothing a merchant can see. Cost: one more table, a persistent migration owed later, and a merchant can no longer keep a different layout on a second screen. *(re-measured)* | IMPLEMENTATION |
| `J54` | The URL strategy for Arabic and English, and the per-tenant sitemap line. | **Accept that public pages are single-locale to crawlers**, and record it as a decision rather than an open obligation — the option that creates nothing new and moves no published URL. Cost, and it is commercial: the Arabic half of the site stays invisible to search, which in an Arabic-first market is the larger cost on the entry and compounds. URL segments are the only fix and they move every link a merchant has shared. **Ask this once** — two later entries restate the same two halves. *(re-measured)* | IMPLEMENTATION |
| `J55` | Which of the five channel obligations are in scope this phase? | **Take obligations 3 and 5** (conflict detection, isolating a not-ready integration) and **leave 1 and 2 out** (per-channel pricing, two-way sync). 3 and 5 are properties of integrations that already exist; 1 changes what a merchant is charged and 2 decides what a third party may overwrite. Re-measured: the Shopify client has no outward write at all, so there is no ownership rule to govern yet. Cost: a merchant still cannot price or hide a product per channel. *(re-measured)* | IMPLEMENTATION |
| `J56` | Name the five unrecoverable customer journeys A, B, D, E and F. | **Re-cast the row against the three exercises that exist** rather than naming five letters nobody wrote. The work is present and over-meets its acceptance clause; the obvious mapping guess is already refuted. Cost: the register gives up the claim that six specific journeys are covered, and if the original letters ever surface the row is reconciled again. If the owner recalls the names, supplying them is strictly better. *(re-measured)* | NOTHING |
| `J57` | A COD order can be marked Paid with no cash recorded, and it credits the store wallet. Build the collection table, or declare COD settlement unavailable? | **Declare COD settlement unavailable and say so at the door** — the most reversible option, creating no table, no migration and no new state, and consistent with the owner's own 2026-10-24 wording that schema-dependent accounting stays gated. **Engineering recommends nothing on when cash is deemed collected.** Cost, named: the hole stays live — one request moves a COD order to Paid and the store wallet is credited for cash nobody recorded. Only authorising the table closes it, and that is the owner's. | RELEASE |
| `J58` | Does enabling a pre-order by itself permit stock to go negative on an ordinary sale? | **No — treat them as two permissions a merchant grants independently.** The recovered plan calls pre-order the *optional and explicit* exception to a no-oversell default, and the code already keeps the two switches apart. Cost: a merchant who enables pre-orders expecting backorders finds an ordinary sale still refused, so this reading owes one line of help text on both product forms and a note for the Flutter form. *(re-measured)* | IMPLEMENTATION |
| `J59` | 4,293 merchant-admin controls are below the owner's 44px tap-target floor, 656 of them below WCAG's 24px. Which floor applies? | **Raise only the 656 that fail the WCAG floor**, applying WCAG's own line-height exception where it genuinely applies — i.e. the checkboxes and dropdown toggles, not the inline links. Cost, both ways: fifteen control signatures change and merchant tables get taller on eleven surfaces, while **3,637 findings stay below the 44px floor the owner set**, so this is also a decision to accept the owner's own figure as unmet at scale. *(re-measured; figures hold)* | RELEASE |
| `J60` | May the cheap panel-door half of the reserved 53-file decrypt set be fixed separately from the gateway-callback half? | **Grant the split.** Re-measured: the free-trial door is not a gateway callback, and turning its HTTP 500 into the refusal the same controller already returns moves no money. Cost is governance, not code: the narrowing must be enumerated by handler in the reservation itself, or the next slice argues a money path is "basically a panel door". Declining costs little — the status quo is a crash, not a leak. *(re-measured)* | IMPLEMENTATION |
| `J61` | What are the business types the product offers properties and templates for? | **Engineering recommends no list**, because enumerating them invents the product's market segmentation. Interim posture: build the mechanism against an empty owner-supplied allowlist, the shape the owner already approved once for identity-document kinds. Cost: the requirement ships inert — no business-type chooser renders, no template is offered, and the templates half cannot be designed at all. *(re-measured)* | IMPLEMENTATION |
| `J62` | What does a "flexible" bundle mean, and how is one priced? | **Engineering recommends none of the four pricing rules**, because choosing one invents what a customer is charged. Interim posture is what ships: the fixed half only, and nothing flexible — re-measured, the bundle table carries no per-member quantity and no price of any kind, so there is no half-built pricing path running. Cost: no mix-and-match bundle at all, and complementary products were never located either. *(re-measured)* | IMPLEMENTATION |

**Totals.** 21 recommended on · 0 found already answered · **3 recommended by refusal** (`J41`, `J61`, `J62`)
and **1 more refused in part** (`J42`'s three policy values; `J57` refuses the cash-collection rule while
recommending the reversible posture) · blocks: 16 IMPLEMENTATION, 3 RELEASE, 2 NOTHING.

---

## NOTES

### 1. Nothing in this range was already answered

Every dated approval block above line 320 of the package was read first. The eleven ids confirmed closed there
(`J21`, `J27`, `J30`, `J31`, `J32`, `J33`, `J43`, `J44`, `H1`, `H2`, `H3`) include **none** of this lane's
twenty-one, and a search for each of the twenty-one across the whole file found no other closing block. So
there is no `ALREADY ANSWERED` section to write. Two entries are **partly withdrawn by engineering rather than
answered by the owner**, which is a different thing and is treated as open:

* `J50` — two of its three limbs were withdrawn the day they were raised, because the scope they called
  unrecoverable had been recovered on 2026-11-16. Only the Flutter payment-gateway limb is still a question,
  and the row above recommends on that limb alone.
* `J52` — withdrawn as a contrast decision, because the entry's own first option was already shipping. What
  remains is whether the owner accepts the token family at all, and the row above recommends on that.

### 2. What was recommended by refusal, and the exact policy it would have invented

| id | the policy engineering would have had to invent | what is recommended instead |
|---|---|---|
| `J57` | **When cash is deemed collected** on a cash-on-delivery order, and therefore when a merchant's wallet may be credited. The owner's 2026-10-24 decision already defines a *verified* collection event; nothing engineering writes may extend or narrow it, and no gate can require an event that has no table. | The entry's own second option — declare COD settlement unavailable and make the door say so — with the live wallet credit named as the cost of that posture. |
| `J41` | **Who pays the difference on an uneven exchange**, and at which price — today's catalogue or the original order's. Either answer charges or refunds a customer. | Leave the exchange unbuilt; keep the pre-shipment correction path scoped to its own requirement; keep the five money columns asserted identical. |
| `J61` | **The product's market segmentation** — which kinds of business the platform is for. | The mechanism against an empty owner-supplied allowlist, which refuses rather than invents, exactly as the owner's identity-document decision does. |
| `J62` | **What a customer is charged for a bundle.** Four rules were available and they produce different totals on the same basket. | The fixed half only; nothing flexible built, so no merchant can come to rely on a guessed rule. |
| `J42` (part) | **The platform's definition of "broken"** (a threshold), **a cost and a dependency** (a channel), and **a promise to merchants** (a response time). | Keep all five parts as shipped; recommend only on the two that change nothing — merchant visibility stays nothing and retention stays as measured. |

`J40` is the fifth entry the transfer directive reserves, and it did **not** need a refusal: the entry's own
measurement settles it. Mandating inspection *"would stop every restock on day one, since every store has zero
verdicts"*, so the recommendation is the reversible option that creates nothing new — do not mandate — with
the goods-condition rule itself left to the owner.

### 3. State-of-play claims measured today — one stale figure found, one paraphrase narrower than its source

**Checked because the brief named them, and both package figures HOLD:**

* `J51`'s **80 images over 20 surfaces** is correct. `test/golden/goldens/` holds a README and zero PNG files;
  the ignore rule for them is present; the README's own table lists 20 surfaces in five waves, four of them
  whole merchant screens, 4 combinations each. **But a stale "eight" survives next door:** the ignore rule's
  own explanatory note still reads *"The eight captured golden images are candidates"* — the figure the README
  corrected — so a reviewer who reads the ignore rule rather than the README would still plan around eight and
  stop after a tenth of the set. Recorded in the package as a new dated clause inside the recommendation; the
  note itself is in the second repository and was not edited by this lane.
* `J59`'s **4,293 below 44px and 656 below 24px** is correct, re-measured against the costed options document:
  4293 findings in 121 signatures, 656 in fifteen signatures, largest single signature 152 findings across 11
  surfaces. **But the package entry's one-line paraphrase of the three options is not its source's wording.**
  The entry says *"raise everything to 44, raise only the 656 that fail the WCAG floor, or accept the current
  density"*; the source's option 1 is narrower (raise the fifteen under-24px signatures) and its option 2
  narrower still (raise only the non-inline-text controls, leaving inline links under WCAG's own line-height
  exception). The paraphrase is not a fourth option, and the recommendation names the source section so the
  owner costs the real one. Recorded as a dated clause, not edited over the paraphrase.

**Two more checked and holding, where a cheap command settled it:**

* `J37` — the four referral names have **no host migration**. The one apparent hit under `database/migrations/`
  is **prose inside a docblock** saying those tables are not in this schema: the census-reads-comments trap
  arriving in the check meant to disprove the claim.
* `J54` — the entry is right in both directions. `public/robots.txt` really does exist (24 bytes, allow-all)
  and really does lack a sitemap line, so the row's missing-file half is the stale half and the sitemap half is
  live. Confirmed in the package rather than left as an unverified pair.

### 4. One duplication the owner should not be asked about twice

`J54` and the later `J112`/`J113` are **the same two questions**: the locale URL strategy, and the per-tenant
sitemap line. The later pair is fuller — four costed options — and records that engineering has no
recommendation on purpose. This lane's `J54` recommendation names that overlap explicitly, so the owner is not
asked twice and cannot be handed two different answers to one question. **If the brief carries both, carry
`J54`'s recommendation against `J112`/`J113`'s options, not as a rival to them.**

### 5. Two classifications that disagree with a sibling entry, stated rather than smoothed

* **`J57` is classified RELEASE, not IMPLEMENTATION.** The gate is blocked from implementation too, and on a
  narrow reading that is the answer. It is classified RELEASE because the decisive fact is not the unbuilt
  gate: it is that COD cannot honestly be released while the door credits a merchant's wallet for cash nobody
  recorded, against the owner's own standing decision.
* **`J59` is classified RELEASE, where the sibling density entry records "Nothing is blocked".** That entry
  concerns thirteen controls on one screen, which a record can carry as an exception. 4,293 findings across
  121 signatures is the bar itself, and a Phase 2.5 acceptance cannot record the merchant admin as meeting the
  owner's own 44px floor while they stand.

### 6. One placement forced by the edit boundary

`J62`'s recommendation sits **after the entry's first paragraph** rather than at the end of the entry, because
this lane's permitted edit range ends on that paragraph's last line and two other lanes were editing the
ranges above and below it in the same file. The placement is disclosed in the inserted text itself. It reads
correctly — the recommendation answers the question that the *"What is needed"* paragraph below it restates —
but anyone tidying the package later should move it below that paragraph.

### 7. How the edit was kept additive

Every insertion was made by one script that refuses to run unless three things hold: every pre-existing line
of the package survives **unmodified and in order**; no inserted text contains the word the package reserves
for an answered decision; and every insertion point falls inside this lane's permitted range **as computed
against the branch-point copy of the file**, not against the working copy — which matters, because this lane's
own earlier commits shifted every line number past the bound and the check was briefly passing on shifted
positions. After all twenty-one inserts, the set of decision ids the package declares — under both the heading
shape and the bolded-table-cell shape the integrity test reads — is **identical to the branch point's**, with
no duplicates. No id was bolded in a table cell, nothing was renumbered, and no existing sentence, option,
measurement or caveat was reworded, softened or removed.
