# The authenticated-route inventory of the three vendored marketing modules

**`P05-09`'s residual.** Measured 2026-12-02 on branch `claude/w8-mktroutes`.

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
| BoostSales | 11 | 0 | 9 | 1 | 0 |
| Campaigns | 81 | 0 | 55 | 25 | 36 |
| Marketing | 76 | 62 | 62 | 40 | 62 |
| **total** | **168** | **62** | **126** | **66** | **98** |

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
| `guarded` — target from request input, a first-party rule supplies the predicate | 1 | 15 | 34 | **50** |
| `storefront` — bound to the public slug; anonymous by design | 2 | 44 | 16 | **62** |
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
| `StoreController::cardCookieConsent` | 1 | `residual` (`P1-SEC-77` §d **and `P1-SEC-97`**) |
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
2. **`P1-SEC-97`, which this document's first form got wrong**, and an independent review caught it.
   The note said the consent row "is keyed on the posted `{slug}`'s own store, which is the
   storefront shape". **There is no slug in the route.** `GET card_cookie_consent` carries
   `Authenticate` and `PlanModuleCheck:Marketing` (measured), and the handler resolves
   `Store::where('slug', $request->slug)->first()` — request-keyed, with `Store` absent from
   `scoped_models`, so no predicate at all — then appends a line to
   `uploads/sample/<that store's slug>.csv`. That is the **`P1-SEC-95` shape on an authenticated
   route**: an entitled merchant can append to another tenant's GDPR consent file by naming its
   slug, gated only on that store's own `is_gdpr_enabled` and `cookie_logging`. **Open**: the rule
   it needs is keyed on a request SLUG, which this manifest has no vocabulary for, and the same
   handler is held by item 1. A path-traversal lead through the STORED slug is recorded in the queue
   as speculative and unchased.

It is counted here so the residual total is not silently zero; the gate asserts there is **exactly
one** residual handler and that its note names a queue id, so a new one cannot arrive unnoticed.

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
- **Anything about the other 67 modules.** `P1-SEC-76`'s read-only scan still lists **75 route rows
  across 54 handlers in 21 modules** as leads; this inventory executes the three the `P05-09` row
  names and nothing else. The Marketing handlers that scan listed are now all dispositioned here.
- **Deployment.** Nothing here is deployed and no migration is involved.
