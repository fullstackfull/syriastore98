<?php

namespace App\Support\Orders;

use App\Models\Order;

/**
 * `ORD-005` / `ORD-004` — WHAT MAY BE CORRECTED ON AN ORDER THAT ALREADY EXISTS, AND WHEN.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-C:
 *
 *     ORD-004  منع تعديل منتجات وكميات الطلب بعد إنشائه.
 *              prevent editing an order's PRODUCTS and QUANTITIES after creation
 *     ORD-005  السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة.
 *              allow editing DELIVERY DATA and NOTES, within permissions and status
 *
 * THE TWO ARE ONE RULE READ FROM BOTH ENDS, and that is why one class carries both. `ORD-004` is
 * the prohibition and `ORD-005` is its stated exception, so a door built for `ORD-005` that can
 * reach a line, a quantity or a price has not implemented `ORD-005` — it has repealed `ORD-004`.
 * `EX-006` is the owner's exclusion that goes with it: correcting what was BOUGHT is a cancellation
 * plus a linked replacement order (`ORD-006`, `App\Services\OrderReplacement`), never an edit.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED BEFORE THIS EXISTED
 * -------------------------------------------------------------------------------------------------
 *
 * Every write to `orders.delivery_comment` in `app/` was at ORDER CREATION — a payment-gateway
 * callback, fifteen of them, each `!empty($requests_data['delivery_comment']) ? ... : ''` — with
 * exactly two exceptions: `Api\DashboardController::updateStatus()`, which the admin Flutter app
 * drives, and `Api\DeliverySyriaOrderController`, which is the courier's. Every write to
 * `delivery_date` was `now()` at a status transition. **So on the merchant WEB panel there was no
 * way to correct a delivery instruction or a delivery date at all** — not a gated way, not a
 * clumsy way: none. A mistyped instruction stayed mistyped for the life of the order, and the
 * merchant's only recourse was to cancel and re-create, which is `ORD-006`'s heavy instrument
 * applied to a typo.
 *
 * `ORD-004` is also already enforced, and enforced well, which is what made this safe to add:
 * `Ord004Ord005OrderEditContractTest` asserts that `OrderController::edit`/`update` do not exist,
 * that `Route::resource('order', …)->except(['edit', 'update'])` keeps excluding both verbs, and
 * that no writer rewrites a stored line's product or variant identity. **This door is deliberately
 * NOT on `OrderController`**: putting it there would have to reopen that resource or add the very
 * method name the ratchet forbids, and the ratchet is right. A separate controller named for its
 * one job also makes the narrowness readable from the route list.
 *
 * -------------------------------------------------------------------------------------------------
 * «ضمن الصلاحيات والحالة» — PERMISSIONS **AND** STATUS, AND THEY ARE DIFFERENT QUESTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * The PERMISSION clause is {@see \App\Policies\OrderPolicy::editDeliveryData()}: operator first,
 * then `Manage Order`, then same-store — `OrderPolicy::allow()`'s established ordering, which
 * exists because `isAbleTo()` alone refuses the platform operator.
 *
 * The STATUS clause is {@see refusalFor()} and is NOT the same thing as "may this order's status
 * change". `FulfilmentStateMachine` answers transitions; this answers whether the delivery
 * instructions still describe something that has not happened yet. A delivered order's
 * instructions are a historical record of how it was delivered, and a cancelled or returned
 * order's are a record of an order that is over. Editing either is not a correction, it is a
 * rewrite of history — which is the same principle as the standing rule against retrospective
 * financial adjustment, applied to delivery data.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIELD SET IS A WHITELIST, AND THAT IS THE `ORD-004` ENFORCEMENT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see EDITABLE} is the complete set. The handler assigns from it and from nothing else, so no
 * request key outside it can reach the row even if the validator were loosened — enforcement by
 * construction rather than by a blacklist, which is the safe-set rule this project learned the
 * hard way: a list of forbidden keys is always short by the one nobody thought of.
 *
 * `Ord005DeliveryDataEditTest::test_the_editable_set_is_exactly_the_delivery_note_fields_and_its_rules_agree()`
 * pins the set as an EXACT two-element list and excludes `delivery_date` by name with its reason,
 * so ANY later addition to `EDITABLE` fails rather than shipping -- a money, line, stock, status
 * or identity column included. `Ord005DeliveryDataEditTest::test_a_post_naming_a_forbidden_column_changes_nothing_but_the_whitelist()`
 * drives the other direction through the real door.
 *
 * (CITATION CORRECTED 2026-12-05. This named a test that does not exist, and the sentence beside
 * it described a census against the order table's columns rather than the exact-set assertion that
 * was actually written -- which is why `CitedTestMethodsExistTest` makes re-reading the SENTENCE
 * part of the fix: a citation that names nothing sends a reader away believing the claim is
 * unproven, and the claim here was not merely unproven but mis-described.)
 */
