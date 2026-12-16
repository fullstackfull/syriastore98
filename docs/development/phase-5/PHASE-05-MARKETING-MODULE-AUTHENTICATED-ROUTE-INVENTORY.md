# The authenticated-route inventory of the three vendored marketing modules

**`P05-09`'s residual.** Measured 2026-12-02 on branch `claude/w8-mktroutes`.
**Followed up 2026-12-03 on branch `claude/w9-l1-mkt`**, which closed the two findings this inventory
handed over open (`P1-SEC-97`, `P1-SEC-98`), corrected `P1-SEC-97`'s severity by measurement and
opened `P1-SEC-99` — see §6c. The companion evidence document is
`PHASE-05-P05-09-AUTHENTICATED-ROUTE-INVENTORY.md`.

Every figure here is produced by
`tests/Support/Security/bin/inventory-marketing-module-routes.php` from the **booted route table**
and is **asserted in both directions** by
`tests/Feature/Security/VendoredMarketingRouteInventoryTest` against
`App\Support\Modules\VendoredMarketingRouteInventory`. A route added, removed or re-gated by a module
update is a red build naming the delta, not a silent change in what this document claims.

---

## 1. What was owed, and what this is

The route manifest (`App\Support\ModuleRouteManifest`) classifies module routes that carry **no**
authentication. The census that drives it returns early on the rest —
`RouteCensusGateTest::unclassified()` skips a row whose `authenticated` flag is true — so routes
behind `auth` were never read. P1-SEC-68 found the consequence once (seven Helpdesk ticket routes),
and the `P05-09` row recorded the rest as owed:

> The route manifest classifies only ANONYMOUS module routes; the authenticated ones — 62 of
> Marketing's 76 — were left unread by design. … **PLAN GATING:** none of BoostSales' 11 routes
> carries the plan check, and 45 of Campaigns' 81 sit outside its gated group.

This is the other half: **one disposition per handler for all 168 routes** of `Campaigns`,
`Marketing` and `BoostSales`, authenticated or not.

## 2. Method, and the two axes that both had to be inverted

**The safe set is enumerated, not the dangerous one.** The project has paid twice for the opposite —
a concatenation census keyed on `'literal' . $var` reported **one** dynamic raw-SQL site where there
were fifteen, and a route-coverage gate keyed on one spelling of a path reported **13** undriven
routes where there were none.

**Axis 1 — what counts as covered.** A handler is accounted for only by appearing in
`VendoredMarketingRouteInventory::HANDLERS` with a disposition. A handler that is not there is
**UNACCOUNTED FOR**, and the gate fails the build on it. Nothing is inferred from the middleware, the
uri, the verb or the method name. In particular **bare `auth` is not a disposition and not an
ownership gate**: it admits every signed-in user of every tenant, which is the defect in most of this
set.

**Axis 2 — how a route is recognised.** From the booted table (`route-census.php`, all 70 modules
through the production loader), keyed on `$route->getActionName()`. Not from reading route files: a
later declaration **replaces** an earlier one for the same method+URI and silently drops the earlier
middleware, so a file-reading census credits middleware that is not there. The key is the **action**
and not the uri, so a module update that adds a verb or renames a path to an already-read handler is
credited, while a NEW handler is uncovered by default. The declared set must equal the routed set, so
a stale entry cannot pre-classify a future route that reuses its key.

**Inverting axis 1 alone was not enough, and it cost six false findings inside this very task.** The
first version of the join recognised a gate as *"an ownership rule in `ADMINISTRATIVE`, or a
`guarded:<Class>` category in `ANONYMOUS_BY_DESIGN`"* — and reported `campaigns/campaigns-cost` as
ungated on all six verbs, when `App\Http\Middleware\CampaignsCostOwnershipGuard` is on the route and
names exactly that uri in its own `TARGETS`; its manifest entry says `auth` because the route also
needs a session. A dangerous-spellings list wearing a safe-set costume. The join now also reads each
declared host guard's **own** target constant (`VendoredMarketingRouteInventory::HOST_GUARDS`), so a
uri renamed in one place and not the other is a red build.

