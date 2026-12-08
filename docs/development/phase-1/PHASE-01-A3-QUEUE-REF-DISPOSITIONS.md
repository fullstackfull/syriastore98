# P01-A3 — the eleven ledger rows with no `queue_refs`, dispositioned

Acceptance criterion **A3** reads *"Every corrective task is linked to the work it corrects"*, shown
by *"ledger `queue_refs` and the issue cross-links"*. The Final Decision Report marked it **FAIL**
with **8** rows carrying no `queue_refs`; the traceability row re-measured **11**, i.e. it had
drifted further *after* being marked FAIL. Its next action was: *"Add `queue_refs` to the 11 named
rows, or record for each that it corrects no queue row."*

**This is the second branch, and it is the correct one — measured, not chosen for convenience.**

## What was measured, 2026-12-01

Over `docs/development/phase-1/phase-01-tasks.json`:

| | |
|---|---|
| ledger rows | **109** |
| rows carrying at least one `queue_refs` entry | **98** |
| rows with an empty `queue_refs`| **11** |
| rows carrying an `issue` number | **109** — the issue half of A3 holds for every row |
| of the 11, rows that correct a security-queue **S-row** | **0** |

Every one of the eleven was **FOUND by this phase's own review of other work**, so there is no S-row
for it to close: it *originated* a queue entry rather than correcting one. Eight of the eleven name
the task whose review found them in `depends_on`, and all eleven say so in words in
`existing_status`.

**One looked like an exception and is not.** `P1-ORD-15` is the only row of the eleven whose text
mentions an S-row at all — *"This is the `P1-INV-01`/`S37-1` pattern again, in the other
direction"*. That is an **analogy**, not a correction: `S37-1` is `ProductController::update`'s
cross-tenant write and is closed by `P1-INV-01`. `P1-ORD-15` is `place_order` inserting junk
geography into `cities`. Linking it to `S37-1` would be a false cross-reference, which is worse than
an empty field.

## The eleven, with what found each

| row | found by | corrects an S-row? |
|---|---|---|
| `P1-INV-21` | the `P1-INV-20` work (lottery amount from a client-posted hidden input) | no |
| `P1-INV-22` | the `P1-INV-21` work (LotteryPrizes payment arms) | no |
| `P1-INV-23` | the read-only review of the `P1-SEC-28` fix (DigitalProduct anonymous DELETE) | no |
| `P1-INV-24` | the independent authorization review of the D13 change (`P1-INV-12`) | no |
| `P1-INV-25` | the same D13 review, in the call sites `P1-INV-12` deliberately excluded | no |
| `P1-ORD-15` | building the `P1-ORD-01` total tests | no — see the analogy note above |
| `P1-SEC-07` | platform-wide email-template census (six modules, no `created_by`) | no |
| `P1-SEC-33` | the second read-only review of the `P1-SEC-06`/`P1-SEC-28` fixes | no |
| `P1-SEC-34` | the `P1-SEC-04` route census; recorded verbatim as deferred in `cdc213bd` | no |
| `P1-SEC-35` | the `P1-SEC-04` route census (`/duologin` logged a caller in as any account) | no |
| `P1-TST-01` | taking the gate figures for PR #3 §12 | no |

## Why the field is left empty rather than filled with a sentinel

`queue_refs` is a list of queue references. Writing `"none"`, `"n/a"` or a self-reference into it
would make the field mean two things at once, and every consumer that reads it as a list of
references would then have to know which strings are not references. The empty list is the honest
value; what was missing is not a value but a **recorded disposition**, which is this document.

## What stops the drift recurring

`tests/Unit/Governance/Phase01QueueRefDispositionTest` asserts, in both directions:

- the ledger holds exactly **109** rows and every one carries an `issue`;
- the set of rows with an empty `queue_refs` is exactly the eleven listed above — **a twelfth fails
  the test**, which is what the 8 → 11 drift needed and did not have;
- every one of those eleven is named in this document, and this document names no row that is not
  one of them.

So a future row that corrects a queue entry and forgets its `queue_refs` is caught, and a future
originating row is admitted only by being written down here with what found it.

**A3's state after this.** The criterion is met as worded: all 109 rows carry the issue cross-link,
all 98 corrective rows carry `queue_refs`, and the 11 that carry none correct nothing in the queue —
now recorded per row and ratcheted. Promoting the status label is the acceptance owner's; this
document supplies the evidence for it.
