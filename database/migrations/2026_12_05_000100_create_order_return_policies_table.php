<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `P04-RET-02` — THE RETURN-POLICY TERMS THAT APPLIED TO AN ORDER, STORED ON THE ORDER.
 *
 * Owner Decision 10, 2026-12-05, in the clause this table exists for:
 *
 *   > *"Persist the approved return-policy terms applicable to the order so a later merchant
 *   >  setting change does not silently alter existing customer entitlements."*
 *
 * and, in the same ruling: *"Authorize the necessary development/test schema and settings
 * changes."*
 *
 * **DEVELOPMENT AND TEST ONLY, exactly as `order_return_inspections`, `order_fulfilment_stages`,
 * `module_payment_initiations` and `plan_purchase_intents` are, and for the reason their headers
 * give:** the restriction is on who may run a migration against production, which is the owner's
 * decision, and it is not a property of this file. Nothing here has been run against production and
 * nothing may be without that decision. `App\Services\ReturnWindowPolicy::available()` answers
 * false where the table does not exist and every entry point checks it first, so the platform
 * behaves byte-for-byte as it does today until an owner runs this.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * WHY A TABLE AND NOT TWO COLUMNS ON `orders`
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `orders` is read by 70 vendored modules and by three shipped Flutter order models, and this
 * repository's own history records what an added column there costs: `GATE F` exists because of it,
 * and two of its drafts dropped a column *because* it existed and a rollback destroyed 45
 * `cost_price` values. A separate table adds nothing to the order payload, so no client — shipped
 * or future — is shown a key it does not understand, which is the property `OrderFulfilment`'s
 * header names as the whole of its own safety.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * NO ELOQUENT MODEL
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` asserts CLAUDE.md's model census against
 * `count(glob('app/Models/*.php'))`, so any new file there turns a required CI test red, and this
 * workstream may not edit CLAUDE.md. `WarehouseInventory`, `ReturnInspection` and `OrderFulfilment`
 * all record the same constraint and reach the same answer on the merits: most models in
 * `app/Models` are `Cachable`, and this row is written at order creation and read back in the same
 * request by the storefront screen that follows — a `Cachable` model can serve the pre-write row.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 * UNIQUE (`order_id`) — ONE SET OF TERMS PER ORDER, EVER
 * ──────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The whole point of the row is that it does not change, so a second row for one order is not a
 * re-statement, it is an ambiguity about what a customer is entitled to. The index makes
 * `ReturnWindowPolicy::captureForOrder()`'s "write once" a property of the schema rather than a
 * property of the code path, which matters because `OrderObserver::created()` is reached by
 * thirteen writers and a gateway return can replay.
 *
 * `order_id` ALONE and not `(store_id, order_id)`: `orders.id` is a global auto-increment, so an
 * order id already names exactly one store. `store_id` is here as the **tenancy predicate** —
 * `ReturnWindowPolicy` writes `where('store_id', ...)` itself on every read, because this table is
 * not in `config/tenancy.php`'s `scoped_models` and `null_tenant => 'open'` means an unresolved
 * tenant adds no predicate at all.
 *
 * **NO FOREIGN KEYS**, for the reason `orders.replaced_order_id` and `order_return_inspections`
 * both give: `orders` is read by 70 vendored modules, a real FK changes what a `DELETE` does for
 * all of them, and the integrity this needs is *"the row belongs to this store"* — which a FK
 * cannot express and the service writes in PHP.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_return_policies')) {
            return;
        }

        Schema::create('order_return_policies', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* The tenancy predicate. Never inherited from a scope — see the header. */
            $table->unsignedBigInteger('store_id')->index();

            $table->unsignedBigInteger('order_id');

            /*
             * The discretionary window in CALENDAR days, as it stood when the order was placed.
             *
             * `unsignedInteger` with no default: a row that cannot state its own window is a row
             * that should not have been written, and `ReturnWindowPolicy` would rather read no row
             * (which is never enforced) than a row whose window defaulted to something nobody
             * approved. Zero is a legitimate, expressible value — the delivery day itself — which
             * is exactly why it must not also be the value an unwritten column falls back to.
             */
            $table->unsignedInteger('window_days');

            /*
             * What the window is counted FROM. One value today,
             * `ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY`, and it is stored rather than assumed
             * so that the ruling's *"from confirmed delivery, not from order creation"* is a
             * readable fact about each order rather than a convention a later reader has to infer.
             * A plain string, like `order_refunds.refund_status` and
             * `order_return_inspections.verdict`, and for the same reason: the vocabulary belongs
             * to the service, and a database enum would need a migration to extend.
             */
            $table->string('basis', 32);

            /*
             * THE APPROVED TERMS, AS TEXT, so a dispute can be settled from the record alone.
             *
             * JSON: the window, the basis, the statutory carve-out that applied, where the figure
             * came from (the store's setting or the authorised default) and a policy version. The
             * carve-out list is stored because widening or narrowing it later must not be claimable
             * retroactively in EITHER direction — a shopper should not lose a protection the terms
             * granted, and a merchant should not acquire an obligation the terms did not state.
             */
            $table->text('terms');

            /* When the terms were captured. Distinct from `created_at` so that a future
               administrative re-capture, if one is ever authorised, cannot be mistaken for the
               original. */
            $table->timestamp('captured_at')->nullable();

            $table->timestamps();

            $table->unique('order_id', 'order_return_policies_order_unique');
        });
    }

    /**
     * A DOCUMENTED NO-OP, the same posture as `create_order_return_inspections_table`,
     * `create_marketing_nudge_sends_table` and every GATE F migration.
     *
     * These rows ARE a customer's entitlement. Dropping the table does not restore the previous
     * behaviour for the orders that have one — it deletes the record of what they were promised,
     * irrecoverably, while `ReturnWindowPolicy` reads the absence as *"no policy recorded"* and
     * stops enforcing. So a rollback would silently convert a stated 14-day window into an
     * unbounded one and lose the evidence of either. Two GATE F drafts dropped a column *because*
     * it existed and a rollback destroyed 45 `cost_price` values; the lesson this repository took is
     * that a reversible-looking `down()` on a data table is a loaded gun. Removing this table is a
     * deliberate operator action, not a rollback.
     */
    public function down(): void
    {
        // Intentionally empty. See the method docblock.
    }
};
