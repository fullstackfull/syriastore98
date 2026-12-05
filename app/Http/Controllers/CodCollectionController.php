<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * THE COLLECTION-RECORDING SURFACE. `J57`.
 * =================================================================================================
 *
 * OWNER RULING `J57`: *"Complete the approved collection and settlement workflow rather than
 * declaring the functionality complete through a disabled door alone."* The owner refused the
 * engineering recommendation to leave COD settlement unavailable and say so at the door.
 *
 * A requirement with no way to satisfy it is the locked door the ruling refuses, so this is the
 * other end of {@see \App\Services\CodSettlementRule}: the one place a merchant records that cash
 * was collected, in the shape the owner's decision of 2026-10-24 defines.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS DOOR DOES *NOT* DECIDE
 * -------------------------------------------------------------------------------------------------
 * Every rule about what makes an event verifiable lives in {@see CodCollectionService::refusalFor()}
 * and is the owner's 2026-10-24 wording. This handler authorises, finds the order and reports; it
 * invents no field, no vocabulary and no threshold. The one thing it adds is the *reason* reaching
 * the merchant, because `record()` answered a bare `false` for five different refusals.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ORDER COMES FROM THE PRINCIPAL'S TENANT AND NOT FROM REQUEST INPUT
 * -------------------------------------------------------------------------------------------------
 * `Order` is **not** in `config/tenancy.php`'s `scoped_models`, so `Order::find()` reaches every
 * tenant's orders and the global scope is no part of this check — and `null_tenant => 'open'` means
 * it would add no predicate anyway. `OrderPolicy::recordCashCollection()` is the check, and it is
 * operator-first (`isAbleTo()` alone refuses the platform operator) and compares the order's
 * `store_id` against `getCurrentStore()`, i.e. against the authenticated principal's own store —
 * **never against a `store_id` the caller also supplies**, which would only compare the caller's
 * two values with each other. Four separate defects in this codebase came from that shape.
 *
 * A posted `store_id` is therefore accepted by the request and *ignored*: the write takes the
 * store from `$order->store_id`, which the policy has already vouched for.
 * `CodSettlementWorkflowTest::test_a_merchant_cannot_record_a_collection_against_another_stores_order`
 * posts one and asserts the refusal.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `findOrFail` AND NOT `find`, AND THE CLAIM THAT USED TO FOLLOW IT WAS FALSE
 * -------------------------------------------------------------------------------------------------
 * The sibling door `OrderController::order_payment_status()` uses it for the stated reason that a
 * bad id should be a 404 rather than a null dereference 500.
 *
 * **THIS PARAGRAPH USED TO END "and the same answer for a NON-EXISTENT order and for ANOTHER
 * STORE's order is what stops this endpoint being an existence oracle over every store's order
 * ids". THAT WAS CONTRADICTED BY THE VALIDATOR TWELVE LINES BELOW IT.** `'order_id' => ['required',
 * 'integer', 'exists:orders,id']` is a raw rule with no tenant predicate, so it answers FIRST and
 * the three answers are different: a non-existent id gets **422** from the validator before
 * `findOrFail` is reached, another store's gets **403** from `authorize()`, and the caller's own
 * gets **200**. So this endpoint IS an existence oracle over `orders.id`, and `findOrFail` is not
 * what prevents it -- it never had the chance to.
 *
 * THE BEHAVIOUR IS LEFT AS IT IS AND THE SENTENCE IS CORRECTED, which is a judgement and is
 * recorded as one. What leaks is the existence of a sequential integer: no contents, no customer,
 * no money, no name. `exists:` is also what gives a merchant who mistypes an id a 422 naming the
 * field rather than a bare 404 page. And the sibling `order_payment_status` has the identical
 * shape, so collapsing the two answers HERE alone would be a local inconsistency dressed as a fix
 * -- while collapsing them everywhere is a product decision about a whole family of doors.
 * `CodSettlementWorkflowTest::test_the_order_id_validator_distinguishes_a_missing_order_from_a_foreign_one`
 * MEASURES all three answers, so this corrected sentence cannot rot the way the old one did, and
 * whoever collapses them has to invert that case and name the decision.
 *
 * @see \App\Services\CodCollectionService  the four approved fields and their rules
 * @see \App\Services\CodSettlementRule     what a recorded event then permits
 * @see \App\Policies\OrderPolicy::recordCashCollection()
 */
class CodCollectionController extends Controller
{
    public function store(Request $request, CodCollectionService $collections): JsonResponse
    {
        /*
         * `$id` IS TAKEN FROM THE BODY BECAUSE THIS ROUTE HAS NO `{id}` SEGMENT, which is the
         * sibling's shape too (`order-payment-status`). It is read ONCE, into a local, and that
         * same local is what the policy is asked about and what the write uses — so there is no
         * second read of `$request->order_id` that could answer differently. `Request::__get` reads
         * `all()` before route parameters, and a guard that authorises one row while the handler
         * mutates another is not a guard.
         */
        /*
         * SHAPE ONLY. EVERY RULE ABOUT THE EVENT IS THE SERVICE'S, AND THAT IS NOT A STYLE CHOICE.
         *
         * A first version of this validator carried `Rule::in(COLLECTOR_TYPES)`, `min:1`, `numeric`
         * and `date` -- a SECOND COPY of the owner's 2026-10-24 rules, sitting in front of
         * `CodCollectionService::refusalFor()`, which is the first copy. Two consequences, both
         * measured by driving it:
         *
         *   1. The merchant got "The selected collector type is invalid" instead of the service's
         *      sentence naming the field and the permitted set, so a refusal could not be told from
         *      its neighbour -- and a mutant that changes WHICH rule refuses rather than whether is
         *      invisible to a test that reads only the status.
         *   2. The two copies can disagree. `SettledOrderRule` exists because exactly that happened
         *      to the settled-order predicate, and `J20` had to collapse it.
         *
         * So what stays here is what a validator can say that the service cannot: `order_id` drives
         * the LOOKUP and must exist before anything is authorised, and `present`/`string` keep a
         * posted array out of a `(string)` cast. `collector_id` and `amount` take no `string` rule
         * because the service judges them with `filter_var(..., FILTER_VALIDATE_INT)` and
         * `is_numeric()`, both of which answer false for an array rather than warning.
         *
         * **THAT LAST SENTENCE WAS TRUE OF THE RULE AND FALSE OF THIS HANDLER UNTIL 2026-12-02**,
         * and it named the array shape specifically, which is what made it convincing: the event
         * built below cast `collector_id` with `(int)` before the service ever saw it, so
         * `collector_id[]=99` arrived as the integer 1 and `7abc` as 7. The cast is gone -- see the
         * note at the `collector_id` line itself -- and `amount` on the adjacent line never had
         * one, which is why only ONE of the two was exposed. A docblock asserting a protection is
         * not the protection.
         *
         * `nullable` IS LOAD-BEARING AND WAS FOUND BY A RED TEST, not reasoned to. The framework's
         * `ConvertEmptyStringsToNull` middleware turns a posted `''` into `null`, so `present` plus
         * `string` answered 422 "The collected at must be a string" for an EMPTY evidence or time
         * field -- a shape refusal standing in front of the service's named one, which is the very
         * duplication this block removes. With `nullable` the null reaches the service, whose
         * `is_scalar()`/`trim()` checks name the field.
         */
        $validated = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'collector_type' => ['present', 'nullable', 'string'],
            'collector_id' => ['present'],
            'amount' => ['present'],
            'collected_at' => ['present', 'nullable', 'string'],
            /*
             * `max:16000` AND NOT `max:65535`, BECAUSE LARAVEL'S `max` COUNTS CHARACTERS AND THE
             * COLUMN COUNTS BYTES.
             *
             * `Validator::validateMax()` on a string is `Str::length()`, i.e. CHARACTERS. The
             * draft's `evidence` column is a `text`, i.e. **65,535 BYTES**. Arabic is this
             * product's primary language at ~2 bytes per character, so `max:65535` admitted up to
             * 131,070 bytes of Arabic evidence against a 65,535-byte column -- and production's
             * `strict => false` connection TRUNCATES that silently rather than refusing it, so the
             * stored evidence would be a prefix of what the merchant typed with nothing saying so.
             *
             * 16,000 CHARACTERS CANNOT EXCEED THE COLUMN EVEN AT utf8mb4'S WORST CASE of 4 bytes
             * per character (16,000 x 4 = 64,000 < 65,535). The alternative -- widening the draft's
             * column to `mediumText` -- was rejected: the draft is the owner's to promote and its
             * shape was reconciled on 2026-10-24, so changing a column type to accommodate a
             * validator is the larger and less reversible of the two edits. A limit that no
             * realistic receipt reference approaches costs nothing; a silently truncated evidence
             * record costs the thing this table exists to hold.
             *
             * THIS IS A SHAPE RULE AND NOT A SECOND COPY OF A SERVICE RULE -- it bounds what a
             * `text` column can physically carry, which the service has no way to know and which
             * the block above deliberately leaves to a validator.
             */
            'evidence' => ['present', 'nullable', 'string', 'max:16000'],
        ]);

        $order = Order::findOrFail((int) $validated['order_id']);

        $this->authorize('recordCashCollection', $order);

        /*
         * THE OPERATOR CONDITION FIRST, AND IT IS REPORTED RATHER THAN SWALLOWED.
         *
         * While `cod_collection_events` has no table — decision D-15 gates every production
         * migration on verified backups and a restoration rehearsal, and promoting the draft is a
         * persistent migration on a money path — there is nowhere to write. Answering "your event
         * is invalid" would be a lie, and answering success would be worse. The sentence names
         * GATE F so a merchant and an operator both read it as the one remaining owner act rather
         * than as a bug, and `CodSettlementWorkflowTest` asserts that it does.
         */
        if (! $collections->isAvailable()) {
            Log::warning('COD collection recording attempted while the mechanism is unavailable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
                /*
                 * NAMES THE ACT THAT IS ACTUALLY OUTSTANDING. It read "is still a draft under
                 * _gate_f_pending/" until `P04-COD-01` promoted the migration on 2026-12-04, so
                 * an operator hitting this during an incident was being sent to a now-superseded
                 * draft file. What is outstanding here is RUNNING the migration, which the owner
                 * has not authorised against production.
                 */
                'gate' => 'the cod_collection_events migration has not been run in this environment'
                    . ' -- database/migrations/2026_12_04_000100_create_cod_collection_events_table.php',
            ]);

            return response()->json([
                'status' => false,
                'message' => __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE),
            ]);
        }

        $event = [
            'collector_type' => $validated['collector_type'],
            /*
             * UNCAST, AND THE `(int)` THAT STOOD HERE WAS THE WHOLE OF A FINDING.
             *
             * `collector_id` is validated only `['present']` -- on purpose, so the SERVICE names
             * the field in its refusal rather than a validator saying "the selected collector id is
             * invalid". The service's rule is strict: `filter_var(..., FILTER_VALIDATE_INT)`, which
             * answers `false` for an array and for trailing garbage. A `(int)` cast HERE defeated it
             * before it ran: `(int) ['99']` is **1**, so `collector_id[]=99` recorded collector id
             * 1; `(int) '7abc'` is **7**, so a typo recorded collector 7. Both ACCEPTED, with a
             * false id written into the collector-liability trail the owner's 2026-10-24 decision
             * asks to preserve.
             *
             * `amount` BELOW WAS ALREADY RIGHT, which is what made this one character wide and easy
             * to miss: `is_numeric([])` is false, so the unprocessed value reaches the service and
             * is refused by name. The two lines now agree, and `CodCollectionService::record()`
             * still does its own `(int)` at the insert, where the value has been judged.
             *
             * `CodSettlementWorkflowTest::test_a_posted_collector_id_is_judged_and_not_coerced`
             * drives all three shapes through this door, with a control; the service-level rule has
             * its own test and passes either way, which is why only a door-level case could find
             * this.
             */
            'collector_id' => $validated['collector_id'],
            'amount' => $validated['amount'],
            'collected_at' => $validated['collected_at'],
            'evidence' => $validated['evidence'],
            /*
             * SEPARATE FROM `collector_id` ON PURPOSE, and taken from the session rather than the
             * request. The person who types an event in is often not the person who took the money,
             * and the owner's decision asks for the collector-liability trail to be kept; a
             * caller-supplied `recorded_by` would let a merchant attribute their own entry to
             * somebody else.
             */
            'recorded_by' => auth()->id(),
            /*
             * `J270`, OWNER RULING 2026-12-03: WHICH KIND of principal that id belongs to, and it
             * is a LITERAL here rather than anything derived from the request.
             *
             * This door is inside `routes/web.php`'s `auth` group, so its principal is always a
             * `users` row -- a merchant, their staff, or the platform operator. Writing the literal
             * is what makes `CodSettlementRule::collectorAuthorityRefusal()` able to tell this
             * door's events from the courier surface's, and the two id spaces COLLIDE, so nothing
             * downstream could have worked it out: see `CodCollectionService::RECORDER_TYPES`.
             *
             * A CALLER-SUPPLIED VALUE HERE WOULD BE THE WHOLE DEFECT. `collector_type` being
             * caller-chosen is what `J410` reported and what this ruling answers; letting the
             * recorder KIND be caller-chosen too would hand it straight back, because a merchant
             * posting `recorded_by_type=deliveryboy` would then self-attest a courier
             * confirmation. It is not in `$validated` and must never be.
             */
            'recorded_by_type' => 'user',
        ];

        $refusal = $collections->refusalFor($order, $event);

        if ($refusal !== null) {
            return response()->json([
                'status' => false,
                'message' => $refusal,
            ]);
        }

        if (! $collections->record($order, $event)) {
            /*
             * `record()` re-asks `refusalFor()` and the availability question, both of which have
             * already answered here, so reaching this is a write that failed for a reason neither
             * of them names -- a unique-index collision on `order_id` being the designed one, since
             * the draft schema permits exactly one event per order and partial collection is a
             * concept this product does not have.
             */
            Log::warning('COD collection could not be written although the event was verifiable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
            ]);

            /*
             * THE MESSAGE IS CHOSEN BY A READ, NOT ASSUMED. This said "already has a recorded cash
             * collection" for EVERY failed write until 2026-12-05; see
             * `CodCollectionService::writeFailureMessage()` for the cross-store case where that is
             * false, and `CodCollectionApiDoorTest` for both directions.
             */
            return response()->json([
                'status' => false,
                'message' => __($collections->writeFailureMessage($order)),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => __('The cash collection has been recorded.'),
        ]);
    }
}
