<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Log;

/**
 * PHASE 06 `IAM-004` — THE CATALOGUE WRITE REACHES THE CENTRAL AUDIT LOG.
 * =================================================================================================
 *
 * «سجل تدقيق مركزي واستجابة للحوادث.» *A central audit log and incident response.*
 * `docs/development/master-plan/DECISION-ID-REGISTER.md` §06-G.
 *
 * THIS CLASS CLOSES A GAP THAT WAS WRITTEN DOWN TWICE IN THIS REPOSITORY AND LEFT OPEN.
 *
 *   {@see \App\Services\OperatorCatalogueWrite}'s class docblock: *"no catalogue write is
 *   audit-logged anywhere in this application … So a price edited while impersonating is
 *   indistinguishable in the record from one the merchant made themselves."*
 *
 *   `docs/development/phase-6/PHASE-06-IAM-FAMILY.md` §6: *"It is **not** called for a product, a
 *   price, a stock level or a variant. … the remaining work is to add the audit call on the
 *   catalogue write … It is the remaining `IAM-004` gap."*
 *
 * The attribution half landed on 2026-12-04 — {@see AuditLog::IMPERSONATED_BY} names the operator
 * driving an impersonated session — and it had no call site on this door, so an operator could
 * re-price a merchant's product through the one delegation mechanism that exists and the trail held
 * **nothing at all**. The marker without a call site records an absence perfectly.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SEAM AND NOT AN ELOQUENT OBSERVER, which is the obvious alternative and is wrong here.
 *
 * An observer on `Product` fires for every write in the process, which on this codebase means the
 * ORDER paths as well: `ProductStockService` performs builder writes on the stock columns (which an
 * observer would miss anyway, `CLAUDE.md` records both halves of that measurement), and the
 * storefront's own cart and refund paths touch products. A trail that cannot tell *a merchant
 * re-priced this* from *a shopper bought one* answers neither question. `IAM-004`'s subject is the
 * **actor**, so the record belongs at the doors a person drives.
 *
 * It also makes the coverage greppable, which is the property
 * {@see \App\Services\OperatorCatalogueWrite} chose for the same reason and states in its own
 * docblock: `grep -rn 'CatalogueAudit::' app/` lists every audited door, and a new catalogue writer
 * that records nothing is visible as an **absence**. `CatalogueWriteIsAuditedTest` asserts that set
 * in both directions so the absence is a red test rather than a reading exercise.
 *
 * -------------------------------------------------------------------------------------------------
 * A FAILED AUDIT MUST NOT UNDO A SUCCESSFUL SAVE, AND THAT IS A MEASURED HAZARD RATHER THAN
 * CAUTION.
 *
 * `ProductController::store()` wraps its whole body in `catch (\Exception $e)` and answers
 * `{"flag":"error","msg":$e->getMessage()}`. The product is already saved by the time the success
 * tail runs — so an exception thrown by an audit call there would show the merchant an error for a
 * save that DID happen, and the merchant would try again and create a duplicate. The same applies
 * to the Admin API doors, whose refusal shape is HTTP 200 with `status: 0`.
 *
 * So every entry point here swallows `\Throwable` and logs. The direction is deliberate: the trail
 * is a RECORD and not a control, and nothing in this product refuses a write because it could not
 * be recorded. Where a gap matters it is visible in the log rather than in the merchant's face.
 * The one message has **no apostrophe**, because `SecurityLogInventoryTest` and
 * `resync-observability-inventory.py` extract the literal with a regular expression that stops at
 * the first quote — `FeatureControl::targets()` records the same constraint for the same reason.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH FIELDS ARE RECORDED, AND WHY THIS LIST.
 *
 * The owner's `F206` decision names the catalogue nouns: *"their products, their prices, their
 * stock or their variants"*. {@see self::RECORDED_FIELDS} is those nouns and nothing else — not the
 * description, not the images, not the custom fields. Two reasons, both stated rather than implied:
 * a `detail` or `specification` column holds editorial prose that would make every row enormous and
 * the diff unreadable, and the question an incident response asks of this table is *what did it
 * cost and how many were there*. A field outside the list is not recorded as changed, and this
 * paragraph is where to look when that is wrong.
 *
 * VALUES ARE STRINGS, every one of them. `products.price` is a `double` in this schema (a
 * `$table->float()` emits a MySQL `double`, measured on MariaDB 10.11 — `CLAUDE.md` §1) and
 * `audit_logs.old_values` is a JSON cast, so an un-normalised read gives `100` here and `100.0`
 * there for the same stored value and a reader comparing two rows sees a change that did not
 * happen. Casting both sides to `string` once, here, is the only place that cannot drift.
 */
final class CatalogueAudit
{
    /** A product row was created by a person through one of the catalogue doors. */
    public const ACTION_CREATED = 'catalogue.product_created';

    /** A product row was saved over by a person — its price, its stock or its identity. */
    public const ACTION_UPDATED = 'catalogue.product_updated';

    /** A product row was destroyed by a person. */
    public const ACTION_DELETED = 'catalogue.product_deleted';