The join is **one copy**, shared by the evidence script and the gate, because a second copy of a
scanner is the same hazard as a second copy of a figure.

## 3. The counts

| module | routed | route-level `auth` | authenticated | ownership-gated | plan-checked |
|---|---|---|---|---|---|
| BoostSales | 11 | 0 | 9 | 2 | 0 |
| Campaigns | 81 | 0 | 55 | 25 | 36 |
| Marketing | 76 | 62 | 62 | 41 | 62 |
| **total** | **168** | **62** | **126** | **68** | **98** |

- **routed** — rows in the booted table, one per verb, HEAD folded into GET.
- **route-level `auth`** — the route itself carries an authentication middleware.
- **authenticated** — that, **or** a `ModuleRouteManifest` rule: `ModuleAdministrativeRouteGuard`
  requires an `auth('web')` user for every key in `ADMINISTRATIVE`. **This is the measurement that
  reframes the task**: Campaigns and BoostSales carry *zero* route-level authentication and are
  authenticated host-side instead, so "authenticated route" in the `P05-09` row means Marketing's 62.
- **ownership-gated** — an ownership rule (`operator`, `owner:*`, `store-row:*`, `tenant-store:*`,
  `settings:*`) or a named host guard that really is on the route and names it. Not bare `auth`.
- **plan-checked** — `PlanModuleCheck` naming **this** module. A check naming another module is not
  this module's check, and the join asserts that distinction on a synthetic row.

### Dispositions

| | BoostSales | Campaigns | Marketing | total |
|---|---|---|---|---|
| `principal` — every row keyed on a value derived from the authenticated principal | 0 | 3 | 24 | **27** |
| `guarded` — target from request input, a first-party rule supplies the predicate | 2 | 15 | 34 | **51** |
| `storefront` — bound to the public slug; anonymous by design | 1 | 44 | 16 | **61** |
| `inert` — no body, or a view with no row lookup | 8 | 1 | 1 | **10** |
| `platform` — reads platform-wide rows on purpose | 0 | 2 | 0 | **2** |
| `operator` — the platform operator only | 0 | 11 | 0 | **11** |
| `dead` — the route points at a method the controller does not define | 0 | 5 | 0 | **5** |
| `residual` — read, not principal-derived, not guarded here | 0 | 0 | 1 | **1** |
| **UNACCOUNTED FOR** | 0 | 0 | 0 | **0** |

## 4. The gap the inventory found

**32 of Marketing's 76 routes were in neither manifest table**, all 32 authenticated. Five were
writers whose target store came from the request and one list printed a public visitor's text as
markup. Both are closed host-side (`packages/workdo/` is not edited) and are recorded by id,
mechanism and evidence in `docs/security/P01-SECURITY-WORK-QUEUE.md`:

- **`P1-SEC-95`** — five business-card writers took the target store from a route parameter or a POST
  body key. S2 HIGH, executed, fixed, revert-to-red confirmed.
- **`P1-SEC-96`** — the appointment list printed the booker's name unescaped, and the booker is an
  anonymous visitor using the module's own public form. S2 HIGH, executed, fixed, revert-to-red
  confirmed.

Those 32 routes reach **16 handlers**. Five of them — ten routes — are the `P1-SEC-95` writers and
now carry a manifest rule. The other **eleven handlers, 22 routes**, are `principal`, `storefront`,
`inert` or the one `residual`: each was read, each is noted in
`VendoredMarketingRouteInventory::HANDLERS`, and none needs a rule, because a handler that derives
its target from the authenticated principal is not made safer by a rule that re-asks the same
question. Measured after the fix, **22** Marketing routes are in neither manifest table, and they
are exactly these eleven handlers:

