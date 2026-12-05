# INV-008 — ONE HALF DELIVERED, ONE STILL PREPARED. THE REMAINING DECISION IS `H4` AND IT IS THE OWNER'S.

**READ THIS FIRST: THIS DIRECTORY HELD TWO DRAFTS AND NOW HOLDS ONE.** The shipment half of
`INV-008` is **built and migrated**; only `stock_movements.warehouse_id` is still prepared-not-applied.

| draft | what it adds | state |
|---|---|---|
| ~~`0001_draft_create_shipments_table.php.draft`~~ | a `shipments` entity, plus `shipment_lines` | **SUPERSEDED AND DELETED** — see below |
| `0002_draft_add_warehouse_id_to_stock_movements.php.draft` | `stock_movements.warehouse_id` | still prepared, not applied |

## The requirement, verbatim

From `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` §04-B:

    INV-008  تقسيم التنفيذ بين المستودعات والشحنات الجزئية.
             SPLIT FULFILMENT across warehouses, and PARTIAL SHIPMENTS

## Why draft 0001 is gone: the owner decided, and the work landed

The owner's account-transfer instruction of **2026-12-05** settles the shipment half, in its own
words — decision 8 of ten:

> `INV-008` (proper recorded shipments with an independent shipment data model, dev/test migrations
> authorized, no parallel order engine, no production migration)

`claude/m-e-ship` then delivered it (integrated at `5150473fd`) as two ordinary, discoverable
migrations — **`order_shipments` and `order_shipment_lines`**, not the draft's `shipments` and
`shipment_lines`. The draft was deleted rather than left beside them, because a prepared migration
sitting next to the real one is how GATE F froze a guessed column type in place: the provisional
definition creates the table and the correct migration then no-ops behind its own `hasTable()`
guard.

**The supersession was checked column by column, not inferred from the names.** Every column draft
0001 proposed is present in the delivered pair, and the delivered pair adds constraints the draft
did not have:

| draft 0001 | delivered | note |
|---|---|---|
| `store_id`, `order_id`, `warehouse_id` | same | |
| `status` | `state` | renamed |
| `shipped_at` | `dispatched_at` | renamed |
| `delivered_at`, `tracking_number`, `carrier`, `timestamps` | same | |
| `created_by` | `recorded_by` | renamed |
| — | `reference` + `unique(store_id, reference)` | **added**: an idempotency key the draft had none of |
| — | `cancelled_at`, `notes` | added |
| lines: `shipment_id`, `product_id`, `variant_id`, `quantity` | same | |
| — | `line_key` + `unique(shipment_id, line_key)` | **added**: one line per shipment, enforced |

`no production migration` is unchanged and is NOT something this directory or any test can
establish: there is no production access from here at all. What the suite does hold is that the
remaining draft cannot run by accident.

## What is still missing, and it is a real record

`stock_movements` has `store_id`, `order_id`, `product_id`, `variant_id`, `direction`, `quantity`,
`applied`, `outcome`, `reason` and `correlation_token` — and **no `warehouse_id`** (measured against
the migration, re-measured 2026-12-05 after the shipment work landed). So after an order is sourced
from two warehouses, nothing in `stock_movements` says which one gave up what.
`WarehouseStockSourcingTest`'s own docblock records the consequence: a restock *"returns units to the
DEFAULT, not to the warehouse they were sourced FROM"*, because there is nothing to read.

Note that this is **not** closed by the delivered shipment tables even though `order_shipments`
carries a `warehouse_id`: that column says which depot a SHIPMENT went out of, which is the
dispatch record. It does not say which depot a given stock MOVEMENT took units from, and a restock
reverses movements, not shipments.

## What is already built, so that the gap is the real one

**The split across warehouses exists and is applied.** `App\Support\Commerce\WarehouseSelector::planFor()`
answers which of a store's warehouses should give up how many units for one line — a single source
where one can cover it, else a greedy fill — with an authorised override (`INV-007`), and
`App\Services\ProductStockService` applies it through `WarehouseInventory::sourceFrom()`.
`tests/Feature/Commerce/WarehouseStockSourcingTest` and `tests/Unit/Commerce/WarehouseSelectorTest`
drive it. So the *planning and execution* half of `INV-008` was never what was missing.

## THE EXACT QUESTION that is still open — `H4`

**Where is a stock movement's warehouse recorded, and what happens to the movements already
written without one?**

Adding `stock_movements.warehouse_id` is one line of schema. What makes it the owner's is the
second half: every `stock_movements` row written before it exists has no warehouse, so a restock
reading the column finds `NULL` and must choose — refuse, fall back to the default depot (today's
behaviour, and the one that silently moves stock to the wrong building), or treat the order's
shipment record as the answer where one exists. That is a change to what the inventory ledger
MEANS for historical rows, and it is adjacent to the same class of question the owner answered for
`orders.delivered_status`: `delivered_status` is one state for one order, and partial shipments
could not live in it, which is why the shipment record had to be its own entity rather than a new
value in that column. The owner settled THAT much. This one is not settled.

**And one residual on `delivered_status` is NOT claimed settled here either**, because
`docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `INV-008` row still carries it:
decision 8 settles WHERE a partial shipment is recorded (its own entity, not a new value in
`delivered_status`), and it does not say whether `orders.delivered_status` should from now on be
DERIVED from the shipment states or stay the merchant's own manual field. That row is the ledger
and it governs; this directory records only the column.

**No retrospective rewrite of existing `stock_movements` rows is proposed here, and none may be
performed on the strength of this document.**

## What engineering has done, and what it has not

Done: the draft, its indexes, a `down()` that is a documented no-op, and the tests in
`tests/Feature/Commerce/Inv008ShipmentEntityIsPreparedTest` that hold all of it in place.

Not done, and not to be done without an answer to the question above: applying the draft, writing
any first-party reader of `stock_movements.warehouse_id`, or changing what a restock does with a
movement whose warehouse is unknown.