    /** Every action this class writes, so a reader has one list to query. */
    public const ACTIONS = [self::ACTION_CREATED, self::ACTION_UPDATED, self::ACTION_DELETED];

    /**
     * The catalogue fields `F206` names. See the class docblock for why it is these and not the
     * whole row.
     *
     * @var array<int, string>
     */
    public const RECORDED_FIELDS = [
        'name',
        'price',
        'sale_price',
        'cost_price',
        'product_stock',
        'stock_status',
        'track_stock',
        'status',
        'variant_product',
    ];

    /**
     * What the recorded fields hold right now, as strings.
     *
     * Call it BEFORE the save for the "before" half: `$product` on the web editor's door is
     * route-model bound and mutated in place, and `save()` runs `syncOriginal()`, so
     * `getOriginal()` after a save returns the NEW values. A snapshot taken late records no change
     * at all and reads exactly like a correct row.
     *
     * @return array<string, string|null>
     */
    public static function snapshot(mixed $product): array
    {
        $out = [];

        if (! is_object($product)) {
            return $out;
        }

        foreach (self::RECORDED_FIELDS as $field) {
            $value = $product->{$field} ?? null;

            $out[$field] = $value === null ? null : (string) $value;
        }

        return $out;
    }

    /** A product was created. */
    public static function created(mixed $product): void
    {
        self::write(self::ACTION_CREATED, $product, [], self::snapshot($product));
    }

    /**
     * A product was saved over.
     *
     * NOTHING IS WRITTEN WHEN NO RECORDED FIELD MOVED, and that is the behaviour rather than an
     * optimisation: the editor's Save button posts the whole form, so a merchant who opens a
     * product, changes an image and saves would otherwise get a row claiming a price change whose
     * before and after are identical. A trail whose rows mostly say "nothing changed" is one
     * nobody reads, and the rows that matter are then invisible among them.
     *
     * The DIFF is recorded, not the whole snapshot — `old_values` and `new_values` carry only the
     * fields that really moved, so a reader does not have to compare nine pairs to find the one.
     *
     * @param  array<string, string|null>  $before  from {@see self::snapshot()}, taken before the save
     */
    public static function updated(mixed $product, array $before): void
    {
        $after = self::snapshot($product);

        $changedOld = [];
        $changedNew = [];

        foreach (self::RECORDED_FIELDS as $field) {
            $was = $before[$field] ?? null;
            $now = $after[$field] ?? null;

            if ($was !== $now) {
                $changedOld[$field] = $was;
                $changedNew[$field] = $now;
            }
        }

        if ($changedOld === []) {
            return;
        }

        self::write(self::ACTION_UPDATED, $product, $changedOld, $changedNew);
    }

    /**
     * A product was destroyed.
     *
     * The snapshot goes in `old_values` and `new_values` stays empty, because the row is the only
     * place the destroyed product's name, price and stock still exist. `$before` is accepted so a
     * caller that has already deleted the row can still say what was in it; without it the snapshot
     * is taken from the model handed in, which Eloquent keeps populated after `delete()`.
     *
     * @param  array<string, string|null>|null  $before
     */
    public static function deleted(mixed $product, ?array $before = null): void
    {
        self::write(self::ACTION_DELETED, $product, $before ?? self::snapshot($product), []);
    }

    /**
     * @param  array<string, string|null>  $old
     * @param  array<string, string|null>  $new
     */
    private static function write(string $action, mixed $product, array $old, array $new): void
    {
        /*
         * NO SUBJECT, NO ROW — AND THIS GUARD WAS ADDED BECAUSE A MUTANT SURVIVED WITHOUT IT.
         *
         * `AuditLog::record()` accepts a null subject by design (the operator-session and
         * impersonation-bracket rows have none), so a caller that handed this class a null wrote a
         * perfectly real row with `subject_type` and `subject_id` both null. Measured: the mutation
         * that makes `ProductController::store()` read only `$Product` — the WRONG one of its two
         * product variables for the variant branch — then still produced a row, and a test asserting
         * only "a row exists" passed against a door that had recorded nothing about any product.
         *
         * A catalogue row whose subject is unknown answers no question this requirement asks, and
         * it actively hides the absence. Refusing it is the honest direction, and it is why
         * `CatalogueWriteIsAuditedTest` can assert the subject rather than the count.
         */
        if (! is_object($product) || empty($product->id)) {
            Log::warning('CatalogueAudit was asked to record a catalogue write with no subject; nothing was written.', [
                'audit_action' => $action,
            ]);

            return;
        }

        try {
            AuditLog::record($action, $product, $old, $new);
        } catch (\Throwable $failure) {
            /*
             * SWALLOWED AND LOGGED. See the class docblock: the save has already happened by the
             * time this runs, and `ProductController::store()`'s own `catch (\Exception)` would
             * turn a thrown audit failure into an error message for a product that really was
             * created. No apostrophe in the message, for the inventory extractor.
             */
            Log::warning('CatalogueAudit could not record a catalogue write; the write itself stands.', [
                'audit_action' => $action,
                'exception' => $failure->getMessage(),
            ]);
        }
    }
}
