# Store Syria — First-Party Architecture Knowledge Graph

**Project:** Store Syria (`syriastore98`) — **Laravel 12** multi-tenant e-commerce SaaS, built on
the vendored WorkDo eCommerceGo platform.

| | |
|---|---|
<!-- GENERATED:provenance -->
| **Source commit** | `84d152ee7bc92946bd98fdb1ec9686e8aaac5fbb` |
| **Branch** | `claude/admiring-goldberg-74e7u4` |
| **Generated (UTC)** | 2026-12-17T11:21:04Z |
| **Tool / version** | local static-analysis script v2 (PHP tokenizer comment-strip + Python graph build); docs/architecture/tools/ -- no network access |
| **Graph direction** | directed |
| **Paths** | repo-relative only (no machine prefix anywhere in the artifacts) |
<!-- /GENERATED:provenance -->

The six rows above are **generated** from `graph.json`’s `meta` by `build-graph.py`;
everything else in this report is hand-written. The branch they name is the PR #144
integration branch, post-L12 consolidation.

> **This graph replaces the v1 artifact, whose source commit was `423d4d165` — a WAVE branch that
> predated the Laravel 12 / PRICE-002 / PRD-002 consolidation.** The 2026-12-12 continuation point
> recorded it as stale and the refresh as optional; it was refreshed because the stale graph did not
> contain the money surfaces the mandatory financial review is about.
>
> **The v1 generator was NOT committed** — it lived in a session scratchpad that no longer exists,
> so "regenerate with the recorded scripts" was not actually executable by anyone. **The generator
> is now committed** under `docs/architecture/tools/`, which is the substantive difference between
> v1 and v2 and the reason this artifact is reproducible rather than merely present.

---

## 0. Reproducing it

```bash
python3 docs/architecture/tools/build-graph.py .        # writes graph.json AND this
                                                        # report’s measured sections
python3 docs/architecture/tools/generate-viewer.py .    # writes graph.html from graph.json
```

Requires only `php` (for its tokenizer and for evaluating two config files), `git` and Python 3
standard library. **No network access, no third-party package, no API key, no account.**

### Why this and not Graphify

