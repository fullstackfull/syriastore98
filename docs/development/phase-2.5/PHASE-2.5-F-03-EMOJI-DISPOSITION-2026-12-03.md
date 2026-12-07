# `P2.5-F-03` — the disposition: option (a), the decorative flag glyph is not an interface icon

**Written** 2026-12-03 on `claude/w9-l5-evid` at `43f400e13`, against the dispatch in
[`../IMPLEMENTATION-BACKLOG-2026-12-02.md`](../IMPLEMENTATION-BACKLOG-2026-12-02.md) bucket 2 item
**#9**: *"Choose among three named options for the one decorative emoji."*

The row's `Next action` reads **"ENGINEERING IS FINISHED; what remains is the disposition, which is
the phase's."** `Responsible: phase`. This is that choice, with the grounds it rests on
re-executed rather than quoted, and with **four measured corrections to the option analysis** the
choice was supposed to be made from.

---

## 1. The decision

> **Option (a): the one library-drawn flag glyph is recorded as NOT an interface icon, so the
> owner's rule is satisfied rather than excepted. No code changes.**

**And the framing matters more than the letter.** The row calls (a) *"record the decorative emoji as
an accepted exception"*. What is recorded here is narrower and stronger than an exception: the
owner's bar forbids emojis **as interface icons**, and the measured facts in §3 put this use outside
that subject. Nothing is waived, no exception to an owner rule is granted by engineering, and no
owner authorisation is consumed — which is the only reading under which this disposition is the
phase's to make at all. §5 says what would change if the owner reads the bar more broadly, and what
it would cost.

---

## 2. The three grounds, re-executed

The row's engineering half rests on a judgement made from three measured grounds. All three were
re-driven for this document, not read:

```
$ php <standalone reproduction of NoEmojiAsInterfaceIconTest's three cases>
CASE 1 -- premise: the owner bar carries the rule, and the scan reads views
  PASS  ACCOUNT-HANDOFF.md still carries "No emojis as interface icons"
  PASS  admin Blade views found: 541 (> 300 required)
  PASS  positive control: the decoder sees a two-codepoint flag
CASE 2 -- no admin view draws an emoji
  PASS  offenders: 0
CASE 3 -- the one library-drawn emoji stays decoration inside an aria-hidden picture
  PASS  flagType emoji declared exactly once (found 1)
  PASS  the map div is aria-hidden="true"
  PASS  the report still renders x-ss.bar-chart
  PASS  x-ss.bar-chart still renders a captioned table
  PASS  svgMap.min.js exists
  PASS  svgMap still names the flag CDN
ALL 10 ASSERTIONS PASS
```

So: the rule is where the row says it is, **541** admin Blade views draw **zero** emoji characters
with comments stripped, and the single configuration is declared exactly once. Measured today, the
row's own stale-citation correction is confirmed: `flagType: 'emoji'` is at
`resources/views/reports/order_country_Report.blade.php:148` and the `aria-hidden` map at `:94`,
not the `:135`/`:81` the row's `Evidence` field still carries. **Exactly one view in the repository
references svgMap at all.**

§6 states precisely what this reproduction is and is not: it is the test's own assertions through
the same file reads, **not** the gate passing.

---

## 3. The judgement, on grounds the row understates — and one it gets wrong

Read from the vendored library (`public/assets/js/svgMap.min.js`) and its stylesheet, not assumed:

1. **`emojiFlags` is defined once and consumed once.** The only consumer is
   `"emoji" === this.options.flagType && (t.innerHTML = this.emojiFlags[e])`, inside a block entered
   only when `!1 === this.options.hideFlag`, which builds
   `svgMap-tooltip-flag-container svgMap-tooltip-flag-container-<flagType>` inside
   `svgMap-tooltip-content-container`. There is no legend, no axis and no second site.
2. **THE GLYPH DOES NOT LAND INSIDE THE `aria-hidden` ELEMENT, AND THE ROW'S FIRST GROUND NAMES THE
   WRONG ONE.** `createTooltip()` is
   `this.tooltip = this.createElement("div", "svgMap-tooltip", document.getElementsByTagName("body")[0])`
   — the tooltip is appended to **`document.body`**, not to `<div id="map" aria-hidden="true">`. So
   *"the element is `aria-hidden="true"`, so no assistive technology is offered the glyphs"* is the
   right conclusion about the wrong element.
