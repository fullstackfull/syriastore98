# `P05-09` — the authenticated-route inventory: the two open findings it handed over

**Lane `l1-mkt`, branch `claude/w9-l1-mkt`, 2026-12-03.** Companion to
`PHASE-05-MARKETING-MODULE-AUTHENTICATED-ROUTE-INVENTORY.md`, which is the inventory itself and is
not rebuilt here.

---

## 1. The brief was for work that is already delivered, and reading the row to its end is what showed it

The dispatch brief (`IMPLEMENTATION-BACKLOG-2026-12-02.md` bucket 2 #1) asked for the inventory to be
*finished*, and restated three measured facts as outstanding:

> 62 of Marketing's 76 routes were left unread by design · none of BoostSales' 11 routes carries the
> plan check · 45 of Campaigns' 81 sit outside its gated group

**All three are from the row's 2026-11-22 paragraph, and the row's own 2026-12-02 paragraph
re-dispositioned every one of them.** `P05-09`'s `Actual behaviour` field ends:

> **THE AUTHENTICATED-ROUTE INVENTORY IS DELIVERED, 2026-12-02** … one disposition per handler for
> **all 168 routes** … **0 handlers unaccounted for, 1 declared residual** … **BOTH PLAN-GATING
> NUMBERS IN THIS ROW ARE TRUE AND NEITHER WAS AN EXPOSURE** … **WHAT IS STILL OPEN ON THIS ROW IS
> `D-N37`** … plus `P1-SEC-97` and `P1-SEC-98` on the security queue.

Verified on this branch rather than taken on trust: the inventory document, the evidence script
(`tests/Support/Security/bin/inventory-marketing-module-routes.php`), the support class
(`App\Support\Modules\VendoredMarketingRouteInventory`) and the gate
(`tests/Feature/Security/VendoredMarketingRouteInventoryTest`) are all present and committed.

So the genuinely open work on this row, excluding the owner's `D-N37`, was **`P1-SEC-97` and
`P1-SEC-98`** — both found by independent reviews of the inventory's own fixes, both left open with
their reasons stated. That is what this slice did. **The backlog entry is stale, not wrong**: it was
written the same day the row's last paragraph landed.

Rebuilding the inventory would have produced the second copy of a census that `CLAUDE.md` §3 names as
the hazard — *"a second copy of a figure … the second copy was wrong AND passing"*.

## 2. `P1-SEC-97` — the consent log, and a severity correction that only measurement would produce

### 2.1 What was filed

`GET card_cookie_consent` sits in Marketing's `['auth', 'web', 'PlanModuleCheck:Marketing']` group.
`Workdo\Marketing\app\Http\Controllers\StoreController::cardCookieConsent()` resolves `Store::where('slug', '=', $request->slug)->first()`
with the host `Store` model absent from `config/tenancy.php` `scoped_models` — no predicate at all —
then appends a consent line to `base_path() . '/uploads/sample/' . $data->slug . '.csv'`. Filed as an
S3 integrity defect: an entitled merchant appends to any other store's GDPR log.

### 2.2 What is measured

**The append is not reachable.** Line 2115 of that handler calls

```php
$device_type = GetDeviceType($_SERVER['HTTP_USER_AGENT']);
```

as a **bare function**. Comment-stripped tokenizer census over the whole repository (the safe set —
every `T_FUNCTION` whose name token is the identifier, classified as method or free function — not a
grep for a spelling):

| | |
|---|---|
| free-function definitions of `GetDeviceType` | **0** |
| static-method definitions | **1** (`Workdo\Marketing\app\Models\Store::GetDeviceType`) |
| bare function calls | **1** (`StoreController.php:2115`) |
| correctly-qualified calls in the same controller | **3** (`:201`, `:425`, `:2358`, all `VcardStore::GetDeviceType(...)`) |
| `composer.json` `autoload.files` entries | **1** (`app/Helper/helper.php`, which does not define it) |

**The pending check is now done.** This table was measured against the repository alone, because
`vendor/` was absent when it was written. Re-measured with all 237 locked packages installed:
`function_exists('GetDeviceType')` is **false**, so no package's `autoload.files` defines the name
either, and
`MarketingConsentLogOwnershipTest::test_the_consent_write_is_unreachable_for_two_independent_reasons_and_both_are_pinned`
keeps asserting it inside the booted application.

### 2.2a The second reason, which only running the handler found — and it is the BINDING one

The census above is true and it was not the whole answer. The undefined call sits **inside** a gate
that cannot be satisfied:

    if ($data->is_gdpr_enabled == "on" && $settings->cookie_logging == "on") { … }

**Nothing in this repository creates either column.** No host migration names them, and the Marketing
module's own `2024_07_25_105502_update_stores_table` adds twelve columns to `stores` of which neither
is one. Measured with every Marketing migration applied and none failing: `stores` has **23** columns
and neither of these two; the names appear only in that module's controller, model and views.

An absent Eloquent attribute is null, `null == "on"` is false, and everything below that `if` is
unreachable for every store and every slug. So the append is latent behind **two independent
changes** — a schema change *and* a vendored code change — not behind one line, which is what the
first version of this section said. **This was found by the suite being red at a FIXTURE**: the first
draft set those two columns to arrange the handler's own gate, and SQLite refused the `update`. A
severity derived by reading was wrong in the same direction twice.

**What IS reachable, measured by calling the handler directly with each input**, as a caller holding
nothing but their own Marketing entitlement:

| request | measured answer | what it discloses |
|---|---|---|
| a slug that resolves a row — **any** tenant's | **200**, body `"error"` | a store has that slug |
| a slug no store has | **500** (`$data->slug` on null) | no store has it — the queue's lead (a) |
| no `cookie` key | a redirect | nothing |

**Two** answers, not three, and the signal is slug EXISTENCE only. **There is no GDPR-configuration
oracle: neither configuration is representable.** The confidentiality value of what remains is low —
a slug is the storefront's own public identity (`cards/{slug}`) — so what makes it worth closing is
stated plainly rather than inflated: an authenticated merchant reached a handler that acts on another
tenant's row with **no ownership predicate at all**, and one of the two answers is a server error.

### 2.3 The fix, host-side

`packages/workdo/` is untouched. `GET card_cookie_consent` now carries a **new rule type**,
`tenant-store-slug:slug`, in `App\Support\ModuleRouteManifest::ADMINISTRATIVE`, enforced by
`App\Http\Middleware\ModuleAdministrativeRouteGuard`. A new type was unavoidable and is why the
finding sat open: every existing rule keys on a route parameter or a body id.

It asks the question in the two parts the handler splits it into:

1. **Shape, before ownership and before the operator is admitted.** The slug asked for, and the slug
   every row it matches actually stores, must be a single path segment — no `/`, no `\`, no control
   byte. The value becomes a filesystem path, so the shape question has to be settled before the
   whose question: `handle()` admits the operator ahead of any ownership rule, which is the same
   ordering defect `P1-SEC-68` records on the Helpdesk link segment. **Separators only, deliberately
   not a slug grammar** — a slug is also the storefront's public identity (`cards/{slug}`,
   `api/{slug}/...`), real ones carry unicode, and a tighter rule would be a lockout risk this guard
   has no mandate for. What it refuses, nothing real spells: `cards/{slug}` cannot match a slug
   containing `/` either, so such a store's own card is already unreachable.
2. **Owner.** Every `stores` row the slug matches must belong to the caller's own merchant tenant
   (`UserPolicy::merchantTenantRoot()` — null for a principal rooted at the operator, so such a
   caller is refused rather than handed the operator's stores). A **set, not a row**: `slug` is a
   varchar under a case- and accent-insensitive collation and the handler takes `->first()` of
   whatever matches, so a single-row read could authorise a row the handler never touches. That is
   the measured MySQL bypass `ComparesRowOwnership::noMatchedRowOutsideStore()` was rewritten to
   carry. An **empty** set refuses, which closes lead (a) as a consequence rather than as a claim.

It reads the key the way the handler does or refuses: `cardCookieConsent()` reads `$request->slug` →
`all()` = `array_replace_recursive($this->input(), $this->allFiles())`, so a FILE part named `slug`
would replace the value for the handler while the rule read `input()`. That shape's exploitable form
was executed against `CampaignIntentOwnershipGuard` once already (`P1-SEC-69` c), so the ambiguity is
refused, with `array_key_exists` rather than `hasFile` for the superset reason that guard records.

`merchantTenantRoot()` rather than `getCurrentStore()` equality, for the reason `tenantOwnsStore()`
gives: the question is "is this store mine", not "is it the one I am currently working in" — a
merchant with several business cards legitimately logs consent on any of their own.

### 2.4 Why the handler stays a `residual`

`P1-SEC-77` (d) — the `unserialize()` of a plaintext `http://ip-api.com` response — is genuinely open
and the owner's. Dropping the disposition to `guarded` to collect
`test_every_handler_declared_guarded_is_ownership_gated_on_every_route_that_reaches_it` would take
that off the printed residual list, and the project's rule is never to silence a residual by deleting
its entry. The ownership half is asserted by **route** instead, in
`VendoredMarketingRouteInventoryTest::test_the_consent_route_carries_the_slug_ownership_rule`.

One detail that would have been an invisible hole: `'tenant-store-slug:slug'` does **not** start with
`'tenant-store:'` — the thirteenth byte is `-`, not `:` — so `VendoredMarketingRouteInventory`'s
prefix list would have read the new rule as unknown, i.e. **not** an ownership rule, and the
inventory would have reported the route ungated while the guard was enforcing it. The prefix is added
explicitly and `test_bare_auth_is_not_an_ownership_rule` now covers it.

## 3. `P1-SEC-98` — `status` on both Marketing lists, and two sentences that were doing work the code does not support

`P1-SEC-96`'s fix escaped the appointment list's `name` and left `status`, on the stated ground that
its cell is *"markup the MODULE builds from `$appointmentDetails->status`"*. The queue called the
sibling `MarketingContactDataTable` **clean** because `status` and `action` are *"module-built
markup"*. Both sentences are true about the markup and wrong about the finding: **the module builds
markup around an unescaped string.**

| list | raw set | writer | permission | column |
|---|---|---|---|---|
| `AppointmentDataTable` | `['name', 'status', 'action']` | `AppointmentController::note_store()` | `Edit Appointment` | `appointment_deatails.status`, `string` |
| `MarketingContactDataTable` | `['status', 'action']` | `Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` | `Edit Marketing Contact` | `marketing_contacts.status`, `string` |

Both writers do `$row->status = $request->status` with no validation; neither column is an enum. So a
staff member holding one edit permission chose the markup their colleagues' and their owner's list
renders — the staff-to-owner direction `P1-SEC-80` round 3 established as real.

**The fix rebuilds the badge** in the bound subclass, which is what this cell needs and what an
appended `editColumn` could not do: the vendored closure returns the `<span>` **and** the data as one
string, so there is nothing to escape without re-emitting the markup. The classes, the spacing and
the vendored `== "pending"` branch stay byte-identical; only the label goes through `e()`.

`App\DataTables\Concerns\RebuildsMarketingStatusBadge` holds the **one** copy of that markup — it is
identical in both vendored files, and two copies is the duplication hazard `ComparesRowOwnership`'s
docblock exists to record. `App\DataTables\SafeMarketingContactData` is new (the contact list had no
override at all) and is bound beside the appointment one in `AppServiceProvider::register()`, by name
so nothing loads while the module is off.

**The write side is deliberately not validated**, on the project's own rule rather than for
convenience: validate where it is **printed**, not only where it is written — other handlers write
the same table and rows exist from before any rule (`CLAUDE.md`, `P1-SEC-80` round 3). A write rule
would also change what a shipped merchant surface accepts. Escaping at the sink closes it for every
row however it was written.

### 3.1 The safe set of `status` sinks, enumerated

`P1-SEC-96` was written up as closed while a second print of the same string was still live, so this
is read rather than assumed:

| sink | reading |
|---|---|
| `AppointmentDataTable` status cell | **raw — fixed** |
| `MarketingContactDataTable` status cell | **raw — fixed** |
| `appointments/action.blade.php`, `contacts/action.blade.php` | no status printed |
| `appointments/add_note.blade.php`, `contacts/add_note.blade.php` | `@if` comparisons, no print |
| `appointments/calender-modal.blade.php` | all `{{ }}`; status not printed at all |
| `get_appointment_data()`'s calendar event `title` | the booker's name (`P1-SEC-96` b) and **no** status |
| `appointments/calender.blade.php` → `.html(e.event.title)` | **not reachable** — see below |

The last row is the one worth stating. It is a second copy of the `P1-SEC-96` (b) sink, and it is
**dead**: the only method that renders `marketing::appointments.calender` is
`AppointmentController::getCalenderAllData()`, and that method is **routed nowhere** — measured across
every module route file and the host's; the only other reference to the name in the repository is a
comment in `ModuleRouteManifest`. Recorded as a measured negative rather than fixed, because a fix
there would be an override view for a page nobody can open.

`DataTableRawColumnsTest` needs **no** entry for either subclass, and that is measured rather than
assumed: the census keys on files that CALL `rawColumns(`, and both subclasses call
`parent::dataTable()` and declare none — exactly as `SafeMarketingAppointmentData` already did
without an entry. The replacement ratchet is in the new suite: each vendored file is pinned by hash
**plus** the two structural facts the subclass depends on (the file still names `status` in its raw
set; it still defines its own closure for `status`, so the appended one is the last writer and not
the only one).

## 4. `P1-SEC-99` — new, and it is the lead the review marked speculative

There is no character rule on `stores.slug` anywhere in the application — `app/Http/Requests/`
carries no slug rule and the column is a plain `$table->string('slug')` — while the column is settable
from a merchant-facing screen. The same column is interpolated into a path by `cardCookieConsent()`.
So a merchant could point **their own** store's consent file outside `uploads/sample/`, which an
ownership rule cannot close.

**The reachability mechanics are deliberately not written here.** The column half is not fixed in this
change, and this repository is public; the project's rule is to publish a finding with its fix, so the
mechanics went to the integrator instead. What is recorded here is what is now prevented.

**The sink set was counted, and it has exactly one member.** Measured over `app/` and
`packages/workdo/`: the consent handler is the only site in the repository that interpolates a store
slug into a filesystem path — the host's own cookie-consent writer uses a fixed filename and takes no
slug. With that sink closed, a slug that is not a single path segment reaches no filesystem path at
all today; the standing risk is the **next** sink written against a column nothing constrains.

**Closed at the consent sink** by the shape limb above, for every caller including the operator.
**The column is open**, and was not taken here for two stated reasons: closing it at the source needs
a rule over every writer of `stores.slug` (host and vendored) and no census of those writers was
made; and a rule on the column changes the storefront's public identity space and what an existing
store may be renamed to, i.e. a behaviour change on a shipped surface. Any other sink that
interpolates `stores.slug` into a path is therefore still open, and no inventory of such sinks
exists — stated as a lead, not as a finding.

## 5. How the tests avoid the ways a test passes here for the wrong reason

| hazard | what the suites do |
|---|---|
| the endpoint 500s for everyone, so "nothing was written" holds either way | **this is the live condition here**, so every negative keys on the guard's **refusal** and is followed by a positive control that reaches the handler |
| the flash cannot name which middleware refused | `en.json` maps `"Permission denied"` to `"Permission denied "`, so the guard's message and `PlanModuleCheck`'s are byte-identical after translation. The discriminator is the positive control: a plan-gate refusal is per route and per principal and cannot refuse one request while admitting another on the same route. `assertTheEntitlementAdmitsThisPrincipal()` pins it ahead of time too |
| a precondition was never met | asserted: the route is registered; the module tables exist; `ActivatedModule()` contains `Marketing`; `uploads/sample/` exists (`file_put_contents` creates no directories, so without it nothing writes for anybody); the target store's `is_gdpr_enabled` and `cookie_logging` are on; each list's row really is visible to that list's own query |
| the fixture's ids collapse into one number | `aStoreWhoseIdIsNobodyElses()` — the store under test is neither store 1 nor its owner's user id, the omission that left two mutants of `storeMatches()` alive in `MarketingStoreScreenOwnershipTest` |
| a handler-level check is invisible to an HTTP test | the vendored handler is also called **directly**, with a foreign slug and no middleware, so "it resolves whatever slug it is handed" is recorded rather than inferred |
| asserting a phrase instead of a property | the escaping cases assert the badge's own `<span` is present and unescaped and that the **label** carries no `<` and no `"`, plus that it is not empty — an `onerror` assertion would fail against the correct answer, which is inert text that still spells the word |
| a rebuilt badge that stopped branching | both branches driven; `pending` must still render `bg-warning` and anything else `bg-primary` |
| a binding that was dropped | asserted through the container for both lists |
| **egress** | `CLAUDE.md` §3 records a lane sending a fabricated credential to a live provider on the strength of a document that said this container had no egress. The vendored handler's `file_get_contents('http://ip-api.com/...')` uses PHP's own HTTP wrapper, which ignores `https_proxy`. The consent suite unregisters that wrapper for the duration of each request and **asserts whether the handler opened the local one at all** — which doubles as the measurement of "the guard refused before the vendored outbound call" |

## 6. Executed

Every figure below is from a run in this worktree on 2026-12-03, on SQLite `:memory:` with
`CACHE_STORE=array`, one `php artisan test` process at a time, output redirected to a file and read
back. Nothing here is claimed that was not executed.

| run | result |
|---|---|
| `tests/Feature/Security/MarketingConsentLogOwnershipTest.php` | **8 passed, 150 assertions** |
| `tests/Feature/Security/MarketingStatusCellEscapingTest.php` | **6 passed, 65 assertions** |
| `tests/Feature/Security/VendoredMarketingRouteInventoryTest.php` | **11 passed, 360 assertions** |
| `ModuleAdministrativeRouteGuardTest` + `RouteCensusGateTest` | **1,814 passed, 6,329 assertions** |
| the five Marketing suites together, after the prose edits | **37 passed, 712 assertions** |
| `tests/Unit/Security/{UnescapedOutputCensusTest,DataTableRawColumnsTest}.php` | **20 passed, 5,929 assertions** |
| `MarketingStoreScreenOwnershipTest`, `MarketingAppointmentListCellEscapingTest`, `HelpdeskTicketOwnershipTest`, `AnonymousAdministrativeModuleRoutesTest` | passed within the batch above |
| `php tests/Support/Security/bin/inventory-marketing-module-routes.php` | exit 0; the table in §6a |

### 6a. The counts, from the booted route table

Re-measured by the evidence script rather than restated, and these are the figures
`VendoredMarketingRouteInventoryTest` asserts in both directions:

| module | routed | route-authenticated | authenticated | ownership-gated | plan-checked |
|---|---|---|---|---|---|
| BoostSales | 11 | 0 | 9 | 2 | 0 |
| Campaigns | 81 | 0 | 55 | 25 | 36 |
| Marketing | 76 | 62 | 62 | 41 | 62 |
| **total** | **168** | **62** | **126** | **68** | **98** |

Handlers unaccounted for: **0**, in all three modules. Declared residuals: **1** (Marketing's, which
is `P1-SEC-77` (d), the owner's).

**This table is a SECOND copy of the delivered document's, so it is ratcheted like the first.**
`VendoredMarketingRouteInventoryTest::test_the_inventory_document_quotes_the_measured_counts` builds
each row from the booted table and asserts it appears in **both** documents — it read only one until
this change, which would have left this copy free to drift, and a duplicated figure is only safe if
something checks it. The columns here are therefore exactly the five that assertion builds.

`GET card_cookie_consent` now reads `gated · plan · tenant-store-slug:slug` in that output. The
ownership-gated column is the only one this change moved: Marketing 40 → 41, total 66 → 67.

### 6b. Reverted, and confirmed red again

The project's rule is stricter than the vendored TDD skill's: after the fix, revert it and confirm
the test fails again. Both fixes were reverted and re-run, and the failures were read for their
REASON rather than their status — a 302 from a missing row and a 302 from a gate are the same status
and opposite facts.

**P1-SEC-97** — the one manifest line removed: **6 of 8 failed**. The two that stayed green are the
premise case and the direct-handler case, neither of which depends on the guard, which is the split
the file claims. The reasons, each the defect itself:

| case | measured without the rule |
|---|---|
| another tenant's store | HTTP **200** — the handler was reached |
| foreign slug vs a slug nothing owns | **200** against **500** — the existence signal, measured |
| an unknown slug | *"Failed asserting that 500 is not identical to 500"* — lead (a) confirmed |
| a traversing stored slug | HTTP **200** — the handler was reached |
| the operator with a traversing slug | HTTP **200** — the shape limb is what refuses them |
| a file part named like the judged key | **500**, `Attempt to read property "slug" on null` — the file part won over `input()` |

**P1-SEC-98** — both halves removed (the appointment `editColumn` and the container binding): **3 of
6 failed**, the two cells carrying the raw payload and the container resolving the vendored class.
The three that stayed green are the badge-fidelity case and the two vendored-source pins, which do
not depend on the fix.

### 6c. Two things the runs found that no reading had

- **A fixture that could not be satisfied.** The first draft set `stores.is_gdpr_enabled` and
  `gdpr_text` to arrange the handler's own write gate. Neither column exists — nothing in this
  repository creates them, the module's own `stores` migration included — so the suite was red at the
  fixture. That inverted the finding's severity a second time and deleted a test case: there is no
  GDPR-configuration oracle, because neither configuration is representable. §2 carries the
  corrected account.
- **A duplicated census figure, stale inside its own ratchet.** `UnescapedOutputCensusTest`
  reddened: 1,374 Blade files asserted, 1,375 on disk, because an override view added for P1-SEC-96
  did not bump it. The figure was then wrong in a second way — the prose ratchet in the same method
  asserted that the class docblock and `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` still contained
  **1,370**, and they did, so the check that exists to keep that prose honest was passing against a
  literal four behind the assertion above it. All six figures in that method were re-measured (only
  the Blade count had moved), all four copies reconciled to 1,375, and the prose map is now built
  from the measurements so the third copy is gone rather than re-pointed.

## 7. What this does not establish

- **Reachability in production.** These modules load only from an `add_on_managers` row and no seeder
  writes one, so on a default install they register no routes. Whether any store has Marketing
  enabled cannot be read from this repository. Nothing here is deployed and no migration is involved.
- **Whether `GET card_cookie_consent` should be anonymous.** Behind `auth` + the plan check the
  module's own banner cannot log an **anonymous** card visitor's consent — the audience a GDPR
  consent log exists for — so the feature is already inert for that population. The rule added here
  neither makes nor pre-empts that decision; it only stops one tenant driving another's log. The
  disclosed consequence: a signed-in entitled merchant who accepts cookies on **another** merchant's
  card no longer has that consent logged. **Owner's decision** — a vendored route's access and which
  consent records exist.
- **Whether `stores.slug` should have a character rule.** `P1-SEC-99`'s column half, above.
- **`D-N37`.** Which surface is the supported campaign-management surface. The owner's, tracked on
  `P05-20`, untouched here.
- **Anything about the other 67 modules.** `P1-SEC-76`'s read-only scan listed 75 route rows across
  54 handlers in 21 modules as leads. **EXECUTED 2026-12-16, after this inventory and separately
  from it:** 64 were already answered by some host guard's own route table, 1 is refuted
  (LynomiaChat's operator surface) and 10 handlers were real, carrying 25 route rows. The 40
  handlers the mapper could not read — the lookup lives in a trait, a parent or a helper — are not
  in the 75 and remain unclassified. See `docs/security/P01-SECURITY-WORK-QUEUE.md` (`P1-SEC-76`).
