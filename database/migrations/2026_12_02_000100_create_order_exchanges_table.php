<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `RET-003` / `RET-004` — THE AUDITABLE RECORD OF AN EXCHANGE AGAINST A DELIVERED ORDER.
 *
 * The owner's `J41` of 2026-12-02, verbatim:
 *
 *   *"Implement exchanges as auditable operations linked to the original delivered order. Do not
 *   reopen the delivered order. Use the actual original refundable amount and the explicitly quoted
 *   replacement price. Any difference must be collected or refunded through approved financial
 *   rails. No fabricated settlement or double inventory movement. Obtain independent financial
 *   review before integration."*
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `order_return_inspections`, `module_payment_initiations`
 * and `orders.replaced_order_id` are, and for the reason their headers give: the restriction is on
 * who may run a migration against production, which is the owner's, and it is not a property of this
 * file. Nothing here has been run against production and nothing may be without that decision.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY A TABLE AND NOT `orders.replaced_order_id`, WHICH ALREADY EXISTS — ONE EXACT FACT
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `orders.replaced_order_id`, its UNIQUE index and `OrderReplacement::cancelAndReplace()` look like
 * an exchange and **cannot serve one**: `Order::performProductReturn()` refuses unless
 * `delivered_status == 1`, and `cancelAndReplace()` refuses when `delivered_status != 0`. **No order
 * can be both.** `cancelAndReplace()` serves `ORD-006` — correct an order before it ships — and
 * merely shares a column; `GAP-365` records it driven on one order from both ends and pinned.
 *
 * And reusing it would require **reopening the delivered order**, which the ruling forbids in terms.
 * So the exchange is a row that POINTS AT the delivered order and changes nothing on it.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT EACH MONEY COLUMN IS, AND WHY THERE ARE THREE OF THEM RATHER THAN ONE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   `original_refundable`  what the customer is owed for the goods coming back. **Computed by
 *                          `RefundIntegrityService` and never by the exchange** — the ruling says
 *                          *"the actual original refundable amount"*, and this codebase already has
 *                          one engine that answers that question with a paid-amount bound, a tax
 *                          rule and a reconstruction of an order total a line return wrote down. A
 *                          second computation would be a second answer.
 *   `replacement_price`    the **explicitly quoted** price of the replacement goods. Quoted by the
 *                          merchant, validated, and never defaulted from the catalogue: a catalogue
 *                          lookup would be this file inventing which price an exchange carries,
 *                          which is one of the three values `J41`'s entry said were *"none
 *                          inferable"*.
 *   `difference`           `replacement_price - original_refundable`, SIGNED. Positive means the
 *                          customer owes; negative means the merchant does.
 *
 * `entitlement_basis` and `entitlement_bound` carry the engine's own provenance strings, so a
 * reviewer reading one row can see WHICH question produced the credit — the components, the paid
 * ceiling, or the order-total fallback. Money with no provenance is the shape this project keeps
 * re-finding; `store_order_financials` rows and `order_gateway_references` both carry it for the
 * same reason.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * `settlement_state` AND `settlement_reference`: THE SETTLEMENT CANNOT BE FABRICATED **BY SHAPE**
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `settled` is the only state that means money moved, and `App\Services\OrderExchange` writes it
 * only from a `RefundOutcome::isGenuineSettlement()` — a type that **cannot be constructed** as
 * settled without the provider's own reference. `settlement_reference` is NULLable and is the
 * provider's identifier, never an order id and never an encrypted one (`APP_KEY` is in this
 * repository's git history and unrotated, so `Crypt::encrypt()` here is an encoding, not a control).
 *
 * `settlement_rail` holds either the rail that settled it or **the reason there is none**, taken
 * from `RefundDriverRegistry`'s own four causes. Today that registry is EMPTY for a measured reason
 * — the ten gateways whose refund contract is in this repository record no provider capture
 * reference, and the three that record one have no refund contract here — so an exchange owing money
 * to a customer records `refund_unavailable` with the gateway's cause. **That is a genuine
 * dependency in the ruling's own words, not a licence to write `settled`.**
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * UNIQUE (store_id, original_order_id, product_id, variant_id) — ONE EXCHANGE PER RETURNED LINE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A replayed POST, a double click or a retried job is ONE exchange, enforced by the engine rather
 * than by a PHP check that two concurrent requests can both pass. This is the same reasoning
 * `2026_11_01_000100_add_unique_index_to_orders_replaced_order_id` records for the column it
 * guards, and the same one `order_return_inspections` records for its own key.
 *
 * `variant_id` is NOT NULL DEFAULT 0, which is this codebase's own spelling for "a simple product"
 * (`$variant_id == 0 || empty($variant_id)` in `Order::performProductReturn()` and
 * `OrderController::restoreReturnedStock()`, and `variant_id: 0` in `product_json` lines). A
 * NULLable column would make this index behave differently on MySQL and SQLite — the SQL standard
 * treats NULLs as distinct — so two exchanges for one simple product would both be insertable.
 *
 * **NO FOREIGN KEYS**, for the reason `orders.replaced_order_id` gives: `orders` and `products` are
 * read by 70 vendored modules, a real FK changes what a `DELETE` does for all of them, and the
 * integrity this needs is *"the row belongs to this store"* — which a FK cannot express and
 * `OrderExchange` writes as an explicit predicate at every statement.
 *
 * **ADDITIVE.** A new table, no column altered, no row rewritten, and `down()` drops only what
 * `up()` created. With the table empty nothing on this platform behaves differently, because the
 * only reader is `App\Services\OrderExchange` and the only writer is the same class.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_exchanges')) {
            return;
        }

        Schema::create('order_exchanges', function (Blueprint $table) {
            $table->id();

            /*
             * THE TENANCY PREDICATE. Not inherited from a scope: this table is absent from
             * `config/tenancy.php`'s `scoped_models` and has no Eloquent model at all, so
             * `OrderExchange` writes `where('store_id', ...)` itself at every statement. The
             * reasoning is `ReturnInspection`'s, verbatim and for the same three reasons — a
             * `Cachable` model can serve a stale row to a gate on money, `BelongsToStore` would
             * register a scope that adds no predicate while `getGlobalScopes()` reported one (the
             * `Product`/`Category` trap), and joining `scoped_models` is a five-condition audit
             * outside this slice.
             */
            $table->integer('store_id');

            /** The DELIVERED order this exchange is against. Never modified by the exchange. */
            $table->integer('original_order_id');

            /** The line coming back. */
            $table->integer('product_id');
            $table->integer('variant_id')->default(0);

            /** The line going out. May be the same product — a like-for-like swap. */
            $table->integer('replacement_product_id');
            $table->integer('replacement_variant_id')->default(0);

            /*
             * **`units` IS BOUNDED BY WHAT THE LINE RECORDS AS RETURNED, and the bound is in
             * `OrderExchange::record()` rather than here.** An independent financial review drove
             * the unbounded version: the same quote with `units` 1 / 2 / 5 moved replacement stock
             * 50 -> 49 / 48 / 45 and left credit, quoted price and difference identical every time,
             * so five units could leave the shelf against a two-unit returned line for a one-unit
             * quote.
             */
            $table->integer('units')->default(1);

            /*
             * `decimal(15, 2)` AND NOT `float`, for the four money columns. CLAUDE.md records that
             * `$table->float()` emits a MySQL `double` and that `2500000.49` round-trips exactly on
             * MariaDB 10.11 — so `float` is not the precision hazard it is often assumed to be — but
             * `decimal` is what every other money column in this schema uses
             * (`store_order_financials`, `store_wallets`, `order_refunds`) and a money column that
             * disagrees with its neighbours about its own type is a column somebody will compare
             * across and be surprised by. `15, 2` is `GateFProductionSchema`'s measured shape.
             */
            $table->decimal('original_refundable', 15, 2)->default(0);
            /*
             * **A TOTAL, NOT A PER-UNIT PRICE — stated because neither this file nor the service
             * said which, and an independent review asked.** `difference` has always been
             * `replacement_price - original_refundable`, i.e. the quote is the whole amount for the
             * `units` being sent. A per-unit reading would make every multi-unit exchange wrong by
             * a factor of the quantity, and the merchant-facing refusal for an over-large `units`
             * says so too.
             */
            $table->decimal('replacement_price', 15, 2)->default(0);

            /** SIGNED: positive means the customer owes, negative means the merchant does. */
            $table->decimal('difference', 15, 2)->default(0);

            /** ISO 4217, from the ORDER. Never from a request: see `OrderExchange::record()`. */
            $table->string('currency_code', 8)->nullable();

            /** `even` / `collect_from_customer` / `refund_to_customer`. */
            $table->string('direction', 32);

            /** See the class note: `settled` requires a provider reference and cannot be written without one. */
            $table->string('settlement_state', 48);

            /** The rail that settled it, or the named reason there is none. */
            $table->string('settlement_rail', 64)->nullable();

            /** The PROVIDER's own identifier. NULL unless `settlement_state` is settled. */
            $table->string('settlement_reference')->nullable();

            /**
             * The engine's own provenance for `original_refundable` — which question produced it.
             * `RefundIntegrityService::BASIS_*` and `::BOUND_*`.
             */
            $table->string('entitlement_basis', 64)->nullable();
            $table->string('entitlement_bound', 64)->nullable();

            /*
             * WHICH BOUND PRODUCED THE STORED CREDIT — `OrderExchange::CLAMP_*`.
             *
             * **The two columns above are the per-line ENTITLEMENT's provenance and not the
             * clamp's**, so before this column a clamped credit was byte-identical to an unclamped
             * one: `settlementAmount()` returns `capped` and the caller discarded it. An
             * independent review's finding, and it lands on `J41`'s first word — *"auditable"*.
             * Measured there: with a flat coupon and both lines returned, one ordering stores
             * 200.00 then 30.00 and the other 50.00 then 180.00; the aggregate is right and the
             * apportionment follows whichever order the merchant used, with nothing on either row
             * saying so.
             */
            $table->string('credit_clamped_by', 48)->nullable();

            /** `users.id` of whoever recorded it. The audit trail proper is `AuditLog::record()`. */
            $table->integer('created_by')->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            /* ONE EXCHANGE PER RETURNED LINE, enforced by the engine. See the class note. */
            $table->unique(
                ['store_id', 'original_order_id', 'product_id', 'variant_id'],
                'order_exchanges_line_unique'
            );

            /* The read `OrderExchange::forOrder()` makes, and the one the committed-credit bound
               makes on every create. Both are (store_id, original_order_id). */
            $table->index(['store_id', 'original_order_id'], 'order_exchanges_store_order_index');
        });
    }

    /**
     * Drops only what `up()` created.
     *
     * UNLIKE the GATE F migrations, whose `down()` is a documented no-op because they align a table
     * that already exists in production and a rollback there destroyed 45 `cost_price` values, this
     * migration CREATES a table that exists nowhere. Dropping it returns the schema to exactly the
     * state before `up()` ran, so a real `down()` is the honest one here. It will lose the rows, and
     * that is what dropping a table means.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_exchanges');
    }
};
