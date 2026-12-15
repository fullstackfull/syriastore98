# Release blockers — what must be settled before this platform is released

**This register exists because of an owner decision, not as an engineering convenience.** On
2026-11-30 the owner answered `J44` — the five public policies — with *"Keep them owed, block release
on them."* That answer only means something if there is somewhere for "blocks release" to be written
down and checked, so this is that place.

## The rule this register follows

**A RESOLVED BLOCKER IS DELETED, NEVER TICKED.** The same rule as
`.github/known-test-outcomes.json`, and for the same reason: a list where resolved items accumulate
with a tick stops being read, and a reader cannot tell a stale tick from a live one. Where a blocker
can be machine-checked, it is, **in both directions** — an undeclared blocker fails, and a declared
blocker that has quietly been resolved fails too, so the entry has to be removed deliberately.

**This register does NOT absorb the two it points at.** CLAUDE.md §4.1 requires the Phase 01 release
gates and the security incident to be preserved and *separately* tracked, and copying them here would
create a second copy that drifts. They are named, with their home, and nothing about them is restated.

---

## 1. The five public policies are unwritten — `J44` / `CTRL-003`

**Owner decision, 2026-11-30: keep them owed, block release on them.** No placeholder, no draft, no
interim notice.

`App\Support\Platform\PlatformContent::LEGAL_DOCUMENTS` carries five documents, each declared with
`'default' => null, 'owed' => true`:

| key | document |
|---|---|
| `terms` | Terms of service |
| `privacy` | Privacy notice |
| `acceptable-use` | Acceptable use |
| `refunds` | Subscription, billing and refunds |
| `data-processing` | Handling your customers' data |

**The words bind the business, so engineering did not invent them.** The editor, the public page and
the operator-only write guard all exist and are tested; what is missing is only the text.

**The public page is already honest about it, which is why this is a release blocker and not a
defect.** `resources/views/platform/legal.blade.php` renders an unpublished document as its summary
plus a *"not published yet"* tag, and where some are published and some are not it prints, in both
languages: *"A document marked as not published yet is a description of what it will cover, not
terms, and nothing in it is binding on you or on us."* So nothing misleading is published while this
blocker stands. What a release would ship is a storefront platform with **no terms of service** —
which is a commercial and legal exposure of the business, not a broken page.

**Checked by `tests/Unit/Governance/ReleaseBlockerRegisterTest`, in both directions:** every document
that is still owed must be named in the table above, and a document that has acquired text must be
REMOVED from it. Adding a sixth legal document, or filling one, fails the test until this entry is
brought into line.

**Resolution:** the owner supplies the five texts, in Arabic and English, and says which language is
authoritative where they differ. Then this section is deleted.

---

## 2. Phase 01's surviving release gates — tracked elsewhere, deliberately

Three environment blockers and the human-acceptance clause survive Phase 01 and are listed with their
full reasoning in **`docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md` §"The release blockers
that remain"**. They are not restated here. Read them there.

## 3. Security incident #120 — tracked elsewhere, deliberately

Separate and unresolved. It is coordinated independently of the development work and nothing in this
repository resolves it. **No restricted finding, reproduction detail or confidential remediation
belongs in this register**, which is a development document in a repository.

## 4. Human acceptance — no measurement substitutes for it

Named rows only, with their home:

- the Phase 03 storefront captures (`P03-A-02`)
- the two platform screens (`E6`), the Phase 2.5 premium surfaces (`E1`), Flutter visual evidence (`E2`)
- the security attestation's human checklist (`E3`)
- the newly owed Store 360, KYC, CTRL and operations/incidents screens — asserted bilingual, **none**
  put through the compositing contrast harness with `APP_DEBUG` off

Each is in `OWNER-DECISION-PACKAGE.md` §6 with its evidence state. **Nothing in this repository can
grant any of them**, and no engineering report is a substitute. The `#137` comprehensive audit
obligation sits with them.

The audit's **engineering** half has its own findings register,
`docs/development/AUDIT-137-FINDINGS-REGISTER.md`. It exists to be read alongside this file, not
instead of it: its §3 lists what it does not discharge, and the first item is the human security
attestation named above. A reader who has only the findings register has the engineering picture
and none of the acceptance picture.