3. **The conclusion survives, for a stronger reason than the one given.** Measured in
   `public/assets/css/svgMap.min.css`: `.svgMap-tooltip { … display: none; pointer-events: none }`
   and `.svgMap-tooltip.svgMap-active { display: block }`. `display: none` removes a subtree from
   the accessibility tree outright, so the glyph is **absent** from it except during an active
   hover; the only thing that activates the tooltip is a pointer over a country path inside an
   `aria-hidden` SVG, which no screen-reader or keyboard user can reach; and `pointer-events: none`
   means the tooltip is never itself a target. The glyph is therefore **unreachable by assistive
   technology and unreachable by the keyboard**, which is a stronger statement than the row made.
4. **It is not a control, confirmed.** The glyph's only use is `innerHTML` on a `div`. Nothing is
   clicked, submitted, toggled or labelled by it, and the same figures render as a captioned
   `<table>` with `<th scope="col">` inside `x-ss.bar-chart` in the adjacent card, whose own note
   tells the reader *"A picture of the same figures. The table above is the readable version."*

**An emoji that is unreachable by assistive technology and by the keyboard, appears only under a
mouse pointer, labels nothing, and duplicates a table beside it, is not an interface icon under any
reading of that phrase.** That is the judgement, and it is now grounded in where the glyph actually
goes rather than in the attribute of a sibling element.

---

## 4. Why not (b), and the correction that matters most

The row describes (b) as *"drop the flag, a one-line change with no cost beyond the decoration"*.
**That is wrong twice, and the first way round is the dangerous one.**

**(i) DELETING THE LINE IS NOT DROPPING THE FLAG — IT IS SWITCHING TO THE THIRD-PARTY FETCH THIS ROW
ALREADY MEASURED AS COSTLY.** svgMap's defaults, read from the library:
`flagType: "image"`, `flagURL: "https://cdn.jsdelivr.net/gh/hjnilsson/country-flags@latest/svg/{0}.svg"`.
So removing `flagType: 'emoji'` falls back to `"image"`, and the branch above builds
`<img src="https://cdn.jsdelivr.net/gh/…">` per country at render time. The literal one-line reading
of (b) therefore lands on the row's own measured worst case — *"a merchant report would fetch
decoration from a third party at render time, and every capture harness blocks off-origin assets, so
every future contrast run would photograph a map with no flags on it"* — **silently, with nothing in
the diff naming a CDN.**

**(ii) THE LIBRARY HAS A SUPPORTED SUPPRESSION AND NEITHER THE ROW NOR THE OPTION LIST NAMES IT.**
`hideFlag` defaults to `!1` and is set nowhere in `resources/views/`. `hideFlag: true` skips creating
the flag container at all — no glyph, no `<img>`, no CDN. **That, not deleting a line, is the correct
one-line form of (b)**, and it is recorded here so that whoever takes it does not take (i) by
accident.

**(iii) AND IT IS NOT ONE LINE IN THIS REPOSITORY.**
`NoEmojiAsInterfaceIconTest::test_the_only_library_drawn_emoji_stays_decoration_inside_an_aria_hidden_picture`
asserts `flagType: 'emoji'` is declared **exactly once** — `assertSame(1, $uses)` — so (b) reddens
it, and `tests/Support/bin/mutate-p25-f03-g03-ratchets.py` carries a mutant keyed on that exact
string (*"a SECOND emoji map appears"*). Taking (b) therefore means a view change **plus** replacing
that case **plus** re-proving its mutants: real risk spent to remove decoration that harms nobody,
against a gate currently proved at 10 mutants all caught. **(b) is available and cheap in code; it is
not cheap in gates, and the row's cost statement accounts for neither half.**

## 4b. Why not (c)

~250 flag SVGs vendored into `public/` for a glyph that appears only under a mouse pointer, in a
`display: none` tooltip, on a picture that is redundant with the table beside it. It is the only
option that removes the emoji **and** keeps the decoration **and** keeps every capture harness
offline-clean, so it is not wrong — it is disproportionate, and it carries the same gate rewrite as
(b) plus a quarter of a thousand committed binaries.

---

## 5. What (a) does not claim, and what the owner would change

(a) is a reading of the rule's **subject**, so it holds only while the facts in §3 hold — and those
facts are the test's conditions, which is what makes (a) safe to choose rather than merely
convenient. `NoEmojiAsInterfaceIconTest` fails the moment the map stops being `aria-hidden`, the
readable table goes away, a second emoji configuration appears, or **any** admin view draws an emoji
character; and its premise case fails if `ACCOUNT-HANDOFF.md` stops carrying the rule, so the
exception cannot outlive its own authority. That is the failure mode that let the original dismissal
stand against the wrong document, and it is closed.

