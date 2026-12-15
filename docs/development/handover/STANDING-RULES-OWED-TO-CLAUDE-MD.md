# CLAUDE.md batched edit — drafted 2026-12-06, integrator

Nine items, each one a measurement a lane paid for. Kept to the shortest form that still
lets a reader act on it, per directive §7 ("keep documentation updates concise and batched").
Figures are NOT restated here; each points at the test or method that holds it.

## §1, Schema — narrow the lock-ordering claim
The existing text says "the lock goes on the COUNTS the decision rests on, and the snapshot is
pinned by whatever the caller read FIRST, so re-ordering the lock cannot fix it". The second
clause is too strong. ADD: it cannot fix it **when the caller has already read**; a transaction
whose FIRST consistent read is itself the locking read over the counts is sound. Lane B measured
shape D. The practical rule is unchanged: put the lock on the counts, and check what the caller
read before you got there.

## §1, Tests and modules — a docblock's claim about a NEIGHBOURING LAYER
A governed door in GROUP middleware holds the request before route middleware and before the
handler, so **every claim a docblock makes about a layer further along is unverifiable from
there and silently falsifiable.** Measured 2026-12-06: two executors each cited a protection
that could not speak for a held request -- one named route middleware, one named "the handler's
own operator test", which is worse, because a held request is defined by the handler never
running. This is the general form of the `D4` attestation hazard already recorded: when a gate
takes over a refusal, the check only the handler enforced is gone.

AND THE MUTANT THAT PROVES IT IS NOT THE ONE YOU EXPECT: replacing such a door's refusal with
`return $next($request)` **survives** on a route that carries a second gate one layer along, and
is catastrophic on its sibling that carries none -- measured on `plan-disable` (safe, mutant
looks equivalent) and `plan.delete` (plan deleted, no second approval). So "the route would
refuse it anyway" is a claim about ONE route, never about the door.

## §1, Model caching / Schema — two SQLite traps that are not type affinity
- `->first(['a','b'])` naming a column the table does not have **does not fail on SQLite**: the
  grammar double-quotes the identifier and SQLite resolves an unrecognised double-quoted
  identifier as a STRING LITERAL, so the query returns the column NAME as data. MySQL raises
  unknown-column. Different mechanism from type affinity and it reads as real data.
- `PRAGMA foreign_keys = OFF` is **silently ignored inside a transaction**, so
  `Schema::disableForeignKeyConstraints()` is not a tool any `RefreshDatabase` test has. A
  cascade test written with it reads as if it worked.

## §3, censuses — the comment trap's DANGEROUS direction
The recorded form is a census satisfied by prose about the thing it measures. The inverse is
worse and was measured 2026-12-06 (tenth instance): a handler that does **not** settle a pending
balance was classifiable as a SETTLER because a comment named the settling method -- i.e. the
defect the census was built to find, passing it. Strip comments on BOTH needles, not just the
one whose direction you are thinking about.

## §3, censuses — scope, and "declared somewhere" is not "declared in a way that applies"
Third instance on one branch: renaming a design system's BASE `.ss-label__required` rule left a
census green because a `[data-ss-theme="dark"] .modal-content` copy satisfied a whole-file
search. Pin the UNQUALIFIED rule. Same class as the 44px-target mutation that survived because
another component had the same rule.

## §3, mutation rosters — three ways a roster lies
- A mutation whose **equivalence argument describes an edit it did not make** proves nothing
  while reading as proof: one removed an opening `@permission` and left an orphaned
  `@endpermission`, so it measured Blade structure, not the gate.
