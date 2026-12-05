# The line-keyed inventory class, counted

**2026-12-01. Read-only enumeration.** Nothing was re-pointed, no inventory was edited, and
`CLAUDE.md` was not touched. Requested after a third instance of this class broke in one day and
the instruction file's own figure was wrong twice — five, then six, then seven.

## The answer first

| population | size | would anything tell you it had gone stale? |
|---|---|---|
| **ENFORCED** — a line number reaches an assertion | **6** | yes, a red test |
| **UNGUARDED but line-keyed** — in `app/`, nothing asserts it | **1** | **no** |
| **DOCUMENTARY in tests** — a line cited only in a comment | **447 files** | no |
| **DOCUMENTARY in docs** — a line cited in prose | **302 files** | no |

**Red right now on the integration tree: 4 failing methods across 3 of the 6.** Scanned 1,651 PHP
files (comment-stripped with PHP's tokenizer) and 475 Markdown files; 5,129 citations resolved and
probed.

## The enforced six

Keyed on a line, asserted, so staleness surfaces as a red test.

| # | ratchet | keyed to | re-pointed by | state now |
|---|---|---|---|---|
| 1 | `ResidualTenancyExposureTest` | 6 `'path:line'` strings inside `assertSame` | by hand from the failure diff | green (repaired earlier today) |
| 2 | `EloquentScopeBypassInventoryTest` | 3 `'path:line'` strings inside asserts | by hand | green |
| 3 | `GatewayClassificationInventoryTest` + `PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md` | const of `'path:line'`, asserted; also reads the doc | by hand | green |
| 4 | `SettingsRefusalNamesEveryFieldTest` | `REPAIRED` as **`line => handler`**, 10 keys — **no filename in the token at all** | **nothing** | **RED (2 methods)** |
| 5 | `StoreAndStaffRefusalNamesEveryFieldTest` | same shape, 4 keys | **nothing** | **RED (1 method)** |
| 6 | `SecurityLogInventoryTest` + `P01-OBSERVABILITY-INVENTORY.md` | the line numbers live in the **doc**; the test computes them from source and compares **both ways** | `docs/development/phase-1/tools/resync-observability-inventory.py --write` | **RED (1 method)** |

**Only one of the six has a tool.** Four are re-pointed by hand from the failure output; two have
nothing at all.

### The shape that is invisible to any filename-based search

Rows 4 and 5 key on a **bare integer** — `172 => 'handler'` — with the file named only in a
docblock. No `file.php:123` token exists anywhere in them, so every detector built around a
filename misses them. That is the spelling nobody thought of, and it is the pair that broke today.

### And row 6 shows why `path:line` is the wrong primitive

The live failure is not a missing log line. The inventory documents

> `` `app/Http/Controllers/AccountProfileController.php:2014` | A refund request carried attachments to a store that accepts none; nothing was stored ``

and that `\Log::warning` is now at **2096** — a **+82 shift**, same file, same message, same call.
Because the key is `path:line`, the ratchet reports it as an **undocumented** line: the entry did
not rot, the *key* did. A key built from the message or the enclosing method could not have failed
this way.

## The seventh: line-keyed and guarded by nothing

`app/Http/Controllers/PaymentController.php`'s `(Measured anchors: …)` docblock cites four
positions — `DB::beginTransaction()` `:4529`, `DB::commit()` `:4704`, `$owner->email` `:4760`,
`OrderCompleteBinding::remember()` `:4849`.

**All four are accurate today** — checked line by line. **Nothing asserts them.** The only file that
mentions the block is `PaymeraPostCommitClaimTest`, in prose, with no reference to the numbers. Its
own docblock records it going stale **three times**, once by the very edit that was correcting it.
It sits in `app/`, so it is outside the `tests/` and `docs/` scan and would not appear in any
future count made the same way.

## Two the instruction file lists that are NOT line-keyed

Worth correcting before anyone converts the class, because converting something that is already
safe is wasted risk:

- **`StoredFilePathSafetyTest`** — absent from all four detectors. Keyed by **file and count**, not
  line. (The skill's §6b already says so; the count of "six" does not.)
- **`OwnedPathRawQueryInventoryTest`** — keyed on a **statement fragment**
  (`"where('id', \$order->getKey())"`), which survives any insertion above it.

## The documentary population, which is the larger problem and the quieter one

Nothing in CI reads these, so they rot in silence and a reader cannot tell a stale citation from a
wrong claim.

- **447 test files** cite a line only in a comment. **147 hard-stale signals across 104 of them.**
- **302 docs** cite a line in their content. **1,364 hard-stale signals across 112 of them.**

Worst offenders: `discovery/05-SECURITY-AND-QUALITY-AUDIT.md` (112), `discovery/03-FEATURE-MATRIX.md`
(77), `phase-1/P01-IN-REVIEW-AUDIT-FINDINGS.md` (74), `discovery/07-SAAS-GAP-ANALYSIS.md` (63).

**"Hard-stale" is a floor, not a measure of accuracy.** The three signals are facts — the file is
gone, the line is past end-of-file, or the line is blank or comment-only. A citation can be stale
while still pointing at plausible code, which is the 12-of-13 case measured earlier today where
**every claim was true and every number wrong**. So the real figure is higher than 1,511 and cannot
be obtained by machine.

## Method, and the mistake it made first

**The safe set is what was enumerated**, per `CLAUDE.md`: a reference to a place in a source file is
line-keyed **by default** unless it names a method, a symbol or a handler. Four detectors, because
the forms differ and the fourth carries no filename: attached `path:line`; a detached `:NNN` near a
file mention; a declaration with ≥2 bare-integer `NNN =>` keys; and code that splits a source file
and indexes it. Reflection (`getStartLine()`) is treated as **safe** — it computes the line, so it
cannot drift.

**The first pass under-counted, and the cause is the trap this project documents.** Comments were
stripped with a regex that removed `/* */` before `//`. A `//` comment in
`ResidualTenancyExposureTest` contains the text `app/Http/**` — which contains a slash-star — so it
opened a block comment that ran to the next close marker and swallowed **12 live array entries**.
The most line-keyed inventory in the repository reported **zero** code citations. That is
`CLAUDE.md`'s *"a comment delimiter inside a comment makes the prose after it live"*, and the Blade
compiler's `storeUncompiledBlocks()`-before-`compileComments()` ordering, reproduced in a tool built
to avoid exactly that.

Rebuilt on PHP's `token_get_all()`, which cannot be fooled by comment syntax inside a comment or a
string. The enforced count went 15 → 21 candidates and the int-keyed maps 2 → 5.

**Comments are separated rather than discarded**, which is a deliberate departure from the brief's
"strip comments first": a citation in a code string is *asserted* and something tells you when it
rots, while a citation in a comment rots in silence. Those are different answers to the question
being asked, so collapsing them would have lost the larger half. Stripping is still needed so that
prose *about* a citation — such as a discharge note quoting the `:988`/`:1014` it replaced — is not
counted as one.

## Correction, 2026-12-02: the seventh was NOT unguarded, and the detector could not see why

**The claim above — *"All four are accurate today … Nothing asserts them"* — is wrong in its
second half.** `PaymeraPostCommitClaimTest::test_the_cited_anchors_still_name_what_they_claim`
did assert all four, and had done since the block had already rotted twice (its own docblock
says so in as many words): it `strstr`s the
`(Measured anchors:` marker out of `PaymentController.php` at run time, extracts the
`` `token`:line `` pairs with a regex, and asserts that each cited line of the file contains its
token. Measured on 2026-12-02 by reverting the conversion and re-running: the old test is **RED**
on a 190-line insertion above the block, and its message is *"Expected: `}` / To contain:
DB::beginTransaction"*.

**Why this census could not see it, and the blind spot is one it had already named.** The
assertion holds **no citation at all** — not a `path:line`, not a bare `NNN =>`. The key lives in
`app/`, in a comment, and the test reads it out of there. All four detectors look for a citation
*written in* the file they scan, so a ratchet whose key is loaded from somewhere else is invisible
to every one of them. That is the same shape as the §"shape that is invisible to any
filename-based search" note about rows 4 and 5, one step further out: **the spelling nobody thought
of was "no spelling".**

**The correct classification is therefore EIGHT enforced, not six-plus-one-unguarded** — and the
practical consequence runs the other way from the one this document drew. The seventh was NOT the
cheap case to convert because nothing would notice; it was the case where a conversion had to
replace a live assertion with a better one, and the block's own history (ten rots, one of them by
the edit correcting it) made it the most expensive line key in the repository.

**Converted 2026-12-02.** The block now names the four anchors by method and ORDER
(`getProductStatus()`, `DB::beginTransaction()` then `DB::commit()` then `$owner->email` then
`OrderCompleteBinding::remember()`), and the test asserts presence, uniqueness within that method,
that order, and that no line citation has come back. Done at **zero line delta** (6,527 lines
before and after, and `getProductStatus()`'s span unchanged -- not quoted, because a line pair in
prose is the key this conversion removed, and the first draft of this paragraph quoted one that was
already off by one against the fixed brace walk), so none of the 22
observability-inventory rows below it moved and no resync was needed — which was the second reason
to convert, since re-pointing the old key required ADDING prose to this file and therefore moving
those rows every time.

## Not done, deliberately

No citation was re-pointed and no inventory edited. The shape of the class argues that the right
fix may be **conversion to symbol keying** rather than correcting numbers — row 6 is the clearest
case, where the key rotted while the fact did not — and that is one decision to take over the whole
list rather than six.
