# `J410` — the COD evidence rule's SUBJECT is caller-chosen, which `J270`'s first limb does not cover

**Opened 2026-12-02 by the COD settlement remediation lane, under the owner's `J57` ruling, as the
second limb of the already-open owner question `J270`.**

> ## RULED: **OPTION D**, owner, 2026-12-03 — and implemented
>
> *"Collector identity: approve option D as the target policy, using the actual assigned courier or
> delivery company as part of the identity resolution. The collector identity must be derived from
> authoritative order assignment, authenticated identity and authorized collection context. Never
> trust a caller-selected collector type as authority. An assigned `deliveryboy_id` establishes
> expected assignment, not proof that cash has been collected. Where required, implement the
> missing authorized courier confirmation surface. ... An unconfirmed collection may remain
> pending, but must not be represented as settled. ... Prevent replay, duplicate collection,
> cross-tenant attribution and collector-type substitution. Preserve `J410`."*
>
> The full ruling is in `OWNER-RULINGS-2026-12-03.md` §27.2; the implementation status is in
> `OWNER-DECISION-PACKAGE.md`'s `J270` section, which is where that file says such status belongs.
> This block records only what it means for **this** document.
>
> **Option D was this table's own "the strongest, and the largest"**, and the reason it was the
> largest is the part that landed: *"it needs a driver-side recording surface, which is a product
> increment rather than a rule."* That surface is
> `POST api/admin/cod-collection-confirm` — `App\Http\Controllers\Api\CodCourierConfirmationController` —
> and it takes **no** collector type, collector id, recorder kind or store from its caller.
>
> **WHAT OPTION D DID *NOT* DO, which matters for the "What this lane fixed" section below:**
> recording is unchanged. A merchant may still record a courier's collection; the ruling's
> *"An unconfirmed collection may remain pending"* keeps that row in the collector-liability trail,
> and the refusal moved to the settlement read
> (`CodSettlementRule::collectorAuthorityRefusal()`, five named reasons). So the caller-chosen
> `collector_type` this document reports is still caller-chosen on the merchant door — it simply no
> longer confers the authority of the type it names, which is the ruling's first sentence.
>
> ## LIMB 2 CLOSED AS FAR AS CODE REACHES (2026-12-04)
>
> The owner's ruling of 2026-12-03 named two things to prevent: a caller-selected type being trusted
> as **authority**, and **collector-type substitution**. Option D closed the first. The second has a
> preventable half and an unpreventable one, and they are now separated rather than reported as one
> open item.
>
> **PREVENTED.** The collector type also selects which *evidence rule* applies, so a per-collector
> policy was only as strong as its weakest self-selectable cell.
> `App\Services\CodSettlementRule::evidencePolicyAsymmetry()` reports any such weakness — a lower
> digit floor, or an empty `authoritative_evidence` cell beside a filled one — keyed on
> `App\Services\CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES`, which is measured against what
> `CodCollectionController::store()` really accepts rather than assumed to be "all three".
> `tests/Unit/Commerce/CodEvidencePolicyAsymmetryTest` asserts it in both directions, including on the
> exact configuration `config/cod.php`'s own header suggests. It forbids no policy: cells raised
> together are accepted.
>
> **NOT PREVENTED, and stated so the limb is not read as fully closed.** A merchant whose courier
> collected the cash may record a `merchant` collection. No authority is gained and the money is
> identical; what is lost is the accuracy of the collector-liability trail. The only other signal is
> `orders.deliveryboy_id`, and an assigned order whose cash the merchant took at the counter is an
> ordinary case, so the signal cannot carry a refusal. A second attestation would detect it — that is
> the courier confirmation surface this ruling provides — and making it mandatory would close the
> merchant workflow the same ruling preserves. **That is an owner trade, not an engineering one, and
> it is not taken here.**
>
> ## THE OWNER TOOK THE TRADE ON 2026-12-04, AND THE POLICY HALF IS NOW IN THE MONEY PATH
>
> > *"Collector identity and type must be derived from authoritative authenticated identity,
> > assignment and authorized collection context. Caller-selected strings must not determine which
> > security or evidence policy applies. Complete the remaining limb consistently with `J270`.
> > Preserve legitimate merchant-side pending collection recording without treating it as confirmed
> > settlement."*
>
> **WHAT THE PARAGRAPH ABOVE GOT RIGHT AND WHAT IT GOT WRONG.** Right: the mislabelling itself
> cannot be refused without closing the merchant workflow, so it is still not refused, and
> *"preserve legitimate merchant-side pending collection recording"* is the ruling confirming that.
> Wrong: it treated *"which evidence policy applies"* as part of the same trade, and it is not. A
> label the caller chose can be denied the POWER TO SELECT A POLICY without refusing the label.
>
> **THE RULE.** `App\Services\CodSettlementRule::evidencePolicySubjects()` is the single definition
> of whose policy governs an event:
>
> | the event's collector type | judged against |
> |---|---|
> | **derived** — the pair `(recorded_by_type, collector_type)` is in `CodCollectionService::DERIVED_COLLECTOR_TYPE_BY_RECORDER`, i.e. today a courier's own confirmation through `Api\CodCourierConfirmationController`, which reads neither value from its caller | that collector's **own cell**, so per-collector keying survives exactly where the type is trustworthy |
> | **claimed** — the merchant door, where the type is `$validated['collector_type']` | **every type the caller could have claimed** (`CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES`): the reference floor is the MAX of those cells and the evidence must match the UNION of their vocabularies |
>
> The union rather than the intersection, because two disjoint vocabularies would otherwise refuse
> every self-recorded collection for ever — the closure-by-disablement `J57` refused in terms. The
> MAX for the floor, because a floor is a floor. **The write door reads the same definition**
> (`CodCollectionService::rejectionReason()`), so a merchant is told what is required instead of
> writing a row that can never settle into the order's one unique slot.
>
> **IT CHANGES NOTHING TODAY, MEASURED.** All three `authoritative_evidence` cells ship empty and
> all three `evidence_reference_digits` cells ship at 1, so the union is empty and the max is 1 —
> byte-identical to the previous behaviour. The rule bites on the owner's own first asymmetric edit,
> which is what they asked for, so no restriction is invented on a money path today.
> `CodEvidencePolicySubjectTest::test_the_shipped_configuration_is_unchanged_by_this_rule` is that
> claim.
>
> **AND `evidencePolicyAsymmetry()` IS NOW THE HYGIENE SIGNAL, NOT THE RULE.** It still reports a
> lopsided pair and `CodEvidencePolicyAsymmetryTest` still fails the build on one, so the owner is
> told their cells do not say what they look like they say. The argument that a build failure was
> the right enforcement point was wrong in one respect, recorded at the method: a report on a
> committed file says nothing about a row **already in the table** under a configuration that has
> since changed, and rows outliving a rule is the stated reason both evidence checks exist on each
> side of this workflow.
>
> **WHAT IS STILL NOT PREVENTED, unchanged and not described as closed:** the mislabelling itself.
> A merchant may still record their courier's collection as a `merchant` one. It now faces the same
> evidence policy as any other label and grants no authority, so what it costs is the accuracy of
> the collector-liability trail. Detecting it needs the courier's own confirmation, which exists and
> which the ruling's *"preserve legitimate merchant-side pending collection recording"* forbids
> making mandatory.
>
>> **THE MECHANICAL NOTE IN "One mechanical note for whoever words the kinds" IS NOW HISTORY.** The
> `evidence` field is exempt from `XSS::STRIPPED_SUBSTRINGS` (`XSS::PRESERVED_KEYS`), under the same
> ruling and with its render-path premise asserted by
> `Tests\Unit\Security\CodEvidenceIsNeverRenderedRawTest`. This document's own conclusion — that
> the right fix was an exemption in the middleware rather than a vocabulary chosen around it — is
> what the owner authorised.
>
> **STILL OPEN, AND NOT ENGINEERING'S**: the ruling's *"Mandatory independent financial and security
> review"*, the GATE F promotion of the draft (a persistent migration on a money path), and naming
> the evidence KINDS, which remains blocked on an actual provider contract.

