# INV-008 — PREPARED, NOT APPLIED. THE DECISION IS `H4` AND IT IS THE OWNER'S.

Two drafts, which together are what `INV-008` needs and nothing more:

| draft | what it adds |
|---|---|
| `0001_draft_create_shipments_table.php.draft` | a `shipments` entity, plus `shipment_lines` |
| `0002_draft_add_warehouse_id_to_stock_movements.php.draft` | `stock_movements.warehouse_id` |

## The requirement, verbatim

From `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` §04-B:

    INV-008  تقسيم التنفيذ بين المستودعات والشحنات الجزئية.
             SPLIT FULFILMENT across warehouses, and PARTIAL SHIPMENTS

## What is already built, so that the gap is the real one

**The split across warehouses exists and is applied.** `App\Support\Commerce\WarehouseSelector::planFor()`
answers which of a store's warehouses should give up how many units for one line — a single source
where one can cover it, else a greedy fill — with an authorised override (`INV-007`), and
`App\Services\ProductStockService` applies it through `WarehouseInventory::sourceFrom()`.
`tests/Feature/Commerce/WarehouseStockSourcingTest` and `tests/Unit/Commerce/WarehouseSelectorTest`
drive it. So the *planning and execution* half of `INV-008` is not what is missing.

**What is missing is the RECORD, and it is missing twice.**

1. `stock_movements` has `store_id`, `order_id`, `product_id`, `variant_id`, `direction`,
   `quantity`, `applied`, `outcome`, `reason` and `correlation_token` — and **no `warehouse_id`**
   (measured against the migration, 2026-12-05). So after an order is sourced from two warehouses,
   nothing in the database says which one gave up what. `WarehouseStockSourcingTest`'s own docblock
   already records the consequence: a restock *"returns units to the DEFAULT, not to the warehouse
   they were sourced FROM"*, because there is nothing to read.
2. There is no shipment entity at all, so "partial shipments" has nowhere to live. An order's
   fulfilment is one `orders.delivered_status`, a single value for the whole order.

## Why this is the owner's decision and not an engineering one — `H4`

`orders.delivered_status` is **one state for one order**. Partial shipments mean an order can be
*partly* shipped, which is not a value that column can hold: either its meaning changes (it becomes
a summary derived from the shipments, so every reader of it — the DataTable, the Flutter admin app,
the storefront's order tracking, the delivery-boy app, `FulfilmentStateMachine`'s transition table —
is reading a derived figure rather than the stored fact), or a second source of truth appears beside
it. Both are material changes to an order's state model and to the shipped API contract.

**THE EXACT QUESTION, in one sentence:**

> Should `orders.delivered_status` become a value DERIVED from a new `shipments` entity — so that a
> partly-shipped order reports a summary rather than a stored state, with every existing reader
> (web, Flutter admin, storefront tracking, delivery app) re-pointed at the derivation — or should
> shipments be recorded alongside it, leaving `delivered_status` as the whole-order state it is
> today and accepting that it cannot express "two of three lines have gone"?

Nothing in `DECISION-ID-REGISTER.md` answers it, and no engineering report may answer it on the
owner's behalf: `CLAUDE.md` §4.1 is explicit that *"an engineering report deferring something is
not"* an owner decision.

## Why these files are here and not in `database/migrations/`

The same two independent properties `_sec13_pending/README.md` records, and the same convention:

1. Laravel discovers migrations with a **non-recursive** `glob($path . '/*_*.php')`, and nothing in
   this codebase registers a migration path under `database/migrations/`. So no `migrate`,
   `migrate:fresh` or `PackageMigrate` invocation reaches this directory.
2. Each file is named `*.php.draft`, so it cannot match `*_*.php` **even if** this directory were
   later registered as a migration path.

`tests/Feature/Commerce/Inv008ShipmentEntityIsPreparedTest` asserts both properties, asserts that
neither table nor the column exists in the suite's schema today (so no code can have come to depend
on them quietly), and asserts that this README names the decision rather than resolving it.

## What the drafts deliberately do NOT do

- **No reader is re-pointed.** Not one line of `app/` reads these tables, and that is asserted. The
  decision above is what chooses who reads what, so writing a reader now would be choosing for the
  owner in code while the document says the question is open.
- **No backfill.** `stock_movements.warehouse_id` is nullable with no default and no backfill:
  every existing row's sourcing warehouse is genuinely unknown, and `CLAUDE.md` forbids inventing
  historical values. NULL is the absence of a record, not a fourth category — the same rule
  `Order::SOURCES` states for `order_source`.
- **No `down()` that drops anything.** Every `down()` is a documented no-op, for the measured reason
  GATE F records: two drafts dropped a column *because* it existed and a rollback destroyed 45
  `cost_price` values.

## `H4` NAMES TWO DIFFERENT QUESTIONS, AND THE OTHER ONE IS ABOUT THE SAME COLUMN

Measured 2026-12-05, both sources read:

| where | what `H4` is there |
|---|---|
| `docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` (the `INV-008` row, twice) | *"`INV-008` … changes what `orders.delivered_status` means, which is open question `H4`"* — the question **this directory** prepares for |
| `docs/development/OWNER-DECISION-PACKAGE.md` §`H4` | *"May PENDING be a status the two integer doors can write?"* (`GAP-255`) — whether `delivered_status = 0` may be a WRITE TARGET on the admin and courier endpoints, because `6 (SHIPPED) → 0 (PENDING) → 2 (CANCELLED)` lands and the cancel arm restocks goods in transit |

**Both are about `orders.delivered_status` and they are not the same question**, so a `DECIDED` line
against one does not answer the other. This is `GAP-181`'s shape — one label naming two things —
arriving on a money-and-stock column.

**NO NEW ID IS INVENTED HERE.** `CLAUDE.md` §4.1 forbids inventing plan texts, and an id minted by
engineering is exactly the "deferral grounded in an engineering report" that section refuses. The
question is therefore stated in full words above, under the id the `INV-008` row itself uses, with
this collision recorded so that whoever answers it can see which `H4` they are answering.

## The adjacent rule this must not duplicate

The package's `H4` turns on *stock being credited for goods in transit*. **That rule belongs to the
return/cancellation lane, not here**, and nothing in this directory defines it: `shipments.status`
has its own closed vocabulary precisely so that adding a shipment entity does not quietly decide
what a cancellation does to stock. If the owner answers the traceability-row `H4` by deriving
`delivered_status` from shipments, the two questions become one change and should be sequenced
together.