- An anchor can become **ambiguous rather than absent** (2 hits where a figure block is
  character-identical to a sibling's). A roster treating hits as boolean mutates the wrong site
  and prints CAUGHT. Count hits; refuse on 0 AND on >1.
- A roster's apply/restore must restore **mode as well as mtime**. `shutil.move` of a backup
  carries the umask's mode, so a run can flip `routes/api.php` 755 -> 644 or drop a view's
  executable bit -- visible only as a `mode change` with an empty diff. The existing Blade-mtime
  note covers only mtime.

## §3 — WORK THAT SHIPPED AFTER ITS EVIDENCE
A third category beside "stale evidence" and "missing work", and invisible to every instrument
here because both halves are individually correct: a surface ships, the run that measured its
family predates it, and **no row says so, because a row records what it was asked about.**
Measured 2026-12-06: the operator support-access queue shipped 2026-12-05 and the appearance run
covering its family was 2026-12-01, leaving the one operator control surface with no appearance
measurement of any kind. The cheap instrument is the comparison, not the residual: for each
surface, when did it ship against when was it last measured.

## §3 — a clean reading of a surface with nothing on it is not a clean reading
A contrast or control census reporting `0/0` controls measured is not a pass; it is a surface
with nothing on it. Seed the state that makes the controls exist -- for an approval queue, grants
pointed at a SECOND operator so the viewer is not the grantee -- or an empty screen photographs
its own empty state and satisfies every absence assertion.

## §3 — two integration mechanics
- **`git merge-tree <base> <ours> <theirs>` (the old three-arg form) is NOT a conflict probe.**
  It reported zero conflicts for a merge that then conflicted in eight hunks. Use a real merge
  on a throwaway branch, or `git merge --no-commit` and read `--diff-filter=U`.
- **A conflict hunk whose sides are PROSE INSIDE ONE BLOCK COMMENT cannot be resolved by
  concatenation.** A side may be a continuation -- it ends with `*/` and never opens one -- so
  ours-then-theirs leaves live PHP after a `*/`. Split each side into prose and code, re-open a
  continuation with its own `/*`, and put the code line last. Two parse errors, 2026-12-06.
- And the figure a merge leaves in such a file is **wrong by construction**: keep both lanes'
  provenance (each is honest about its own tree, and short against the merge) and MEASURE the
  number by running the census. Expect several passes: PHPUnit stops at the first failed
  assertion, so a method's second figure is invisible until its first is right.

## §3 — the container's browser and capture path WORKS
Measured independently by two lanes on 2026-12-06 from a clean start: Playwright and Chromium
resolve and launch with an EMPTY `node_modules` (the global install serves), and the bootstrap
(`.env` from the example, `migrate`, the dev seeder, the operator-role script, `artisan serve`)
comes up first time. So a row or decision resting on "capture-frozen" or "memory-bound" should be
RE-MEASURED rather than believed -- it had been blocking five Phase 2.5 rows. Conditions that
still apply: `APP_DEBUG=false` AND `DEBUGBAR_ENABLED=false`, docroot confirmed through
`/proc/<pid>/cwd` before reading any figure, and the zero falsified by injecting a known-failing
colour and seeing the harness fail.

## §3 — correction to a stale claim in this file
§3 says `SettingsRefusalNamesEveryFieldTest` / `StoreAndStaffRefusalNamesEveryFieldTest` are
line-keyed. **Both have been symbol-keyed since 2026-12-01.** Remove them from the line-keyed
list; the list's own point is that converting something already safe is wasted risk.

---------------------------------------------------------------------------
ITEMS 10-17, added 2026-12-06 during the lane I merge. Each measured today.
---------------------------------------------------------------------------

ITEM 10 (§3, beside the mutation-roster guidance) — A FIX WRITTEN TO KILL A MUTATION
SURVIVOR NEEDS ITS OWN CLEAN RUN BEFORE IT IS BELIEVED. Lane L held five failures it had
reported as "suite-context dependent"; both causes were simpler and worse. Each failing
assertion had been ADDED in response to a surviving mutation, after the last single-file
run, so the suite run was the first thing ever to execute it. One named a test class under
the wrong directory (citation rot INSIDE an assertion written to close a mutation); the
other guarded an id-padding loop with `Order::max('id') !== null`, true for every table
except an empty one -- the only state the padding exists for. A roster `--check` validates
ANCHORS, so it confirms the mutation is caught and says nothing about whether the new
assertion passes on the clean tree.

ITEM 11 (§4.1) — THERE ARE THREE WAYS A ROW'S EVIDENCE CAN BE WRONG, AND THE THIRD IS
INVISIBLE TO EVERY INSTRUMENT: not stale evidence, not missing work, but A RUN WHOSE
RESULT NEVER REACHED THE ROW. Measured by lane H on four rows in one day, all three modes
present. It withdrew its own claim that nobody had run the Store 360 contrast harness:
somebody had, on 2026-12-01, with the same figures, recorded in
`docs/development/phase-6/evidence/adm-002-store-360-contrast-2026-12-01/README.md`. What
was stale was the bullet nobody updated. **Evidence recorded only in a traceability bullet
is invisible to any instrument that compares runs against ship dates** -- which is why a
run belongs in `evidence/<name>-<date>/` and why the 2026-12-01 run was findable while an
earlier one by the same lane was not.

ITEM 12 (§6, the storefront/theme paragraph) — `FileViewFinder` MEMOISES RESOLVED VIEW
NAMES AND `prependLocation()` DOES NOT CLEAR THE MEMO, so the first `main_file` resolved in
a process wins for every later request in it. Invisible in production (per-request
php-fpm; `laravel/octane` is zero occurrences in `composer.json`) and decisive in a test:
**any test rendering two different themes' pages in one PHPUnit process measures the first
theme twice.** Found by lane A the only way it could be -- a mutation that should have
failed did not: greentic's slot removed from greentic's own `$ssBlocks` still rendered,
because the greentic store was rendering stylique's `main_file.blade.php`. Clear the memo
between themes. A census of existing multi-theme render tests is under way; until it
reports, treat any such test as suspect.

ITEM 13 (§3, the line-keyed/method-key paragraph) — A RENAME IS ITSELF A SHARED EDIT, SO
TWO LANES FIXING THE SAME KEY CONCURRENTLY PRODUCE A SPLIT KEY, which is the one failure
mode the figure-in-the-name did not have. Both branches independently concluded that
`PlatformOperatorOnlyPrincipalTest::..._is_still_<n>` was a figure wearing a method's
clothes, both renamed it, and they chose DIFFERENT names -- so the merge arrived with
eighteen citations across nine files split over two names for one method, and
`CitedMethodsExistTest` would have reddened on whichever half lost. The surviving name
states what the assertion DOES (`..._matches_the_recorded_partition`), not a claim about
history: "is unchanged" asserts something the method never checks, since the gate is
expected to grow and the test's job is that the table still accounts for every route.

ITEM 14 (§3, censuses) — AN ADDITION THAT LEAVES MUST BE DELETED, NOT MOVED TO THE
DEPARTURES LIST, WHEN THAT LIST IS SUBTRACTED. `HostUtilityCensusPopulationTest` reads
19 + additions - departures against a measured count. `kyc.queue` joined as an addition and
then left the gate under `J31`; it was still declared present. **Every set difference was
clean and only the arithmetic caught it**, because a route can be declared as present and
be gone without any membership comparison noticing. Listing a departed ADDITION among the
departures would have subtracted it from a sum it was never added to -- wrong by one in the
other direction. The third list may only hold departures from the original population.

ITEM 15 (§3) — A MERGE RESOLVER THAT KEEPS BOTH SIDES' PROSE IS RIGHT FOR AN ARGUMENT AND
WRONG FOR A RESTATED FIGURE. Ten merges had left four declarative sentences in
`UnescapedOutputCensusTest`'s docblock reading 1,412, 1,414, 1,417 and 1,418 beside the
live one, every one false and none asserted -- `assertStringContainsString` is satisfied by
the live copy and says nothing about its neighbours. A figure's history belongs in a
parenthesis that is explicitly historical, or in a sentence marked SUPERSEDED; a second
declarative sentence stating an old total is the duplicated-figure hazard growing inside
the census built to measure it.

ITEM 16 (§3, the census-reads-its-own-subject paragraph) — TWELFTH AND THIRTEENTH
INSTANCES, both mine and both in the CHECK rather than the subject: a merge resolver whose
CODE regex was a dangerous-spellings list silently kept duplicate array keys from both
sides (keys containing a space or `::`, and a `private const` line, all read as prose), and
an extraction script whose "no call survives" assertion tripped on the explanatory note it
had just inserted, which contained the call's own spelling. Invert to a safe set; scope the
assertion to lines that are not comments.

ITEM 17 (§3, censuses) — A CENSUS CAN FAIL ONLY AT THE MERGE, WITH NEITHER BRANCH RED, AND
THE LESSON EVERYBODY DREW FROM THE PREVIOUS INSTANCES DOES NOT CATCH IT. Twelve operator
screens had shipped unmeasured because a branch forgot the harness list; the remedy drawn
was "run the census in your slice". The thirteenth and fourteenth (`platform/host-claims`,
`platform/security-log`) arrived on a branch that forgot the list AND the census that would
have named them lived on a different branch, so each branch was green alone and the pair
reddened only once both were in one tree. Six censuses in three directories named them at
integration. Nothing but the merge could have.

## 18. A declared safeguard that encodes an owner decision answered NO is not a census to re-declare (2026-12-06)

Lane P built a payment-gateway credential editor into the Flutter admin app: screen, controller,
model, a `multipart` write on the payment-settings repository, six live gateway endpoints. SEVEN
test failures, six of them one file — `test/security/flutter_gateway_credential_surface_test.dart`,
which carries `J50`/`I11` (gateway credential configuration stays web-only, because this client's
Sanctum tokens never expire and there is no refresh path).

**Every other red census this session was closed by a DECLARATION read from source. This one must
not be.** The difference is not visible in the failure output — both say "the actual set does not
match the permitted set" — and the file's own message even invites an addition (*"add it to this
set in the same change and say which decision allows it"*). What distinguishes them: that
invitation is for a *non-credential* surface, and the three sibling assertions (no write on the
repository, no gateway-credential endpoint declared live) are not set comparisons at all. **The test
to apply: does the census measure a FACT about the code, or a DECISION about what the code may be?
A fact is re-declared when it changes. A decision is re-opened only by whoever made it.**

**And the measurement that made the ruling honest rather than merely conservative.** The six
endpoints are LIVE on the admin API today (`routes/api.php` `cod-payment`, `get-cod-payment`,
`bank-payment`, `get-bank-payment`, `stripe-payment`, `get-stripe-payment`, all behind
`custom.auth` only), correctly guarded for tenancy
(`resolveOwnedStore($request->store_id)` + `refuseUnlessMayAdministerStoreSettings()`) — and
`Api\DashboardController::GetStripePayment()` **returns `stripe_secret` in plaintext**. So a live
Stripe secret key is already retrievable with one GET by any holder of a merchant's non-expiring
token, screen or no screen: `J50`/`I11`'s premise protects the DEVICE and not the KEY. The slice was
reverted (preserved in history, re-landing is a revert of the revert) and the server-side finding
raised for the mandatory review — which is a better outcome than either merging it or shelving it,
and neither would have been reached by reading the decision text alone. **Read the server before
accepting or refusing a client-side security argument.**

## 19. `git revert` of one commit out of a two-commit merge conflicts only in the shared files, and the resolution is a CHOICE between two slices' additions

Both lane P slices appended to the same region of `lib/translations/{en,ar}.dart`, so reverting the
first produced two `UU` files whose HEAD side held BOTH blocks and whose other side held NEITHER.
`--ours`/`--theirs` are both wrong there. Resolve by keeping the surviving slice's block and
dropping the reverted slice's, then assert in both directions (`'gateway_cod' not in s` AND
`'publish_review' in s`) — a resolution that drops too much is as silent as one that keeps too much,
and the key that is only READ by the deleted screen (`save_changes`) looks identical to one the
survivor needs.
