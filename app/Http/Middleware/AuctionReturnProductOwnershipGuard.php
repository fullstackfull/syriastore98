<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ComparesRowOwnership;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * S39-3 / P1-INV-16 (#61) — THE STOCK ROW `auction-order-return` RESTOCKS IS NAMED BY THE REQUEST,
 * AND NOTHING ASKS WHOSE IT IS.
 * ================================================================================================
 *
 * `ModuleOrderMutationGuard` authorises the auction ORDER the request names. Its own docblock says,
 * under "WHAT THIS GUARD CANNOT CLOSE", that it cannot authorise a second row the vendored handler
 * then picks out of the first one's data. This guard is that second question for one of its six
 * routes, and `BundleProductMemberOwnershipGuard` is the precedent: a row guard answers *whose
 * record may I edit*, a member guard answers *which other rows may that record reach*.
 *
 * ------------------------------------------------------------------------------------------------
 * THE ROW THE HANDLER WRITES COMES FROM THE REQUEST, NOT FROM `product_json`. MEASURED, AND IT IS
 * THE ONE FACT THAT DECIDES WHAT THIS GUARD CHECKS.
 *
 * `packages/workdo/AuctionProduct/src/app/Models/AuctionProductOrder::product_return()` restocks
 *
 *     Product::find($product_id)                                            // the request's value
 *     ProductVariant::where('product_id', $product_id)->where('id', $variant_id)->first()
 *
 * where `$product_id` and `$variant_id` are `$request->product_id` / `$request->variant_id`, handed
 * through `AuctionOrdersController::order_return()` unexamined. The stored `product_json` is only
 * ever COMPARED against those values (`$product['product_id'] == $product_id`); no id inside it is
 * ever dereferenced. So the containment question is *"is the product the REQUEST names mine"*, and
 * decoding the stored member list — which is what a first reading of this row proposes — would
 * authorise rows the handler never touches while leaving the ones it does touch unasked about.
 *
 * `Product` and `Category` are absent from `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and `Product::find()` adds NO predicate for any
 * principal. `product_variants` carries its own `store_id` and is not scoped either. There is
 * therefore nothing between a forged `product_id` and another tenant's stock column except the
 * loose comparison against the stored line — a line in a vendored file this repository may not
 * edit and upstream is free to rewrite.
 *
 * ------------------------------------------------------------------------------------------------
 * NO VARIANT LIMB, AND THAT IS A MEASUREMENT RATHER THAN AN OMISSION.
 *
 * The variant lookup is keyed on BOTH ids, so a variant reached at all is a variant OF the product
 * this guard has already proven own-store. Measured both ways in
 * `AuctionReturnProductOwnershipTest`: with the caller's own `product_id` and another store's
 * `variant_id`, `where('product_id', own)->where('id', foreign)` matches no row and no stock moves;
 * with the foreign `product_id`, the variant restock lands. A `product_variants` limb could
 * therefore never disagree with the limb above it, which is a trap and not depth — the rule
 * `PaymentController::customerIdTheIntakeCannotTrust()`'s write-up records. **That write-up carries
 * no enumerated item `(d)`; this paragraph cited one until an independent review looked for it on
 * 2026-12-16, which is a dangling provenance pointer rather than a false mechanism — the claim it
 * was supporting is measured against the vendored query directly, two paragraphs up.**
 *
 * **AND THE JUSTIFICATION HAS A PREMISE THE PARAGRAPH BELOW CAN REMOVE, NAMED HERE BECAUSE NEITHER
 * PARAGRAPH SAW THE OTHER (independent review, 2026-12-16).** "A variant reached at all is a variant
 * OF the product this guard has proven own-store" needs that product row to EXIST. On the `'no row'`
 * branch it does not, so an orphaned `product_variants` row would be admitted and its foreign stock
 * reachable. The control that stops that is NOT in this guard and must not be moved into it: the
 * `product_variants.product_id` foreign key is `->onDelete('cascade')`
 * (`2024_01_01_104858_create_product_variants_table`) and `ProductController::destroy()` deletes
 * variants explicitly, so the application cannot produce the orphan. **So the no-row admission rests
 * on that cascade, not on the variant lookup's key.** A variant limb here would still false-deny a
 * genuine return, which is why the answer is this sentence rather than code.
 *
 * ------------------------------------------------------------------------------------------------
 * A NAMED PRODUCT WITH NO ROW IS ADMITTED. THAT IS THE DELIBERATE CHOICE AND IT HAS A COST.
 *
 * The shared predicate `noMatchedRowOutsideCallerStore()` carries a second, stricter limb: every
 * requested value must also be accounted for by a row the caller owns. This guard does NOT use it,
 * and asks only the row question through `readRowStore()` + `storeMatches()`:
 *
 *   - 'ok' and same store      -> admit
 *   - 'ok' and another store   -> REFUSE          (the hazard this guard exists for)
 *   - 'no row'                 -> admit           (the handler's own `if (! empty($product))`
 *                                                  skips the restock; there is no row to own)
 *   - 'unreadable table'       -> REFUSE          (fail closed; `products` is a host table, so an
 *                                                  unreadable read is a real fault, not a module
 *                                                  whose migrations have not run)
 *
 * WHAT THAT COSTS: the response distinguishes "a product of another store" (403) from "no such
 * product" (the handler's own answer), which is an existence signal over `products.id`. It is
 * accepted rather than closed because `Product` has no effective global scope ANYWHERE in this
 * application — the same sentence three paragraphs up — so that signal is already available from
 * dozens of unscoped reads, while the stricter limb would refuse a genuine return of a line whose
 * product row has since been deleted (`products` has no `SoftDeletes`). Refusing a real return to
 * suppress a signal the application hands out elsewhere is the worse trade, and it is recorded here
 * so a reviewer can disagree with it knowingly rather than discover it.
 *
 * ------------------------------------------------------------------------------------------------
 * A PRODUCT WITH A NULL `store_id` IS REFUSED, AND THAT CANNOT FALSE-DENY ON THIS ROUTE.
 *
 * `products.store_id` is `nullable()` in its migration, and `storeMatches()` fails closed when
 * EITHER side's store is empty — the rule `ProductController` already states in its own words at
 * the out-of-stock-threshold read. On a general product route that would be a live false-deny
 * question. On THIS route it is not, and the reason is measured rather than assumed: the only
 * writer of an auction order selects its product with
 * `Product::where('product_type', 'auction')->where('store_id', $setting->store_id)`, a predicate
 * a NULL `store_id` cannot satisfy, and takes the order's own `store_id` from that same row. So a
 * product that could be the subject of a legitimate auction return always carries a store, and
 * `AuctionReturnRestockLatencyTest` asserts that predicate — if it is ever removed upstream, that
 * test goes red and this paragraph stops being true in the same run.
 *
 * ------------------------------------------------------------------------------------------------
 * AN ABSENT PRODUCT ID PASSES THROUGH; A PRESENT-BUT-UNUSABLE ONE DOES NOT.
 *
 * `null` and `''` mean the request named no product, and the handler then writes nothing from it —
 * there is nothing to authorise, so the guard is silent, the same rule
 * `BundleProductMemberOwnershipGuard` applies to an empty form.
 *
 * Anything else PRESENT is decided by `usableId()`, and `0` is refused with the rest. That is the
 * corrected rule from S39-5, which this route's sibling guard shipped WITHOUT: `is_numeric()`
 * rejected `'5abc'`, the key fell through to the route segment, and MySQL then coerced `'5abc'` to
 * row 5 — the guard authorised one row while the handler mutated another, measured on MySQL 8.0.46
 * in `tests/Support/Security/bin/verify-module-order-mutation-id-coercion-on-mysql.php`. SQLite
 * does not coerce, so no test in this suite can fail for it in either direction; the strict filter
 * is what makes the guard and the handler agree about which row a value denotes.
 *
 * ------------------------------------------------------------------------------------------------
 * THE PLATFORM OPERATOR IS WAVED THROUGH, WHICH IS THE OPPOSITE OF THE BUNDLE GUARD'S CHOICE.
 *
 * `BundleProductMemberOwnershipGuard` refuses the operator because ITS handlers refuse the operator
 * two statements later, so a pass-through would buy nothing. `AuctionOrdersController::order_return`
 * checks nothing at all, and `ModuleOrderMutationGuard` — on this very uri — admits the operator
 * first, as `OrderPolicy::allow` does. Refusing here would make two guards on one route disagree
 * about one principal, which is drift. The operator holds platform access already; the limb this
 * guard adds is about a merchant acting inside a tenant.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT THIS GUARD DOES NOT CLOSE, STATED SO IT IS NOT READ AS CLOSED.
 *
 * `product_return()` is still the four-defect method S39-3 describes and this repository may not
 * edit it: the loop shape still faults on a genuine auction order, the non-variant restock is still
 * `+= null` through a shadowed `$product`, and the money tail still recomputes from the already
 * reduced total. None of that is fixed here and none of it is this guard's job.
 * `AuctionReturnRestockLatencyTest` asserts every one of those as a MEASURED latency, so the day a
 * module update revives the path this guard is the thing standing between a forged `product_id` and
 * another tenant's stock column — which is the whole reason it is written before the revival rather
 * than after.
 */
class AuctionReturnProductOwnershipGuard
{
    /*
     * THE OWNERSHIP PREDICATE IS SHARED, NOT COPIED. The trait holds the operator check, the
     * fail-closed row read, the store comparison and strict id parsing. `ModuleOrderMutationGuard`
     * and `ModuleResourceOwnershipGuard` each shipped a separately written version of this
     * comparison and two of the defects in them were found by review rather than by test; a third
     * copy would inherit whichever version was current the day it was written.
     *
     * No `DB::` call of this guard's own, deliberately: the raw read stays in the one place
     * `tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest` already ratchets.
     */
    use ComparesRowOwnership;

    /**
     * The one uri, and the request key the handler reads for the row it restocks.
     *
     * `AuctionReturnProductOwnershipTest::test_the_target_is_a_real_registered_route` asserts this
     * against the live route table with the module enabled through the production loader, so an
     * upstream rename cannot leave the guard silently inert on a live route — the vacuity
     * `ModuleResourceOwnershipGuard` exists with its own version of.
     */
    private const TARGET_URI = 'auction-order-return';

    private const PRODUCT_KEY = 'product_id';

    public function handle(Request $request, Closure $next): Response
    {
        // FIRST STATEMENTS, so this guard is inert on every other route in the application.
        $route = $request->route();

        if ($route === null || $route->uri() !== self::TARGET_URI) {
            return $next($request);
        }

        /*
         * EXPLICIT GUARD NAME, NEVER auth()->user(). `CustomAuth` logs a token's owner into
         * whichever of the three guards matches its tokenable class, and `actingAs($c, 'customers')`
         * sets the default in tests, so `auth()->user()` can return an `App\Models\Customer` — on
         * which `isAbleTo()` is a fatal and which `isPlatformOperator(?User)` would not accept.
         *
         * The anonymous limb is DEFENCE IN DEPTH and is labelled as such rather than counted: this
         * guard is registered after `ModuleOrderMutationGuard`, which refuses an anonymous caller on
         * this same uri, so no behavioural test here can isolate it. It is kept because that
         * ordering is a property of `bootstrap/app.php` and not of this file.
         */
        $user = auth('web')->user();

        if ($user === null) {
            return $this->refuse($request, 'anonymous');
        }

        // The platform operator FIRST, matching the sibling guard on this uri. See the docblock for
        // why this departs from BundleProductMemberOwnershipGuard.
        if ($this->isPlatformOperator($user)) {
            return $next($request);
        }

        /*
         * NO PERMISSION LIMB. `ModuleOrderMutationGuard` enforces `Manage Auction Product Order`
         * on this uri already, existence-conditionally through the same trait. A second copy could
         * never disagree with the first, and a check that cannot fail a test is a trap rather than
         * depth.
         */
        /*
         * THE SAME BAG THE HANDLER READS, WHICH `input()` IS NOT. The vendored handler reads
         * `$request->product_id`, i.e. `Arr::get($request->all(), ...)`, and `all()` is the input
         * bag PLUS the file bag. A multipart part named `product_id` is therefore invisible to
         * `input()` and visible to the handler — a guard/handler divergence of exactly the class
         * `PaymentController::customerIdTheIntakeCannotTrust()` and `GuardsGatewayReturn` exist
         * for, found by an independent review on 2026-12-16. It reached no cross-tenant write (an
         * `UploadedFile` names no `products` row and no `product_variants.product_id`), so this is
         * closed as a divergence and not as a hole: an uploaded file arrives as a non-scalar,
         * `usableId()` answers null, and the branch below refuses it. Reading what the handler
         * reads is the invariant worth keeping, independently of today's reachability.
         */
        $value = Arr::get($request->all(), self::PRODUCT_KEY);

        // NOTHING NAMED. The handler writes nothing from an absent key, so there is nothing to
        // authorise and the guard says nothing -- it must not replace the handler's own answer.
        if ($value === null || $value === '') {
            return $next($request);
        }

        $productId = $this->usableId($value);

        if ($productId === null) {
            /*
             * PRESENT AND UNUSABLE. See the docblock: this is S39-5's corrected rule. Falling
             * through would leave MySQL to decide which row the handler reaches.
             *
             * ONE BRANCH, NOT TWO. An earlier form of this guard refused a NON-SCALAR here and then
             * asked `usableId()`; the removal check for that limb SURVIVED, because `usableId()`
             * answers null for a non-scalar itself -- an equivalent mutant, i.e. a check that could
             * never disagree with the one after it. It was deleted rather than declared, and the
             * reason it existed is kept: `Product::find([...])` is `findMany()`, which answers a
             * COLLECTION whose rows may span tenants, and `ProductVariant::where('product_id', [...])`
             * is a SQL error. Neither is a product the caller owns, so one refusal covers both.
             */
            return $this->refuse($request, 'unusable product');
        }

        [$status, $rowStore] = $this->readRowStore('products', $productId);

        if ($status === 'unreadable table') {
            return $this->refuse($request, 'unreadable table');
        }

        if ($status === 'no row') {
            // Nothing to own, and the handler's own null guard skips the restock. Deliberate; the
            // docblock states what admitting this costs.
            return $next($request);
        }

        if (! $this->storeMatches($user, $rowStore)) {
            return $this->refuse($request, 'product outside store');
        }

        return $next($request);
    }

    /**
     * Refuse, saying WHICH question failed, in the shape this route already answers in.
     *
     * The uri is an AJAX POST whose handler returns JSON and whose sibling guard already answers a
     * JSON 403 on it, so that is what its callers can read. `$reason` is LOGGED and never returned:
     * a reason asserted without its cause is one of the measured ways a test passes for the wrong
     * reason, and a reason returned to the caller is an oracle.
     *
     * The message differs from `ModuleOrderMutationGuard`'s `Forbidden.` on purpose. Both guards
     * answer 403 on this uri, and a test that could not tell them apart would report the order
     * limb's refusal as this one's -- the same status, opposite facts.
     */
    private function refuse(Request $request, string $reason): Response
    {
        $actorId = optional(auth('web')->user())->id;

        Log::warning('auction return product ownership refused', [
            'reason' => $reason,
            'uri' => $request->route() ? $request->route()->uri() : null,
            'user_id' => $actorId,
            'current_store' => $actorId === null ? null : getCurrentStore($actorId),
        ]);

        $message = __('This product is not from this store.');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => 'error', 'message' => $message], 403);
        }

        abort(403, $message);
    }
}