**WHY IT IS HERE AND NOT IN `OWNER-DECISION-PACKAGE.md`.** That file's declared-decision and open
counts are ratcheted by `Tests\Unit\Governance\OwnerDecisionBriefQuotesMeasuredFiguresTest` against
its own quoted figures, so adding a `### J<n>` heading there moves two numbers in a second document.
This lane was instructed not to touch those counters. **The integrator should fold this section into
the package as `J270`'s second limb and re-derive the figures once**, under one pair of hands. The id
is cited from first-party source
(`CodCollectionService::collectorDoesNotBelongToThisStore()`'s docblock), so it has to be findable
in the meantime.

---

## The question in one sentence

`J270` asks the owner **which evidence kinds are authoritative, per collector type.** This limb asks
**who decides which collector type an event has** — because today the merchant recording the event
does, by posting a string, and that string is the key the evidence rule is looked up under.

## The mechanism, measured

`CodSettlementRule::evidenceIsAuthoritative()` reads

```php
$kinds = (array) config('cod.authoritative_evidence.' . $collectorType, []);

if ($kinds === []) {
    return true;          // the approved minimum: evidence present and non-empty
}
```

and `$collectorType` is `$event->collector_type`, i.e. the value the merchant posted to
`POST /cod-collection` and `CodCollectionService::record()` stored.

`config/cod.php` ships with all three cells empty, and an empty cell means **true**. That default is
right and is `J270`'s own reasoning — denying would make the workflow inert, which is the
closure-by-disablement `J57` refused in terms. **But it is also what makes this limb live the moment
the owner answers the first one:**

| `config('cod.authoritative_evidence')` | a merchant records `collector_type` | the rule applied |
|---|---|---|
| all cells empty (today) | anything | the approved minimum |
| `courier` filled, `merchant` empty | `courier` | the owner's courier rule |
| `courier` filled, `merchant` empty | **`merchant`** | **the approved minimum — the courier rule never runs** |

So the *first* owner answer that tightens one collector and not another can be stepped around by
naming the other collector, by a merchant who holds `Manage Order` on their own order.

## What this lane fixed, and what it deliberately did not

**Fixed, because it needed no decision:** the collector id is now resolved. A `courier`
`collector_id` must be a `delivery_boys` row whose `store_id` is the ORDER's, and a `merchant` one
must be the order's store's own owner or a user rooted in that owner's tenant by `User::creatorId()`
(`CodCollectionService::collectorDoesNotBelongToThisStore()`). The draft migration's own prose had
claimed that rule existed and it did not. `delivery_company` keeps the positive-integer check,
because no delivery-company table exists to resolve it against, and that is stated at the draft and
pinned in both directions by
`CodSettlementWorkflowTest::test_a_delivery_company_collector_is_still_only_a_positive_integer`.

**Not fixed, because every available answer is a business rule:**

1. **May a merchant self-attest a COURIER's collection at all?** Already deferred to `J270` in
   `OrderPolicy::recordCashCollection()`'s docblock, and correctly: `Manage Order` currently permits
   it, and narrowing it needs either a second permission name (which no role holds until somebody
   seeds it, i.e. a permanent 403) or a rule about which collector types a merchant may name.
2. **And if they may, is their choice of `collector_type` binding?** This limb. An event whose
   collector type is caller-chosen means the evidence rule's SUBJECT is caller-chosen, and the
   wording of the kinds cannot fix that.

**Engineering must not pick for the owner, because each option changes who may record what:**

| option | consequence |
|---|---|
| **A. Leave it** — the merchant names the collector type; the owner's per-type rules apply to whatever they name. | Simplest, and honest about what `Manage Order` already permits. The table above is then the documented behaviour rather than a hole, and the merchant's name is on the row (`recorded_by` is `auth()->id()`, never request input, so a forged attribution is still attributable). |
| **B. Derive `courier` from the order.** An order carrying a `deliveryboy_id` is a courier collection and nothing else may be recorded against it. | Closes the step-around for the common case. Needs a decision about an order with no assigned driver, and about a collection by a driver who was never assigned — a real operational case on a courier round. |
| **C. Require the strictest configured rule** when the cells disagree. | Needs no new field and no order predicate. But it means filling ONE cell tightens ALL collectors, which is the opposite of `J270`'s own "the three collectors are not alike" reasoning, and could withhold a credit the owner never meant to withhold. |
| **D. Narrow who may name each type** — a merchant may record `merchant`, and a `courier` event needs the courier's own confirmation. | The strongest, and the largest: it needs a driver-side recording surface, which is a product increment rather than a rule. |

## What is true in the shipped code today

- **No cross-tenant exposure.** The order comes from `OrderPolicy::recordCashCollection()`, the
  event's `store_id` is `$order->store_id` and never `getCurrentStore()`, and the collector id is
  now resolved against the order's own store. An independent tenant/authorization review of this
  work found no cross-tenant and no principal-confusion hole.
- **No money moves on an unevidenced event.** `CodSettlementRule::refusalForCredit()` refuses the
  wallet credit for any COD order with no settling collection event, at all four credit readers.
- **The trail is unverified, not destroyed.** `recorded_by` is the session's user, so every event
  names whoever typed it in.

So this is a **wording-and-authority** question with a money consequence, exactly like `J260`, and
not a live defect. It becomes live the day the first `authoritative_evidence` cell is filled.

## One mechanical note for whoever words the kinds

**Stored `evidence` is not byte-identical to what the merchant typed.** `XSS::handle()` deletes the
substrings `&lt;`, `&gt;`, `javascript` and `alert` from every non-credential request value
(`XSS::STRIPPED_SUBSTRINGS`), and the recording door's `evidence` field is not exempt. So a
configured kind containing one of those four substrings could never be matched by any real event,
and an evidence reference that happens to contain one is stored with it removed. It is worth knowing
before the kinds are worded; it is not a reason to word them differently from what the business
needs, because the right fix if it ever bites is an exemption in that middleware, not a vocabulary
chosen around it.

**And the evidence length is now bounded at 16,000 characters**, not 65,535: Laravel's `max` rule
counts characters and the draft's column holds 65,535 **bytes**, which Arabic exhausts at about
32,000 characters. Any kind the owner words will fit; a pasted document would not have fitted the
column either, it would have been silently truncated.

## Where the instruments are

| claim | instrument |
|---|---|
| a filled cell binds every collector type a CALLER could name, and only its own when the type was DERIVED | `Tests\Unit\Commerce\CodEvidenceDecisionTest::test_a_filled_cell_binds_every_collector_a_caller_could_name` — **this row asserted the OPPOSITE until 2026-12-04**, when the owner ruled that *"caller-selected strings must not determine which security or evidence policy applies"*. The old case pinned the non-binding as a FEATURE of the keying, which it is for a type the platform derives and was the defect for one the caller names. The keying survives where it means something: `Tests\Unit\Commerce\CodEvidencePolicySubjectTest::test_a_couriers_own_confirmation_is_judged_by_the_courier_vocabulary_alone` |
| all three cells ship empty | `CodEvidenceDecisionTest::test_the_authoritative_evidence_decision_ships_unset` — invert it, naming the decision, when `J270` is answered |
| the collector id is of the order's store | `Tests\Feature\Commerce\CodSettlementWorkflowTest::test_a_courier_collector_must_name_a_delivery_boy_of_the_orders_store` and `::test_a_merchant_collector_must_name_a_user_of_the_orders_store` |
| `delivery_company` is unresolvable by design | `CodSettlementWorkflowTest::test_a_delivery_company_collector_is_still_only_a_positive_integer` — fails the day a `delivery_companies` table appears |