The owner's standing condition is that Graphify extraction may be used **only if local-only
operation can be verified and sensitive project data remains protected**. Graphify's own
documentation states that code parsing is local ("nothing leaves your machine") but it does **not**
establish zero egress for the tool as a whole, and its hosted MCP and semantic passes are
*authenticated remote services*. Against private repositories with an open data-exposure incident
(#120), documentation alone does not satisfy the condition, so extraction was **not run** — the
same decision the previous account reached, for the same reason, recorded here so it is not
re-litigated. A local script additionally carries Laravel semantics a generic extractor has no
concept of: `routes_to`, middleware attachment, Eloquent relationships, policy bindings, which
models are *really* tenant-scoped, and which classes sit on a money path.

**Zero egress is asserted here as a measurement, not a claim.** The viewer was loaded in a real
browser with every request intercepted: **0 non-`file://` requests, 0 console errors** (§9).

---

## 1. What was mapped (scope is an ALLOWLIST)

**Included (first-party only):** everything under `app/**` — controllers, models, services,
support, policies, middleware, scopes, providers, observers, listeners, events, notifications,
mail, rules, console commands, DataTables and the first-party payment directories
(`app/Payments`, `app/Coingate`, `app/Khalti`, `app/Xendit`) — plus `routes/*.php`,
`config/tenancy.php`, `bootstrap/app.php`, and `docs/development/master-plan/**`.

**Excluded by not being named:** `vendor/`, `packages/workdo/` (all 70 vendored WorkDo modules),
`node_modules/`, `storage/`, `uploads/`, `public/`, `*.sql` dumps, `.env` and any secret, key or
token, customer PII, and anything under incident #120.

The scope is an allowlist **on purpose**. CLAUDE.md records that a census which hunts for dangerous
things "is always short by the one nobody thought of" — a concatenation census keyed on dangerous
spellings reported **one** dynamic raw-SQL site where there were **fifteen**. A denylist of
secret-ish paths would fail the same way. Nothing is excluded by pattern; things are included by
name.

**Comments are stripped with PHP's own tokenizer before any parsing** (`strip-comments.php`), so no
node or edge can derive from prose. This repository has been bitten by the comment-census hazard
**eight** times in three syntaxes, and a graph builder is a census: a `use App\Models\Order;` inside
a commented-out block would otherwise become a dependency that does not exist. Comments are replaced
by one newline per line they spanned, so every surviving statement keeps its real line number.

---

## 2. Counts

<!-- GENERATED:counts -->
**Nodes: 2247 · Edges: 5000 · 740 nodes on a money path**

### Nodes by category

| category | n | |
|---|---:|---|
| `route` | 1038 |  |
| `support` | 366 |  |
| `controller` | 243 |  |
| `service` | 203 |  |
| `model` | 127 |  |
| `other` | 69 | a first-party class outside every other category |
| `middleware` | 58 |  |
| `external_base` | 38 | a vendor/framework class a first-party class extends |
| `console` | 22 |  |
| `payment` | 18 |  |
| `event` | 13 |  |
| `mail` | 11 |  |
| `provider` | 8 |  |
| `policy` | 7 |  |
| `listener` | 6 |  |
| `observer` | 6 |  |
| `request` | 5 |  |
| `masterplan_doc` | 4 | a Master Plan document node |
| `notification` | 2 |  |
| `rule` | 2 |  |
| `scope` | 1 |  |

By kind: `class` 1161, `route` 1038, `trait` 20, `interface` 18, `enum` 6, `doc` 4.

### Edges by type

| type | n | meaning |
|---|---:|---|
| `uses` | 2981 | a first-party `use` import resolving to another first-party node |
| `routes_to` | 957 | route → controller class |
| `extends` | 503 | class inheritance (incl. 38 external base classes) |
| `has_middleware` | 409 | route → middleware class, resolved through `bootstrap/app.php`'s alias map (16 aliases) |
| `relationship` | 109 | Eloquent `hasMany` / `belongsTo` / `morphTo` / … |
| `implements` | 34 | interface implementation |
| `policy_for` | 7 | policy class → the model it governs |

### Routes

1053 route declarations parsed: **963** bind a controller, **499** carry a name, **222** attach a
resolvable middleware alias, **4** are closures.
<!-- /GENERATED:counts -->

---

## 3. Tenancy facts carried in `meta.tenancy`

Read by **letting PHP evaluate `config/tenancy.php`**, not by regexing it:

<!-- GENERATED:tenancy -->
- `null_tenant` = **`open`** — when no tenant resolves the global scope adds **no predicate**.
- `enforcement_enabled` = **true**
- `scoped_models` (**11**): `Cart`, `Customer`, `DeliveryBoy`, `FlashSaleCondition`, `Menu`, `NotifyUser`, `OrderNote`, `OrderRefund`, `SupportConversion`, `SupportTicket`, `ThemeCustomizeOrder`.
<!-- /GENERATED:tenancy -->

**`Order`, `Product`, `Category` and `Store` are NOT scoped** — they are absent from that list, so
`StoreScope::isActiveFor()` short-circuits and they add no predicate for *any* principal.

> **A measured correction worth recording, because it is this project's signature failure mode.**
> The first version of this reader regexed the raw config and returned **six** scoped models and
> **no** `null_tenant`, against a real eleven and `open`. `config/tenancy.php` carries several
> hundred lines of commentary that *quote the very strings the regex looked for*. An undercount
> here would have been worse than an omission: CLAUDE.md's entire tenancy section turns on exactly
> which models are really scoped, and a graph quietly saying "six" would have been believed. The
> same fix was applied to the middleware alias map, which is now read from comment-stripped source.

<!-- GENERATED:cached -->
**78 of the 127 nodes in `app/Models/` are `Cachable`** (`meta` per-node flag `cached`), cross-checked against the figure CLAUDE.md asserts independently.
<!-- /GENERATED:cached -->

---

## 4. Highest-degree nodes (where the architecture concentrates)

<!-- GENERATED:degree -->
| node | category | degree |
|---|---|---:|
| `App\Http\Controllers\Controller` | controller | 264 |
| `Illuminate\Database\Eloquent\Model` | external_base | 250 |
| `App\Http\Middleware\CustomAuth` | middleware | 192 |
| `App\Models\User` | model | 192 |
| `App\Http\Controllers\Api\DashboardController` | controller | 155 |
| `App\Http\Controllers\Api\ApiController` | controller | 119 |
| `App\Http\Middleware\AdminApiLog` | middleware | 115 |
| `App\Models\Store` | model | 114 |
| `App\Models\Product` | model | 109 |
| `App\Models\Order` | model | 90 |
| `App\Models\Plan` | model | 90 |
<!-- /GENERATED:degree -->

`CustomAuth` — at the degree the table above measures — is the single most load-bearing
authorization node in the system, and is
the middleware whose token-to-guard behaviour CLAUDE.md names as the most productive defect shape in
the codebase (a merchant's or driver's token passes it while `auth('customers')` stays null). The
graph makes its reach visible; it does not make it safe.

---

## 5. The L12 consolidation surfaces (absent from the v1 graph)

All present and reachable in this graph — the reason the refresh was done:

- **PRICE-002:** `App\Support\Commerce\{PriceListReader,PriceListDirectory,PriceListRate}`,
  `App\Support\Database\PriceListSchema`, `App\Http\Controllers\PriceListController`, and the
  engine nodes it layers into — `App\Support\Commerce\{DiscountStackPolicy,WholesaleLinePrice}`,
  `App\Services\Commerce\PriceExplanation`.
- **PRD-002:** `App\Http\Controllers\ProductTemplateController`,
  `App\Services\Catalogue\ProductTemplates`, `App\Support\Catalogue\ProductTemplate`.
- **Midtrans refund rail:** `App\Services\Payments\Refunds\Midtrans*` + the registries.
- **MKT-005:** `App\Support\Segments\SegmentDefinition`.
- **INV-006:** `App\Support\Commerce\SaleAvailability`.
- **CUST-003:** `App\Support\Search\SynonymRegistry`.
- **SUPPORT-004:** `App\Support\SupportAccess\SupportAccessEnforcement`.

---

## 6. Viewer (`graph.html`)

Self-contained, offline, 1.1 MB. Plain SVG and hand-written JavaScript — **no d3, no cytoscape, no
CDN, no font host**, because a vendored minified library inside a committed artifact is exactly the
unauditable blob a reviewer cannot check. Graph data is inlined as a JSON island, so there is no
`fetch()` and no `file://` XHR problem. Pan, zoom, search, per-category and per-edge-type filters, a
**money-paths-only** filter (719 nodes), and a click-through detail panel listing a node's incoming
and outgoing edges. Node coordinates come from a deterministic layered layout computed in
`build-graph.py`, so re-running on the same tree produces the same picture and a `graph.json` diff
shows real structural change rather than jitter.

---

## 7. Limitations (honest)

1. **It is a navigation aid, not proof.** A node existing does not mean a requirement is
   implemented, correct, or reachable. Verify source before any implementation, security or
   financial decision. This is unchanged from v1 and is the most important line in this file.
2. **Eight first-party PHP files carry no node**, because they declare no class, interface, trait
   or enum: `app/Helper/helper.php`, the five `app/Libraries/Easebuzz/*.php` procedural files, and
   `routes/channels.php` + `routes/console.php` (no matched route declarations). **`helper.php`
   matters** — it is where POS reads the store-wide price list — so its absence is a real gap in
   coverage, not a tidy one. 1121 of 1129 first-party PHP files are represented.
3. **`uses` edges come from `use` imports**, so a class resolved at runtime (container binding,
   string class name, facade) produces no edge. The graph understates coupling.
4. **Route parsing is static.** Routes built in loops, from arrays, or inside modules loaded via
   `add_on_managers` rows are not represented. Module routes are out of scope entirely.
5. **`financial: true` is a NAME-AND-PATH HEURISTIC and a viewer hint, not a security control.** It
   is useful for orientation and must not be cited as the boundary of the money surface.
6. **`policy_for` edges are inferred from the `*Policy` naming stem**, not from a registered
   binding in a service provider.
7. **The graph does not know about `add_on_managers`.** Module reachability — the mechanism
   CLAUDE.md warns is invisible to the test suite — is not modelled.

---

## 8. Sanitization of the artifacts

`graph.json` and `graph.html` were scanned after generation. **Clean** on every check: no absolute
machine path (`/home/`, `/root/`, `/Users/`, `C:\`), no `uploads/` or `storage/` path, no private
key block, no AWS key id, no Stripe live key, no JWT, no `base64:` application key, no email
address, no URL-shaped text, and no digit run long enough to be an identifier or phone number.

The strings `vendor/`, `packages/workdo`, `.env`, `.sql` and `incident #120` each occur **exactly
once**, all inside the single `meta.excluded` field, which deliberately *names the categories that
were excluded*. Naming an exclusion is not an inclusion.

The viewer's zero-egress property was **measured, not asserted**: loaded in headless Chromium with
every network request intercepted, it issued **0 non-`file://` requests** and logged **0 console
errors**, while rendering all 2180 nodes and 4828 edges; search and the money filter were exercised
in the same run.

---

## 9. Flutter admin app

The second repository, `fullstackfull/StoreSyria_app98`, carries its own sanitized graph at
`graphify-out/` on `main` (`611b44234`), with a pointer in that repository's `CLAUDE.md`. It is
**current** — it was generated from the merged Flutter main and that main has not moved — so it was
reused rather than regenerated.

### Artifacts

| file | what it is |
|---|---|
| `graph.json` | nodes + edges + `meta` (counts, tenancy facts, route stats, middleware aliases, source commit) |
| `graph.html` | self-contained offline viewer; opens with no network |
| `GRAPH_REPORT.md` | this file |
| `../tools/` | the generator: `strip-comments.php`, `build-graph.py`, `generate-viewer.py` |