final class DeliveryDataEdit
{
    /**
     * THE COMPLETE SET OF COLUMNS THIS DOOR MAY WRITE.
     *
     *   `delivery_comment`  the delivery instruction the shopper or the merchant gave. This is
     *                       also what `Api\DashboardController::updateStatus()` edits as "the
     *                       order note", so the two surfaces write the same column and the web
     *                       panel is no longer the one that cannot.
     *   `additional_note`   the merchant's own free note, rendered on the order detail screen.
     *
     * Nothing else. No `product_json`, no `qty`, no price column, no `delivered_status`, no
     * `payment_status`, no `store_id`, no `customer_id`, no `delivery_id` — re-pointing that last
     * one at another row is how a quote came to be priced from any customer's address
     * (`GAP-243`/`GAP-235`), and an address CORRECTION is a change to the address, not a change of
     * which address the order points at.
     *
     * -------------------------------------------------------------------------------------------
     * `delivery_date` IS NOT HERE, AND MEASUREMENT IS WHY. IT IS A RECORD, NOT A PLAN.
     * -------------------------------------------------------------------------------------------
     *
     * The first version of this set contained it, described as "the intended delivery date". It is
     * not that column. Two measurements, in this order:
     *
     *   (a) EVERY writer stamps it with `now()` at a status transition — `Order.php`'s own
     *       `delivered` branch, `OrderController`, `Api\DashboardController` and
     *       `Api\DeliverySyriaOrderController`. Not one writer ever stores a future date.
     *   (b) `Order::getDeliveryDateAttribute()` RETURNS NULL UNLESS `delivered_status == '1'`.
     *       So the attribute is *"the date this order was delivered"*, and for an order that has
     *       not been delivered the model answers `null` however the column reads. Measured: a row
     *       whose column held `'2027-03-04'` answered `null` through the model.
     *
     * So writing it on an in-flight order would store a delivered-on date for a delivery that has
     * not happened — the fabrication this project forbids — and (b) would then HIDE the value, so
     * a merchant would type a date, see the field come back empty, and type it again. The test
     * caught exactly that: the raw column held the date and the screen did not show it.
     *
     * **THERE IS NO "REQUESTED DELIVERY DATE" COLUMN ON `orders` AT ALL.** `create_orders_table`
     * declares `delivery_date`, `confirmed_date`, `picked_date`, `shipped_date`, `return_date` and
     * `cancel_date` — six records of things that happened, and no plan. So the date half of
     * `ORD-005`'s «بيانات التوصيل» needs a new column, which is a persistent schema change and
     * therefore the owner's to authorise, not engineering's to execute. It is reported as such
     * rather than approximated with a column that means something else.
     *
     * @var list<string>
     */
    public const EDITABLE = ['delivery_comment', 'additional_note'];

    /** The refusal shown when the order is finished. A translated key. */
    public const MESSAGE_SETTLED = 'This order is closed, so its delivery details can no longer be changed.';

    /** The refusal shown once the goods have arrived. A translated key. */
    public const MESSAGE_DELIVERED = 'This order has been delivered, so its delivery details are now a record of what happened.';

