# `ADM-001` / `E4` — the scope reading of «لوحة قيادة شاملة للمنصة»

> **DECIDED 2026-12-12 under the ops/admin lane's delegated authority for routine product/scope
> readings.** Reading **(a): the recovered one-line requirement DESCRIBES WHAT EXISTS.** The row is
> **not promoted** by this: human VISUAL acceptance remains the owner's, and `ADM-001` stays
> `PARTIALLY IMPLEMENTED` until it is given. This decision settles only the engineering/scope half
> that `E4` names — whether anything is still owed to BUILD — and the answer is no.

## The question

`E4` (carried in the `ADM-001` row of `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`) asks the owner's
reading of the recovered requirement:

> «لوحة قيادة شاملة للمنصة.» — *A comprehensive platform command dashboard.*

Three readings were possible, and they imply different work:

| reading | meaning | implied work |
|---|---|---|
| **(a) describes what exists** | the operator dashboard that ships IS the comprehensive command dashboard the one line names | none — record and verify |
| (b) a superset | the requirement asks for more than what exists | build the named additional capability |
| (c) a replacement | the requirement asks for a different dashboard that supplants the current one | rebuild |

## The decision: (a), and why

The one line asks for a **comprehensive** command dashboard, and the surface that ships is one. A
command dashboard is comprehensive when it (i) reports the platform's own figures, (ii) surfaces
what needs the operator's decision today, and (iii) offers a route to every operator-only command
group. The operator dashboard does all three:

- **(i) figures** — `resources/views/superadmin/dashboard.blade.php` renders six count tiles (merchants, plan orders, plans, popular coupon, popular plan, plan requests) plus per-store popularity, top-selling store and top-customer panels.
- **(ii) pending decisions** — the `J35` attention block (`App\Support\Operator\OperatorDecisionQueue`) shows what is waiting across all six decision populations and links the unified queue `platform/decisions`.
- **(iii) every command group** — the "Across the whole platform" panel links revenue, analytics, resources, operations, incidents, official-website content, feature control, maintenance, release notes, and the three work queues (verification, dangerous-action approvals, support access); Store 360° (`ADM-002`) is reached through the merchants tile.

**It is not (b) a superset.** `DECISION-ID-REGISTER.md` states the requirement in one line and names
no capability beyond "a comprehensive dashboard". Inventing an additional required panel would be
inventing scope, which the ops/admin lane escalates rather than decides; nothing in the recovered
plan supports a specific missing capability. (`J35`, decided 2026-12-06, already added the one
capability the package itself argued for — the operator decision queue — so the single concrete
candidate for a superset is already built.)

**It is not (c) a replacement.** There is no competing dashboard. The surface that exists IS the
operator's command dashboard, and it reached its present state by being built up against this
requirement (`GAP-231`, `GAP-355`, `NAV-004`, `J35`), not beside it.

## Why nothing is built against this decision

The task that carried this decision authorised BUILDING "any genuinely-missing command-dashboard
panel … e.g. a single landing surface linking the groups + the decision queue, **if absent**". It is
not absent, and its presence is **ratcheted in all three respects**, so it cannot silently decay:

| claim | ratchet |
|---|---|
| every operator-gated `platform/<segment>` screen is reachable from the operator navigation (incl. `platform/decisions`) | `tests/Feature/Saas/OperatorPlatformNavigationTest` — computes the subject set from the booted route table, not a typed list |
| the dashboard links every platform screen in its panel, each with a distinguishing sentence | `tests/Feature/Saas/OperatorDashboardPlatformLinksTest` |
| the dashboard surfaces the unified decision queue when something is waiting | `tests/Feature/Saas/OperatorDecisionQueueTest::test_the_dashboard_carries_the_queue_when_something_is_waiting` |

Adding a further standing link to the unified decision queue in the dashboard panel was considered
and rejected as gold-plating: the queue is already reachable three ways (a standing sidebar entry
pinned by the navigation census, the conditional dashboard alert, and the three sub-queue links in
the panel), and a new translatable string in that heavily-ratcheted view would add localisation
surface for no reachability gain.

## What is NOT decided here

- **Human visual acceptance** stays the owner's. `ADM-001` remains `PARTIALLY IMPLEMENTED`; this note
  does not promote it, and the owner may of course read the requirement as (b) or (c) and reopen it.
- The two uncounted-`payment_status` cards named in the `ADM-001` row's `Gap (c)` are a separate,
  owner-decided matter (`J48`) and are untouched here.