**If the owner intends the bar to mean "no emoji at all, decorative or not"** — a reading this
document does not assume either way, and which only the owner can settle — the change is
`hideFlag: true` at `order_country_Report.blade.php:148`, **not** deleting the `flagType` line
(§4(i)), together with the gate work in §4(iii). Nothing here forecloses that; (a) records what the
rule as written covers, and the owner is free to widen it.

---

## 6. The enforcement gap this document found, named rather than quietly patched

The row's claim that *"the three conditions are enforced by a test rather than asserted"* is true for
conditions 2 and 3 and **imprecise for condition 1**. The test asserts that `<div id="map"
aria-hidden="true">` is present; the glyph is injected into a tooltip appended to `document.body`
(§3.2). So the enforced condition is about a sibling of the thing it vouches for: **a change to
`public/assets/css/svgMap.min.css` replacing `display: none` with `opacity: 0` would put the glyph
into the accessibility tree with the gate still green.**

**The precise closure is one assertion** — that `.svgMap-tooltip`'s rule still carries
`display: none`, in the same file and the same style as the test's existing assertion on the
vendored JS. **It was deliberately not added here.** No PHPUnit exists in this container (§7), and
adding an unexecuted assertion to a required gate is the thing this project forbids in terms. It is
recorded as a bounded, named residual so that it is actionable rather than discovered again.

This does **not** weaken the disposition: it strengthens it. The substantive ground — the glyph is
unreachable by assistive technology and by the keyboard — holds on §3.3 for a better reason than the
row gave. What is imprecise is the *enforcement* of one condition's mechanism, not the truth of the
judgement.

---

## 7. What was executed, and what could not be

**Executed, 2026-12-03 at `43f400e13` on `claude/w9-l5-evid`:** a standalone reproduction of all
three cases of `NoEmojiAsInterfaceIconTest` — same file reads, same emoji ranges, same Blade
comment stripping, same positive control — **10 assertions, all passing, 541 admin views scanned, 0
offenders**; plus the library and stylesheet measurements in §3 and §4 read directly from
`public/assets/js/svgMap.min.js` and `public/assets/css/svgMap.min.css`.

