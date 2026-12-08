<?php

use App\Support\Database\ExchangePaymentRequestSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `J330` — THE COLLECTION RAIL FOR AN EXCHANGE DIFFERENCE THE CUSTOMER OWES.
 * =================================================================================================
 *
 * THE OWNER'S RULING OF 2026-12-05, verbatim, which is what this table is:
 *
 *     "Approve option C as the product completion target. Build the actual collection rail for
 *      legitimate exchanges where the customer owes a difference. Do not indefinitely defer this
 *      original functionality. Use the existing approved payment architecture. Provide an explicit
 *      payment request and customer acceptance flow. Bind the amount, currency, exchange, original
 *      order, merchant and customer. Verify authoritative payment confirmation. Prevent duplicate
 *      collection and cross-tenant payment attribution. Until the difference is genuinely settled,
 *      display an honest pending-payment state. Do not treat an obligation as collected merely
 *      because it was recorded. Do not perform irreversible fulfilment or financial effects that
 *      depend on unpaid settlement. Preserve valid refund-difference workflows when the merchant
 *      owes the customer. Mandatory independent financial and security review."
 *
 * It supersedes the 2026-12-03 ruling on the same id (*"option A, within the existing explicit
 * unsettled-record semantics"*), which permitted recording the obligation and nothing more. Every
 * clause of option A survives inside option C and none is relaxed: an unsettled difference is still
 * never represented as settled, settlement still happens only through an approved rail, and nothing
 * here fabricates a collection. What is added is the rail itself.
 *
 * **DEVELOPMENT AND TEST ONLY**, exactly as `order_exchanges`, `cod_collection_events`,
 * `order_return_inspections` and `module_payment_initiations` are, and for the reason their headers
 * give: the restriction is on who may run a migration against production, which is the owner's, and
 * it is not a property of this file. Nothing here has been run against production and nothing may be
 * without that decision. **No production execution is authorised by the ruling above.**
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY A SECOND TABLE RATHER THAN COLUMNS ON `order_exchanges`
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `order_exchanges` already carries `settlement_state`, `settlement_rail` and
 * `settlement_reference`, so four more columns there looks cheaper. It is the wrong shape for three
 * measured reasons:
 *
 *   1. **An exchange row is written once and never updated except by its own settlement write.**
 *      `App\Services\OrderExchange` has no update door at all — the class docblock relies on that
 *      ("there is no update door for an exchange row") in its argument for why a refusal is the
 *      only safe answer to an in-flight refund. A request that moves through requested → accepted →
 *      settled is a row with a lifecycle, and putting one inside an immutable row would break the
 *      property the other half of the feature reasons from.
 *   2. **A request can legitimately be declined and re-made.** A shopper who refuses the first
 *      quote and accepts a second one is one exchange with two requests. Columns can hold one.
 *   3. **The uniqueness that prevents duplicate collection is not the uniqueness of an exchange.**
 *      `order_exchanges_line_unique` is one exchange per returned line; what this table needs is
 *      one LIVE OR PAID request per exchange, and a provider reference that can never be spent
 *      twice anywhere on the platform. Those are two more unique keys on a different grain.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO UNIQUE KEYS, WHICH ARE THE RULING'S *"PREVENT DUPLICATE COLLECTION AND CROSS-TENANT
 * PAYMENT ATTRIBUTION"* TURNED INTO CONSTRAINTS
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **`exchange_payment_requests_blocking_unique` ON `blocking_exchange_id` ALONE.**
 *
 * `blocking_exchange_id` holds the exchange id for as long as this row BLOCKS another request for
 * the same exchange — that is, while the request is live (`requested`, `accepted`) and for ever
 * once it is `settled` — and is set to NULL when the request is `declined` or `cancelled`, which
 * are the two states that leave the obligation open to a fresh request. Both MySQL and SQLite treat
 * NULLs in a unique index as DISTINCT, so any number of abandoned requests coexist and at most one
 * live-or-paid request can exist per exchange. That is the duplicate-collection guard, at the
 * engine, where two concurrent requests cannot both pass it — the property
 * `App\Services\OrderExchange`'s own insert comment spends a paragraph on, because a PHP check
 * cannot have it.
 *
 * It is on the exchange id ALONE and not on `(store_id, order_exchange_id)`, which is a
 * cross-tenant decision and not a style one — the argument `cod_collection_events` records
 * verbatim for its own key. `order_exchanges.id` is globally unique, so the pair would admit one
 * more row than this does: store B writing a request for store A's exchange under B's own
 * `store_id`. The application refuses that (the request's `store_id` is the EXCHANGE's, never the
 * caller's) and this index refuses it at the engine as well.
 *
 * **`exchange_payment_requests_provider_reference_unique` ON `provider_reference` ALONE, GLOBALLY.**
 *
 * The provider's own identifier for the capture that paid this difference. It is NULL until a
 * provider confirms, so unpaid requests do not collide; once written it can never be written again
 * for any request, in any store. **That is the cross-tenant payment-attribution guard and it is the
 * reason the key is deliberately NOT scoped by `store_id`:** a capture reference identifies one
 * movement of money in the real world, and the attack this must refuse is precisely store B
 * presenting store A's capture as payment for B's own exchange. A `(store_id, provider_reference)`
 * key would permit exactly that, once per store. `order_gateway_references` scopes its key by store
 * because it answers a different question — *"has this store seen this capture"* — and
 * `App\Services\ExchangeDifferenceCollection` reads that table for the complementary check (is this
 * reference recorded against ANOTHER store?) rather than relying on either index alone.
 *
 * 191 CHARACTERS AND NOT 255. An index on a `varchar(255)` utf8mb4 column needs 1020 bytes, past the
 * 767-byte index limit of InnoDB without `innodb_large_prefix` — MySQL 5.6 and early 5.7 — so a
 * 255-length unique key makes this migration fail on engines this platform may still meet. 191 is
 * Laravel's own long-standing answer to the same arithmetic. No provider reference in this
 * repository approaches it: Stripe's are ~27 characters, PayPal's 17.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * NO FOREIGN KEYS, NO ELOQUENT MODEL, AND `store_id` WRITTEN OUT AT EVERY STATEMENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The same three reasons `order_exchanges` and `order_return_inspections` give, and all three apply
 * here unchanged: most models in `app/Models/` are `Cachable` and a money row served from before a
 * write is worse than no row; `BelongsToStore` would register a `StoreScope` that adds **no
 * predicate**, because `StoreScope::isActiveFor()` short-circuits for a model absent from
 * `config/tenancy.php`'s `scoped_models`, while `getGlobalScopes()` would report one (the
 * `Product`/`Category` trap); and joining `scoped_models` is a five-condition audit outside this
 * slice. A foreign key would also decide what a `DELETE` of an order or a customer does for the 70
 * vendored modules that read those tables, and the integrity this needs — *"the row belongs to this
 * store"* — is not expressible as one.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * EVERY TIMESTAMP IS NULLABLE, WHICH IS A CORRECTNESS DECISION AND NOT A CONVENIENCE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `cod_collection_events.collected_at` is a `timestamp NOT NULL` with no explicit default and is
 * the FIRST timestamp column in its table, so on a server with `explicit_defaults_for_timestamp`
 * **OFF** — the default on MySQL 5.7 and MariaDB before 10.10 — MySQL promotes it to
 * `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`, and any later UPDATE silently rewrites
 * the moment the cash changed hands. That table's guard exists to catch it.
 *
 * This table cannot meet that promotion at all, because every timestamp here is declared
 * `->nullable()`, which emits `timestamp NULL DEFAULT NULL` and is never promoted. It matters more
 * here than there: a request row IS updated, three times over its life (accepted, settled, closed),
 * so a promoted `requested_at` would be rewritten by the acceptance and `settled_at` by nothing at
 * all — the audit trail of WHEN the customer was asked and WHEN they paid, overwritten by the next
 * state change. Stated here rather than relied upon, and
 * {@see ExchangePaymentRequestSchema::assertCompatible()} checks the `on update` expression on a
 * driver that can report one.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * THE EARLY RETURN IS NOT BLIND, AND NEITHER IS THE CREATE
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A bare `if (Schema::hasTable(...)) return;` answers *"is there something by this name"* when a
 * migration needs *"is it the table I would have created"* — so it records the migration as **Ran**
 * against a structure nobody verified, and the wrong schema becomes permanent AND invisible. That is
 * `GateFSchemaGuard`'s opening paragraph and `ThemeSchemaGuard`'s measured defect, and
 * `order_exchanges`' own migration — written three days before the guard convention reached this
 * family — still carries the bare form. {@see ExchangePaymentRequestSchema::assertCompatible()}
 * compares the live structure against the declared one and **throws naming every disagreement**,
 * changing nothing. It is asserted after `Schema::create()` as well, so a server that mangles the
 * shape is reported rather than migrated.
 *
 * @see \App\Support\Database\ExchangePaymentRequestSchema  the declared structure and the guard
 * @see \App\Services\ExchangeDifferenceCollection          the only writer and the only reader
 * @see \App\Services\Payments\Collections\ExchangeCollectionOutcome  why `settled` needs a provider
 * @see \Tests\Feature\Commerce\J330ExchangeDifferenceCollectionTest
 * @see tests/Support/Security/bin/verify-exchange-payment-requests-migration-on-mysql.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('exchange_payment_requests')) {
            // Already there: prove it is the table this migration creates instead of assuming it.
            ExchangePaymentRequestSchema::assertCompatible();

            return;
        }

        Schema::create('exchange_payment_requests', function (Blueprint $table) {
            $table->id();

            /** The `order_exchanges` row this difference belongs to. Read, never guessed. */
            $table->unsignedBigInteger('order_exchange_id');

            /*
             * THE DUPLICATE-COLLECTION GUARD. Holds `order_exchange_id` while this row blocks a
             * second request — live or settled — and NULL once declined or cancelled. See the class
             * docblock for why NULLs being distinct is the point rather than a concession, and why
             * the key is not scoped by `store_id`.
             */
            $table->unsignedBigInteger('blocking_exchange_id')->nullable();

            /*
             * THE TENANCY PREDICATE, taken from the EXCHANGE row (which took it from the order) and
             * never from a request. `App\Services\ExchangeDifferenceCollection` writes
             * `where('store_id', ...)` at every statement because there is no scope behind this
             * table — see the class docblock.
             */
            $table->unsignedBigInteger('store_id');

            /** The DELIVERED order the exchange is against. Never modified by a collection. */
            $table->unsignedBigInteger('original_order_id');

            /*
             * WHO OWES IT. Taken from `orders.customer_id`, so the acceptance door can compare the
             * signed-in shopper against the obligation rather than against request input — the
             * pattern CLAUDE.md records four separate defects for getting wrong.
             *
             * NOT NULLABLE, and a guest order therefore cannot carry a request: `orders.is_guest`
             * exists and such an order has no customer to ask. The service refuses it by name
             * rather than writing a zero.
             */
            $table->unsignedBigInteger('customer_id');

            /*
             * `decimal(15, 2)`, the money scale this schema really uses — `store_order_financials`,
             * `store_wallets`, `order_refunds` and `order_exchanges` all carry it, and
             * `PaymentVerificationService` compares against `orders.final_price` at that scale with
             * a 0.005 tolerance. A money column that disagrees with its neighbours about its own
             * type is one somebody will compare across and be surprised by.
             *
             * NOT NULL and no default: a payment request with no amount is not a request.
             */
            $table->decimal('amount', 15, 2);

            /** ISO 4217, from the EXCHANGE row, which took it from the order. Never from a request. */
            $table->string('currency_code', 8)->nullable();

            /** `App\Services\ExchangeDifferenceCollection::STATE_*`. Not an enum: the vocabulary
                lives with the rules that read it, which is `cod_collection_events`' argument too. */
            $table->string('state', 32);

            /** `users.id` of the merchant or operator who asked. The audit trail proper is `AuditLog`. */
            $table->unsignedBigInteger('requested_by');

            /* Four moments, each written once and never by a later transition. All nullable, which
               is what keeps them off MySQL's `ON UPDATE CURRENT_TIMESTAMP` promotion — see the
               class docblock, where it matters more for this table than for its sibling. */
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('closed_at')->nullable();

            /** Why it was closed, for a human: `STATE_DECLINED`/`STATE_CANCELLED`'s own causes. */
            $table->string('closed_reason', 64)->nullable();

            /** The gateway that took the money. NULL until a provider confirms. */
            $table->string('provider', 64)->nullable();

            /*
             * THE PROVIDER'S OWN IDENTIFIER, never an order id and never an encrypted one — `APP_KEY`
             * is in this repository's git history and unrotated, so `Crypt::encrypt()` here is an
             * encoding and not a control. NULL unless `state` is `settled`, and `settled` cannot be
             * written without it: {@see \App\Services\Payments\Collections\ExchangeCollectionOutcome}
             * cannot be CONSTRUCTED as settled with an empty reference, so the guarantee is by type
             * rather than by discipline — the property `RefundOutcome` established for the opposite
             * direction.
             *
             * GLOBALLY UNIQUE. See the class docblock: this is the cross-tenant
             * payment-attribution guard, and 191 rather than 255 is InnoDB's 767-byte index limit.
             */
            $table->string('provider_reference', 191)->nullable();

            /*
             * WHAT THE PROVIDER SAID IT SETTLED, kept beside what was asked for rather than
             * replacing it. The service refuses a confirmation whose amount or currency disagrees
             * with the request, so these two equal `amount`/`currency_code` on every row that has
             * them — which is exactly why they are stored: a reconciler can see that the comparison
             * really happened, instead of inferring it from the absence of a refusal.
             */
            $table->decimal('settled_amount', 15, 2)->nullable();
            $table->string('settled_currency_code', 8)->nullable();

            $table->timestamps();

            /* ONE LIVE-OR-PAID REQUEST PER EXCHANGE, and ONE USE OF A CAPTURE PLATFORM-WIDE. Both
               arguments are in the class docblock; neither key is an optimisation. */
            $table->unique('blocking_exchange_id', 'exchange_payment_requests_blocking_unique');
            $table->unique('provider_reference', 'exchange_payment_requests_provider_reference_unique');

            /* The merchant's read: every request against one order, for the order screen. */
            $table->index(
                ['store_id', 'original_order_id'],
                'exchange_payment_requests_store_order_index'
            );

            /* The shopper's read: their own open requests in this store, for their account screen.
               `store_id` leads, so no separate index on it is needed — the redundant-prefix point
               `cod_collection_events` resolved against its own parked draft. */
            $table->index(
                ['store_id', 'customer_id', 'state'],
                'exchange_payment_requests_store_customer_index'
            );

            /* The exchange's own read, which the service makes on every request and every display.
               Not covered by either unique key: `blocking_exchange_id` is NULL on a closed row, and
               a closed row still has to be findable. */
            $table->index('order_exchange_id', 'exchange_payment_requests_exchange_index');
        });

        /*
         * AND THE RESULT IS VERIFIED, NOT ASSUMED. The guard compares what it can honestly compare
         * on the driver in front of it, names what it did not compare, and throws rather than
         * altering anything. See its docblock for the division.
         */
        ExchangePaymentRequestSchema::assertCompatible();
    }

    public function down(): void
    {
        // A DOCUMENTED NO-OP, which is the convention across this repository's money-table
        // migrations and is the right answer here for two reasons of its own.
        //
        // The convention first: two of the original GATE F drafts had a `down()` that dropped a
        // column BECAUSE it existed, and a rollback against a copy of production destroyed all 45
        // `products.cost_price` values and both `delivery_boys` commission columns with their data
        // -- measured, not reasoned. So every `down()` in that family is a no-op.
        //
        // THE FIRST REASON OF ITS OWN: THIS TABLE HOLDS SETTLEMENT EVIDENCE. A `settled` row carries
        // the provider's own reference for a payment a customer really made, and it is the ONLY
        // record on this platform that a particular exchange difference was collected -- nothing in
        // `orders` moves for an exchange, by owner ruling `J41`. Dropping the table destroys the
        // proof that a customer paid, which is the one thing it exists to hold.
        //
        // THE SECOND: DROPPING IT RE-OPENS EVERY OBLIGATION IT HAD CLOSED. `provider_reference` is
        // globally unique and is the guard against one capture paying two exchanges; with the table
        // gone, `mechanismIsAvailable()` answers false, every collect-direction exchange reverts to
        // having no rail at all, and the uniqueness that prevented a duplicate collection is gone
        // with it. A routine `migrate:rollback` would be a financial event.
        //
        // `order_exchanges`' own migration does drop its table, arguing that a table existing
        // nowhere in production returns the schema to its prior state. That argument is sound for a
        // table whose rows are a derived audit record and NOT for one whose rows are payment
        // evidence, which is the distinction `cod_collection_events` drew when it took the other
        // road for the same family. Drop this table by hand, on purpose, with a backup, or not at
        // all.
    }
};