| handler | routes | disposition |
|---|---|---|
| `StoreController::index` | 1 | `principal` |
| `StoreController::storedata` | 6 | `principal` |
| `StoreController::saveseo` | 1 | `principal` |
| `StoreController::saveCookiesetting` | 1 | `principal` |
| `StoreController::cardpdf` | 1 | `storefront` |
| `StoreController::cardCookieConsent` | 1 | `residual` (`P1-SEC-77` §d only; **`P1-SEC-97` is now gated** by `tenant-store-slug:slug`) |
| `ContactController::index` | 2 | `principal` |
| `AppointmentController::index` | 1 | `principal` |
| `AppointmentController::create` | 1 | `inert` |
| `AppointmentController::store` | 1 | `storefront` (the public booking form's own handler) |
| `AppointmentController::get_appointment_data` | 6 | `principal` |

### The one residual handler, and the TWO open items on it

`StoreController::cardCookieConsent`.

1. The vendored twin of the ip-api.com call that `unserialize()`s a plaintext HTTP response.
   **Already recorded and already the owner's** (`P1-SEC-77` §d): the first-party copy was fixed and
   `UnserializeInAppNamesItsAllowedClassesTest` keeps `app/` clean, but this one is in
   `packages/workdo/` and needs the override pattern or an owner decision.
2. **`P1-SEC-97` — CLOSED host-side 2026-12-03**, and this document's first form got it wrong twice,
   which is worth keeping in both directions. The original note said the consent row "is keyed on
   the posted `{slug}`'s own store, which is the storefront shape"; **there is no slug in the
   route**, and an independent review caught that. `GET card_cookie_consent` carries `Authenticate`
   and `PlanModuleCheck:Marketing` (measured), and the handler resolves
   `Store::where('slug', $request->slug)->first()` — request-keyed, with `Store` absent from
   `scoped_models`, so no predicate at all. It now carries the new rule type
   `tenant-store-slug:slug`, which asks the question in two parts: the slug's **shape** (a single
   path segment, refused for everybody **including the operator**, because the value is interpolated
   into a filesystem path) and then its **owner** (every `stores` row the slug matches belongs to
   the caller's own merchant tenant — a set, not a row, because `slug` is a varchar under a case-
   and accent-insensitive collation and the handler takes `->first()` of whatever matches). Executed
   in `tests/Feature/Security/MarketingConsentLogOwnershipTest`; the ownership half is asserted by
   **route** in `VendoredMarketingRouteInventoryTest::test_the_consent_route_carries_the_slug_ownership_rule`,
   because the handler's disposition stays `residual` for item 1 and that case would otherwise not
   look at it.

   **AND THE FINDING'S SEVERITY IS CORRECTED, DOWNWARD, BY MEASUREMENT.** The queue described a live
   cross-tenant append. It is **not live**, for a reason no reading of the tenancy question would
   surface: line 2115 of that handler calls `GetDeviceType($_SERVER['HTTP_USER_AGENT'])` as a **bare
   function**, and `GetDeviceType` exists in this codebase only as a static method on the module's
   own `Store` model — which the same controller spells `VcardStore::GetDeviceType()` correctly at
   three other call sites. Measured by a comment-stripped tokenizer census over the whole repository:
   **zero** free-function definitions of that name and exactly **one** bare call to it, and the only
   `autoload.files` entry is `app/Helper/helper.php`, which does not define it. So the handler throws
   `Error: Call to undefined function GetDeviceType()` **before** the ip-api read and **before** the
   `file_put_contents`.

   **AND THAT IS THE SECOND OF TWO REASONS, NOT THE ONLY ONE — the correction came from running the
   handler, not reading it.** The undefined call sits inside a gate on `$data->is_gdpr_enabled` and
   `gdpr_text.cookie_logging`, and **nothing in this repository creates either column**: no host
   migration names them and the module's own `stores` migration adds twelve columns of which neither
   is one (measured: with every Marketing migration applied, `stores` has 23 columns and neither of
   these two). An absent Eloquent attribute is null, so the gate is false for every store and every
   slug and everything below it is unreachable. The append is therefore latent behind **two
   independent changes**, a schema change and a vendored code change — not "one line away", which is
   what this paragraph said when it was written from source alone.
   `MarketingConsentLogOwnershipTest::test_the_consent_write_is_unreachable_for_two_independent_reasons_and_both_are_pinned`
   pins both premises separately, so whichever one a future change removes, the build names the
   severity to re-read.

   **What IS reachable, measured by calling the handler directly:** **two** answers for any slug —
   HTTP 200 with the body `"error"` when the slug resolves a row (any tenant's), and a 500 on
   `$data->slug` when it resolves none (the queue's lead (a), confirmed). The signal is slug
   EXISTENCE only; **there is no GDPR-configuration oracle, because neither configuration is
   representable**, which this paragraph also used to claim. A slug is the storefront's own public
   identity, so the value of the signal is low — what makes this worth closing is that an
   authenticated merchant reached a handler acting on another tenant's row with no ownership
   predicate at all, and that one of the two answers is a server error.

   **The speculative path-traversal lead (b) was measured and is real: `P1-SEC-99`.** ~~There is no
   character rule on `stores.slug` anywhere in the application~~ and the column is settable from a
   merchant-facing screen, so a merchant can hold a slug that is not a single path segment for their
   **own** store — which an ownership rule does not close. The shape limb does, at this sink. It is
   filed as its own finding because the column is untouched. Measured alongside it: this handler is
   the **only** site in `app/` or `packages/workdo/` that interpolates a store slug into a filesystem
   path, so with the sink closed nothing reads such a slug as a path today. The column half is not
   fixed here, so it is stated rather than spelled out.

   **One consequence is disclosed rather than hidden.** The route's `auth` + plan check mean the
   module's own cookie banner cannot log an **anonymous** card visitor's consent at all, so the
   feature is already inert for the audience a GDPR consent log exists for. After this rule, a
   signed-in entitled merchant who accepts cookies on **another** merchant's business card no longer
   has that consent logged. Whether the route should be anonymous instead is a product and compliance
   decision about a vendored route and is **the owner's**, named in §8.

It is counted here so the residual total is not silently zero; the gate asserts there is **exactly
one** residual handler and that its note names a queue id, so a new one cannot arrive unnoticed.
**The disposition stays `residual` deliberately**: item 1 is genuinely open and the owner's, and
dropping the handler to `guarded` to collect the generic ownership assertion would take the open
`unserialize()` off the printed residual list — the project's rule is never to silence a residual by
deleting its entry.

## 5. The two `P05-09` plan-gating claims, refined

Both numbers in the row are **true**, and neither was an exposure. The point of the inventory is the
disposition that was missing, not the arithmetic.

**BoostSales: all 11 routes carry no plan check.** Seven of the nine administrative routes are
`inert` — the resource controller's `index`, `create`, `show` and `edit` render an empty view and
`store`, `update` and `destroy` have empty bodies. The one real writer, `POST boost-sales-setting`,
is behind `settings:store` and writes only the caller's own store's settings, with
`StoreSettingsAccess` deciding who may and refusing a restricted name. The other two are storefront
endpoints. So a merchant without the BoostSales entitlement can open empty screens and set their
**own** store's upsell settings. Adding the check host-side would change a vendored module's
**entitlement** behaviour, which is an owner decision (`D-N37`) and not a containment: nothing
reachable here acts on another tenant.

**Campaigns: 45 of 81 sit outside the gated group.** Every one is a payment-gateway leg — the seven
handlers of `CampaignPaymentController` on six verbs each, the GET of each classified
`payment-callback` — or one of three public landing-page reads (`campaigns-sort`,
`contact-view/{id}`, `share/{slug}`). A gateway return must stay reachable in the shape the gateway
sends it; a plan check there would break a payment whose plan lapsed mid-flow. The campaign write
itself (`paymentSuccess`) **is** plan-checked and is owned by `CampaignIntentOwnershipGuard`
(`P1-SEC-69` c). `VendoredMarketingRouteInventory::PLAN_UNCHECKED` carries the reason per module with
the count asserted against the booted table — and the prose there deliberately does not repeat the
number, because a duplicated figure is only safe if something checks it.

## 6. Two findings that are NOT in this inventory, and why

**NINE routes point at a method the controller does not define**, verified by source:
`CampaignsController` defines no `destroy`, `show`, `edit` or `update` (five routes) and
`AppointmentController` defines no `show`, `edit` or `update` (four more). The `dead` tally in
section 3 is **five**, and an independent review was right that the bare figure reads as if it were
nine.

The difference is deliberate, and the axis is the thing to state: **a disposition names the CONTROL,
not the handler.** The four appointment routes carry `store-row:appointment_deatails:appointment`, so
a rule refuses a foreign caller before the absent method is ever reached; filing them `dead` would
hide a control that is really there, and each of their notes names the absent method anyway. The five
Campaigns routes carry only `auth`, so there the absent method is the only thing between the caller
and the row. Either way a disposition must not depend on a method staying absent — if the module
defines them tomorrow, the appointment rules are already in place and the Campaigns ones are not.

The five Campaigns routes are also the `P05-09` usability finding (*"a merchant cannot edit or delete
a campaign"*).

**`blocksetting` writes `created_by` from `\Auth::user()->$creatorId`** — a variable property access
on an integer, so the column lands null for `card_products`. A vendored correctness defect, recorded
in `P1-SEC-95` §f and not fixed: it needs a first-party vehicle and an owner who wants that
behaviour changed.

## 6b. Three things that were wrong in this work, and how each was caught

Stated because each is a reusable lesson and because a write-up with no corrections in it is usually
a write-up that did not look.

**The join's recognition axis was a dangerous-spellings list.** Described in section 2: six false
"ungated" findings on `campaigns/campaigns-cost`, caught by the gate's own `guarded`-vs-gated
assertion before any of them reached a document.

**The ownership harness's premise was false for a `stores`-keyed rule.**
`ModuleAdministrativeRouteGuardTest::test_a_signed_in_merchant_without_a_row_of_theirs_is_refused_an_ownership_route`
went red on **nine** of the ten new manifest keys. Not the guard: that harness drives every key with
the route segment `1`, and `SecurityTestCase::makeTenant()` under `RefreshDatabase` creates the
caller's store as id **1** with `current_store = 1` — measured, not inferred — so for a rule whose
row IS a store, segment `1` names a row of theirs and reaching it is correct behaviour. Every other
`store-row:<table>:` rule names a table the harness seeds no row in, which is why `1` had always been
reliably "not theirs". The harness now uses a store id nobody owns, with a premise assertion in both
directions. This is the tenancy skill's §6.15 — the fixture's ids collapsing into one number.

**A census that strips comments can still be broken by prose, if the prose is DATA.**
`DataTableRawColumnsTest` went red on `App\Support\Modules\VendoredMarketingRouteInventory`. That
census removes comments with the tokenizer, so a docblock is invisible to it — but this inventory's
dispositions are **string literals inside a `const` array**, which survive comment stripping, and one
of them spelled the raw-column method with empty parens. The project rule is to reword, never to add
the file to a census's exception list, and that is what was done. The sharper lesson: "strip the
comments" is not the whole defence; a census over source also reads every string your data structure
holds.

## 6c. What the 2026-12-03 follow-up changed (the two open findings this inventory handed over)

The inventory was delivered with `P1-SEC-97` and `P1-SEC-98` **open**, both found by independent
reviews of its own fixes. Both are now closed host-side, and closing them corrected two statements
this document and the queue had made.

**`P1-SEC-97`** — §4's residual item 2 carries it: a new manifest rule type
`tenant-store-slug:slug`, and the finding's severity corrected downward by measurement (the write is
unreachable behind an undefined-function call, so it is latent rather than live) while the
cross-tenant **oracle** it leaves is real and is what the rule actually closes today.

**`P1-SEC-98` — `status` is a raw cell on BOTH Marketing lists, and the sentences that licensed
leaving it were wrong on both.** `P1-SEC-96`'s fix escaped the appointment list's `name` and left
`status` on the stated ground that its cell is "markup the MODULE builds from
`$appointmentDetails->status`"; the queue called the sibling `MarketingContactDataTable` *clean*
because `status` and `action` are "module-built markup". The module builds markup **around** an
unescaped string, and both writers — `AppointmentController::note_store()` and
`Workdo\Marketing\app\Http\Controllers\ContactController::note_store()` — do `$row->status = $request->status` with no validation, into a
`varchar` that is not an enum, behind one edit permission each. So a staff member holding
`Edit Appointment` or `Edit Marketing Contact` chose the markup their colleagues' and their owner's
list renders: the staff-to-owner direction `P1-SEC-80` round 3 established.

Closed by rebuilding the badge in the bound subclass, which is what that cell needs and what an
appended `editColumn` could not do for `name`: the vendored closure returns the `<span>` and the data
as **one string**, so there is nothing to escape without re-emitting the markup. The classes, the
spacing and the `== "pending"` branch stay the vendored ones; only the label goes through `e()`.
`App\DataTables\Concerns\RebuildsMarketingStatusBadge` holds the **one** copy, because the markup is
identical in both vendored files and two copies of it is the duplication hazard
`ComparesRowOwnership` exists to record. `App\DataTables\SafeMarketingContactData` is new and is
bound beside the appointment one in `AppServiceProvider`. Executed in
`tests/Feature/Security/MarketingStatusCellEscapingTest`, which writes each status through the
**module's own route** rather than inserting it, because "a holder of one edit permission can store
this" is half the finding.

**The write side is deliberately not validated**, and the reason is the project's own rule rather
than convenience: validate where it is **printed**, not only where it is written — other handlers
write the same table and rows exist from before any rule (`CLAUDE.md`, `P1-SEC-80` round 3). A write
rule would also change what a shipped merchant surface accepts.

**The SAFE SET of `status` sinks on these two screens was enumerated, not guessed**, because
`P1-SEC-96` was first written up as closed while a second print of the same string was still live.
Read: both DataTable cells (the two fixed here); `appointments/action.blade.php` and
`contacts/action.blade.php` (no status printed); `appointments/add_note.blade.php` and
`contacts/add_note.blade.php` (`@if` comparisons, no print); `calender-modal.blade.php` (all `{{ }}`,
no status); and `get_appointment_data()`'s calendar event, whose `title` carries the booker's name
and **no** status. One further `.html(e.event.title)` sink exists in
`appointments/calender.blade.php` and is **not reachable**: the only method that renders that view is
`AppointmentController::getCalenderAllData()`, which is **routed nowhere** — measured across every
module route file and the host's.

**`P1-SEC-99` is new, and is the queue's speculative lead (b) measured.** The consent filename is
built from the **stored** slug, and ~~`stores.slug` carries no character rule anywhere in the
application~~, so a merchant could point their own store's consent file outside `uploads/sample/`. The
shape limb of the new rule closes it at this sink; the column is untouched and is the finding. **CORRECTED 2026-12-13 BY THE WRITER CENSUS, AND THE ERROR RAN IN THE DIRECTION THAT WASTES A READER'S TIME: there IS one**, `regex:/^[a-z0-9-]+$/` at `AppSettingController::ThemeSettings()`, the host's own rename screen, and two more writers pass the value through `Str::slug()`. What is true is that the COLUMN carries no rule and the FOUR writers do not agree — the actionable half was the one door out of step with the other three, not a change to every writer. See `docs/security/P01-SECURITY-WORK-QUEUE.md` (`P1-SEC-99`).

## 6d. What the 2026-12-05 re-read changed: `P1-SEC-102`, and a `storefront` disposition that was wrong

This inventory was re-measured on 2026-12-05 against the booted table. **Every count in §3 survived
re-measurement unchanged** (BoostSales 11/0, Campaigns 81/0, Marketing 76/62), and so did both
plan-gating claims in §5 and the `0 unaccounted for` row — the figures are not restated here for the
reason §3 gives. What did not survive was one **disposition**, and the failure mode is the one this
document's own §2 is about: it was taken from the route's SHAPE and not from the handler's BODY.

**`BoostSalesController::product_price` was `storefront` and is now `guarded` (`P1-SEC-102`).**
`storefront` in this vocabulary means *acting inside the tenant the slug resolves to*. That handler
does not: it opens `Product::find($request->product_id)` with no predicate — `Product` is absent from
`config/tenancy.php` `scoped_models`, so `StoreScope` adds nothing for any principal — and **returns
that product's `sale_price`** in the quoted subtotal. Driven anonymously through store A's slug
before the fix: a store-B product with `status = 0` came back as `{"subtotal":777}`, and an id no
product has came back **500**. A cross-tenant read of unpublished pricing, an enumeration oracle over
`products`, and an anonymous 500, with no credential at all.

**What it does NOT close, measured:** the rule is store membership, not publication, so an anonymous
caller can still learn an unpublished price of the shop they are *browsing*. That is deliberate and
the reason is in the module: both `ViewComposer`s offer the popup's products with **no `status`
predicate**, so demanding `status = 1` would refuse a quote for a product the popup is displaying. A
product decision, pinned by a test, recorded under `P1-SEC-102`.

Closed host-side by two names and one arm in `App\Http\Middleware\ModuleStorefrontInputGuard`, reusing
its existing `productOfStoreOrAbsent()` predicate (P1-SEC-34) rather than copying it; both manifest
keys became `guarded:ModuleStorefrontInputGuard`, a category `RouteCensusGateTest` verifies against the
guard's own constant. `FrequentlyProduct`'s byte-identical twin is covered by the same change, which is
`ModuleCartWriteGuard`'s own precedent for these two modules. Evidence, failing-first:
`tests/Feature/Security/StorefrontPriceQuoteTenantScopeTest` — 14 passed, RED 12/2 before the fix and
again on reverting it. Full account in `docs/security/P01-SECURITY-WORK-QUEUE.md` under `P1-SEC-102`.

**THE LESSON IS NARROWER THAN "READ THE HANDLER" AND WORTH STATING:** of this inventory's eight
dispositions, `guarded` is **asserted** (the rule must be on every route of that handler) and
`residual` is **printed**. `principal`, `storefront` and `inert` are **claims that nothing checks** —
they are the dispositions a reader must distrust, and `storefront` is the one whose name reads like a
clean bill. Three of them were re-driven in this re-read; this is the one that moved.

**THREE ROUTES OF THESE MODULES ARE OUTSIDE §3's TABLE ALTOGETHER, and that is a property of the
RECOGNITION axis.** `route-census.php` derives a route's module from `^Workdo\<Module>\` in its
**action name**, so a route whose action is a **closure** reads as a host route. Each of the three
modules declares exactly one, in its `src/routes/api.php`, and 67 vendored modules do the same:

| route | middleware | answers |
|---|---|---|
| `GET api/v1/marketing` | `auth:sanctum` | the caller's own `users` / `customers` / `delivery_boys` row as JSON |
| `GET api/v1/boostsales` | `auth:sanctum` | the same |
| `GET api/campaigns` | `auth:api` | **HTTP 500** for every caller, anonymous included: there is **no `api` guard** in this application |

Measured with a merchant, a customer and a driver token, each in its own request with the guards
flushed between: every one answers with **its own** record and no other, and the models' `$hidden`
already covers `password`, `remember_token`, `password_otp` and the 2FA secrets (P1-SEC-16,
P1-PLT-08). So this is **self-disclosure, not a tenancy defect**, and it is recorded rather than
guarded. Two consequences are worth carrying: a `sanctum` token of ANY of the three tokenable classes
is accepted (`CustomAuth`'s class-to-guard mapping does not apply here), and
`DisabledModuleRouteGuard::moduleOf()` derives the module the same way, so these 67 routes stay
reachable for an application the operator has switched off — a gap in that control's coverage, not in
this one, and named here because this is where it was measured.

A fourth measurement, made the same way and negative: loading these three modules **replaces no host
route**. Snapshotting the table before and after `loadAddons(['BoostSales','Campaigns','Marketing'])`,
1,933 keys become 2,104 — the 168 of §3 plus those 3 closures — with **zero** keys whose action
changed and zero lost, so none of CLAUDE.md's silent-middleware-drop cases is present here.

## 7. Reproducing it

```bash
php tests/Support/Security/bin/inventory-marketing-module-routes.php           # the table
php tests/Support/Security/bin/inventory-marketing-module-routes.php --open    # residuals only
php tests/Support/Security/bin/inventory-marketing-module-routes.php --json    # the rows
php artisan test tests/Feature/Security/VendoredMarketingRouteInventoryTest.php
```

The script needs `php` with `pdo_sqlite` and nothing else — no database, no network. It exits 0
whatever it finds: it is an inventory, not a gate. The gate is the test.

## 8. What this does not establish

- **Reachability in production.** These modules load only from an `add_on_managers` row and no seeder
  writes one, so on a default install they register no routes at all. Whether any store has one
  enabled cannot be read from this repository.
- **Which surface is the supported campaign-management surface.** `D-N37`, the owner's, tracked on
  `P05-20`.
- **Anything about the other 67 modules.** `P1-SEC-76`'s read-only scan listed **75 route rows
  across 54 handlers in 21 modules** as leads; this inventory executes the three the `P05-09` row
  names and nothing else. The Marketing handlers that scan listed are all dispositioned here.
  **The other 67 modules' share was EXECUTED 2026-12-16, separately from this document:** 64 of the
  75 were already answered by some host guard's own route table, 1 is refuted and 10 handlers were
  real, carrying 25 route rows. The 40 handlers the mapper could not read stay unclassified.
  See `docs/security/P01-SECURITY-WORK-QUEUE.md` (`P1-SEC-76`).
- **Deployment.** Nothing here is deployed and no migration is involved.
- **Whether the cookie-consent endpoint should be anonymous.** `GET card_cookie_consent` sits behind
  `auth` + `PlanModuleCheck:Marketing`, so the module's own banner cannot log an **anonymous** card
  visitor's consent — the audience a GDPR consent log exists for. Moving it is a change to a vendored
  route's access and to what consent records exist, i.e. a product and compliance decision, and it is
  **the owner's**. The rule added for `P1-SEC-97` neither makes nor pre-empts it; it only stops one
  tenant driving another's log. Engineering's note: as it stands the feature produces consent records
  only for entitled merchants browsing cards, which is not the population the artefact is for.
- **Whether `stores.slug` should have a character rule.** `P1-SEC-99` is closed at the consent sink
  only. A rule on the column would touch every slug writer and the storefront's public identity, and
  no census of those writers was made here. **BOTH CENSUSES HAVE SINCE BEEN MADE AND THE QUESTION IS
  UNCHANGED:** the WRITER census (2026-12-13) found four writers, three constrained and one not, and
  closed the fourth host-side; the SINK census (2026-12-16,
  `tests/Unit/Security/StoreSlugPathSinkCensusTest`) found that **exactly one** of 42 candidate methods
  puts a store slug into a path, and ratchets that in both directions so the next one fails the build.
  The character grammar itself remains the owner's, for the reason stated: it decides the public
  identity space and what an existing store may be renamed to.