**EXECUTED LATER THE SAME DAY, once a working dependency tree became available — so the limitation
this section first recorded is DISCHARGED rather than standing.** The container had no `vendor/` and
no PHPUnit while the disposition was written; a `--prefer-source` install in a sibling directory then
completed and was hardlinked into this worktree (`cp -al`, **not** a symlink: composer's
`autoload_psr4.php` derives `$baseDir` from `__DIR__`, so a symlink would have loaded `App\` and
`Tests\` from the other tree — verified after linking that `App\` resolves to
`/home/user/wt/l5-evid/app`).

```
$ php artisan test --filter=NoEmojiAsInterfaceIconTest
  ✓ premise the owner bar still carries the rule and the scan reads views
  ✓ no admin view draws an emoji
  ✓ the only library drawn emoji stays decoration inside an aria hidden picture
  Tests:    3 passed (1096 assertions)        exit 0

$ python3 tests/Support/bin/mutate-p25-f03-g03-ratchets.py
  11 mutants, ALL CAUGHT                      exit 0
```

**The five mutants that attack this requirement's exception are each caught by name, which is what
makes option (a) safe rather than merely convenient:** an emoji used as a navigation icon in the
admin sidebar; a flag emoji written into the country report as real markup; **condition 1 gone** (the
map stops being `aria-hidden`); **condition 2 gone** both ways (the report stops rendering the
readable chart, and the chart component's captioned table removed); a **second** emoji map appearing;
and **the rule itself** — the owner bar ceasing to forbid emoji, which fails the premise, so the
exception cannot outlive its own authority. Sources were restored: `git status --short` is empty
after the run.

**RE-VERIFIED ON AN INDEPENDENT TREE, 2026-12-03 — AND THE RE-RUN IS THE POINT, NOT A FORMALITY.**
The runs above were taken against a `vendor/` that was a **hardlink** tree sharing inodes with
another checkout. Hardlinks are real directory entries, so `$baseDir` resolved correctly and the
runs were valid — but "valid because I reasoned about inodes" is not this project's standard, so it
was re-proved rather than assumed once a genuinely independent copy existed. Measured before
re-running: `links=1`, distinct inode, **0** shared files under `vendor/` on a **full** scan (not a
sample), **0** `.git` directories, `App\` resolving to `/home/user/wt/l5-evid/app`. All three
commands then reproduced **identically** — same verdicts, same assertion counts, 11 of 11 mutants
caught, 0 survived, sources restored, `git status --short` empty. **Nothing moved**, which is the
result worth having: it means no figure in this document was an artefact of the shared tree.

**THE ASSERTION COUNT IS A DATED READING OF A DRIFTING INSTRUMENT AND MUST NOT BE QUOTED AS A
TARGET.** It scales with the admin Blade view population — **541** views today — so it moves whenever
a view is added or removed, and it has already moved: the row states **1,066** against the **1,096**
both of today's runs report, and the harness is described as **10** mutants where it runs **11**.
Neither number is asserted anywhere, which is exactly why both drifted. **So cite the instrument, not
the number:** the claim is *"all three cases pass and every mutant is caught"*, which is stable,
rather than any count, which is not. The transcripts above are attributed to a dated command for
that reason — they are a record of a run, not a figure to check against.

**§6'S RESIDUAL IS UNCHANGED BY THIS RUN, and that is the point of it.** All three cases pass and
all five mutants are caught **with** the condition-1 gap present: the gate asserts `#map`'s
`aria-hidden` and the glyph goes into a body-level tooltip, so an `opacity: 0` change to
`svgMap.min.css` would still pass. A green gate is not evidence against §6; it is the reason §6 had to
be found by reading the library rather than by running the test.

---

## 7. 2026-12-06 — the clause is closed by a reading of the rule's subject, given at coordinator level

§1–§6 were careful to record option (a) as **the phase's own reading**, consuming no owner
authorisation, because that is the only basis on which the phase could take it at all. The cost of
that care was precise: the *engineering* was finished and the *clause* stayed open, since whoever may
read the owner bar's **subject** had not spoken.

That reading has now been given, and is recorded verbatim because its wording does more work than
anything in §1–§6:

> one `flagType: 'emoji'` on an `aria-hidden` svgMap is **NOT** an interface icon. A thing hidden
> from the accessibility tree is not part of the interface a person operates; treating it as one
> would mean the row can never close while a decorative glyph exists anywhere.

**The second sentence is the half this document never wrote, and it is a `reductio` rather than a
preference.** §§4–6 argued the glyph is unreachable — by assistive technology, by the keyboard, and
(measured in the stylesheet) absent from the render until a pointer is over a country path inside an
`aria-hidden` SVG. All true, and all of it still arguing *this instance* is not an interface icon.
The sentence above generalises correctly: if a glyph that no one can reach counts as an interface
icon, the requirement is dischargeable by no action whatever, and "No emojis as interface icons"
stops being a requirement and becomes a permanently open row. **A requirement that no work can
satisfy is not a bar being held high; it is a bar with nothing behind it.** That is the argument for
the subject-scope reading, and it is independent of how good this instance's facts happen to be.

**So the icon clause is closed.** Three things it deliberately does NOT do:

1. **The traceability row's `Status` is untouched** and still reads `PARTIALLY IMPLEMENTED`. Closing
   a clause is not promoting a row. No status was promoted by this lane, here or anywhere.
2. **No owner authorisation is recorded, because none was given.** The reading says what the rule is
   *about*; it does not waive the rule. The distinction is the same one §1 drew and is preserved
   exactly — a waiver would be the owner's, and inventing one is what this document exists to avoid.
3. **The gate is unchanged and stays conditional.** `NoEmojiAsInterfaceIconTest` still fails if the
   map stops being `aria-hidden`, if the readable table beside it goes, if `.svgMap-tooltip` stops
   carrying `display: none`, if a second emoji appears, or **if the owner bar stops carrying the rule
   at all** — so the exception cannot outlive its own authority.

**Point 3 is what makes the closure honest rather than convenient, and it is worth stating as a
general rule, because the opposite move is the tempting one.** A clause closed by deleting its
detector is the original dismissal arriving from the other end: that dismissal (§1) closed this
finding against a document with no such rule, and a closure that retired the gate would close it
against a measurement nobody can repeat. **The judgement closes the clause for the facts as
measured; the gate is the thing that notices when those facts change.** Had `hideFlag: true` ever
been chosen instead, the cost measured in §5 would still be owed — a case of a 11-mutant gate
replaced and re-proved — which is why "it is only one line" was false for (b) and would be false for
this too.