    /**
     * WHY THE DELIVERY DATA OF THIS ORDER MAY NOT BE CHANGED, or null when it may.
     *
     * Takes the RAW column value, like every other predicate in this namespace: the column holds
     * nine values, `Api\ApiController` writes the literal `-` into it, and a `(int)` cast at the
     * door would turn both `null` and `'-'` into `0` and answer for Pending. `stateOf()` is the
     * one place that mapping lives.
     *
     * AN UNRECOGNISED VALUE IS PERMITTED, deliberately and consistently with
     * `FulfilmentStateMachine::refusalForLeaving()`: shipped code creates rows this machine cannot
     * name, and stranding a merchant's own order because its status word is unrecognised would be
     * a new defect in place of a fix. The three states that ARE refused are refused by name.
     */
    public static function refusalFor($rawDeliveredStatus): ?string
    {
        $state = FulfilmentStateMachine::stateOf($rawDeliveredStatus);

        if ($state === null) {
            return null;
        }

        if (in_array($state, FulfilmentStateMachine::TERMINAL, true)) {
            return (string) __(self::MESSAGE_SETTLED);
        }

        return $state === FulfilmentStateMachine::STATE_DELIVERED
            ? (string) __(self::MESSAGE_DELIVERED)
            : null;
    }

    /** The inverse, for a view deciding whether to render the form at all. */
    public static function permits($rawDeliveredStatus): bool
    {
        return self::refusalFor($rawDeliveredStatus) === null;
    }

    /**
     * THE VALIDATION RULES FOR THE WHITELISTED FIELDS, keyed by field.
     *
     * Here rather than in the controller so the rule set and {@see EDITABLE} cannot drift: the
     * test asserts the two have identical keys, which is the failure a reader would never see —
     * a field added to one and not the other is either unvalidated or unwritable, and both read
     * as working code.
     *
     * `nullable` throughout: clearing an instruction is a legitimate correction, and the columns
     * are all nullable in `create_orders_table`. The `delivery_comment` ceiling matches
     * `OrderNoteController::store()`'s `max:5000` rather than inventing a second number;
     * `additional_note` is a `string` column, so 255.
     *
     * @return array<string, string>
     */
    public static function rules(): array
    {
        return [
            'delivery_comment' => 'nullable|string|max:5000',
            'additional_note' => 'nullable|string|max:255',
        ];
    }

    /**
     * THE VALUES TO WRITE, taken from the whitelist and never from the request's key set.
     *
     * A field the caller did not send is LEFT ALONE rather than cleared, so a form that posts one
     * field does not blank the other two; a field sent empty is cleared, because clearing is a
     * correction. `has()` and not `filled()` for exactly that distinction.
     *
     * @param  array<string, mixed>  $input  the validated input
     * @return array<string, mixed>
     */
    public static function changesFrom(array $input): array
    {
        $changes = [];

        foreach (self::EDITABLE as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $changes[$field] = is_string($value) ? trim($value) : $value;

                if ($changes[$field] === '') {
                    $changes[$field] = null;
                }
            }
        }

        return $changes;
    }

    /**
     * Apply the changes to the order and save. Returns the fields that really moved.
     *
     * THROUGH ELOQUENT, not a builder write: most models here are `Cachable`, and `Order` is one,
     * so a `DB::table('orders')->update()` would leave every later Eloquent read in the request —
     * route-model binding included — serving the pre-write row. See `CLAUDE.md`'s model-caching
     * paragraph; this is the shape that produced three measured false readings.
     *
     * @param  array<string, mixed>  $changes
     * @return list<string>
     */
    public static function apply(Order $order, array $changes): array
    {
        $moved = [];

        foreach (self::EDITABLE as $field) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            /*
             * COMPARED THROUGH THE RAW ATTRIBUTE, not through the accessor.
             *
             * `Order` defines accessors that do not return the stored value — `delivery_date`
             * answers null unless the order is delivered, and `product_order_id` prefixes a `#`.
             * Neither of the two fields in `EDITABLE` has one today, and reading `getAttributes()`
             * means a future accessor on one of them cannot make an unchanged submission look like
             * a change (an audit note nobody caused) or a real change look like none.
             */
            $before = $order->getAttributes()[$field] ?? null;
            $beforeKey = $before === null ? null : (string) $before;
            $afterKey = $changes[$field] === null ? null : (string) $changes[$field];

            if ($beforeKey === $afterKey) {
                continue;
            }

            $order->{$field} = $changes[$field];
            $moved[] = $field;
        }

        if ($moved !== []) {
            $order->save();
        }

        return $moved;
    }
}
