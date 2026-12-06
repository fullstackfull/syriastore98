<?php

namespace App\Support\Loyalty;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-006` — «عكس المكافآت عند الإلغاء والاسترداد». REWARD POINTS GO BACK WHEN THE ORDER DOES NOT.
 * =================================================================================================
 *
 * `MKT-006` says *reverse rewards on cancellation and refund*. Its REFERRAL half shipped
 * ({@see \App\Support\Referrals\ReferralRewards::reverseFor()}); this is the REWARD-POINT half, the
 * last limb of the requirement, and until now a shopper kept the points for an order that was
 * cancelled or refunded and could spend them on the next one.
 *
 * -------------------------------------------------------------------------------------------------
 * `D-L-MKT-006-1` — OPTION A OF FOUR, AND WHY NOT ONE OF THE OTHER THREE
 * -------------------------------------------------------------------------------------------------
 *
 * `PHASE-05-MKT-006-REWARD-REVERSAL.md` §3d put four options on the table. **A** — a first-party
 * reversal on the existing cancellation and refund paths — is taken. **B** (treat it as a vendor
 * defect) and **D** (accept and document) both leave an approved requirement permanently unbuilt
 * and the leak running; **C** (disable the module) stops new leakage by removing a feature
 * merchants use, and leaves every point already awarded against a cancelled order spendable. A is
 * the only one that delivers the requirement.
 *
 * §3d named two conditions for A and both are met here: the **floor behaviour** is decided below,
 * and the reversal is **idempotent**, which matters because five triggers can fire for one order
 * and `P4-F124` records how often a reversal path is replayed in this codebase.
 *
 * **Historical balances are NOT touched**, exactly as that document reserves: points already
 * awarded against orders cancelled BEFORE this code existed stay where they are. Recomputing them
 * is an irreversible change to live customer balances.
 *
 * -------------------------------------------------------------------------------------------------
 * `D-L-MKT-006-2` — THE FLOOR: CLAMPED AT ZERO, AND THE SHORTFALL IS A RECORD RATHER THAN SILENCE
 * -------------------------------------------------------------------------------------------------
 *
 * A shopper who has already SPENT the points cannot have them taken back. §3d states the dilemma
 * exactly: *"a customer who already spent the points goes negative unless the debit is clamped, and
 * clamping silently forgives the leak"*. Both halves are answered rather than one:
 *
 *   * **Clamped.** No balance is driven below zero. A negative balance is money the shopper does
 *     not owe in points, it is not a figure any screen here is built to show, and
 *     `RewardPointDiscount`'s own gates would then price from it.
 *   * **Not silent.** What could not be recovered is written as a {@see self::SHORTFALL} audit row
 *     carrying the awarded, recovered and forgiven figures. So the leak is a number a merchant can
 *     total rather than an absence — which is the whole of the objection to clamping.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AMOUNT IS ARITHMETIC OVER A RECORD. NO POLICY, NO INVENTED FIGURE
 * -------------------------------------------------------------------------------------------------
 *
 * The points to take back are read from `reward_club_points`, which is where the vendored listener
 * `AddRewardClubPointLis` writes what it awarded for that order (`points`, keyed by
 * `(store_id, order_id)`). Recomputing `product_price * order_points / order_point_price` here
 * would be a second copy of the module's arithmetic and would drift the first time upstream changed
 * a rounding — and that expression carries two known defects of its own (a `*` / `??` precedence
 * bug and a division by zero, `PHASE-05-MKT-006-REWARD-REVERSAL.md` §3c) which this class must not
 * reproduce. So: the reversal is the recorded award, and nothing else.
 *
 * **THE WHOLE AWARD, FOR ANY OF THE FOUR CAUSES — including a refund that was partial.** A
 * proportional rule would need the refunded share of the award basis, and `order_refunds` carries
 * an amount in the ORDER's currency against an award computed from `product_price`, with no
 * recorded link between the two. Deriving a proportion from those would be inventing the policy,
 * which `MKT-006` does not ask for. It is also what the shipped referral half already does for
 * `refunded`, so the two limbs of one requirement answer the same way.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE WRITER OF THE LEDGER, AND IT IS NOT THIS CLASS
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Observers\CustomerLoyaltyPointObserver} is the chokepoint: every save that moves
 * `customers.total_club_point` becomes exactly one `loyalty_point_transactions` row, carrying the
 * before and after that writer actually saw. So this class writes the BALANCE through the model and
 * lets that observer log it. Writing its own ledger row beside the observer's would double-count
 * the movement in the one table a reconciliation sums.
 *
 * That is also why the balance is written through Eloquent rather than with `DB::table()`:
 * CLAUDE.md records three measured false readings where a raw write left every later Eloquent read
 * — route-model binding included — serving the pre-write row, and `Customer` is `Cachable`. A
 * raw write would also fire no observer and so produce no ledger row at all.
 *
 * The CAUSE reaches that row through {@see LoyaltyAttribution}, the note the observer already
 * reads: the order id and a reason, left immediately before the save. Without it the row would say
 * a balance fell and not why.
 *
 * -------------------------------------------------------------------------------------------------
 * SUBSTRATE, AND A STORE WITHOUT THE MODULE
 * -------------------------------------------------------------------------------------------------
 *
 * `reward_club_points` and `customers.total_club_point` are both declared by vendored migrations
 * (`GAP-191`: host migrations NONE), so neither is in this application's schema. {@see
 * self::available()} asks the SCHEMA and never `module_is_active()`, which CLAUDE.md records as
 * resolving its principal from `Auth::check()` and therefore answering false from a console path or
 * an observer with nobody signed in. With no substrate this class writes nothing and throws
 * nothing, so a store without the module behaves exactly as it does today.
 *
 * -------------------------------------------------------------------------------------------------
 * IT CANNOT FAIL THE REQUEST THAT TRIGGERS IT
 * -------------------------------------------------------------------------------------------------
 *
 * Both public entry points catch and report. A cancellation, a return approval and a settled refund
 * are already committed by the time they run; CLAUDE.md records a post-commit insert throwing on a
 * payment path and leaving a half-written order at HTTP 500. A reversal that fails must leave a
 * report, not a 500.
 *
 * @see \Tests\Feature\Loyalty\RewardPointReversalTest
 */
final class RewardPointReversal
{
    /** `audit_logs.action` for a completed reversal. Also this class's idempotence predicate. */
    public const REVERSED = 'loyalty.points.reversed';

    /** `audit_logs.action` for points that were awarded, are owed back, and could not be taken. */
    public const SHORTFALL = 'loyalty.points.shortfall';

    /** `loyalty_point_transactions.reason`'s prefix, and the note's source. */
    public const SOURCE = 'reward-point-reversal';

    /**
     * Is the substrate this reversal needs installed? See the class docblock on why the SCHEMA.
     *
     * BOTH halves are required and for different reasons: without `reward_club_points` there is no
     * record of what was awarded, so any figure would be invented; without the balance column there
     * is nothing to debit. Asked per call rather than memoised, the reasoning
     * {@see LoyaltyBalance::available()} gives — a migration can run between two tests in one
     * process.
     */
    public static function available(): bool
    {
        return Schema::hasTable('reward_club_points') && LoyaltyBalance::available();
    }

    /**
     * Reverse the reward points granted for one order. Returns the points actually taken back.
     *
     * Never throws; see the class docblock. The return value is for the tests and for a caller that
     * wants to report, not for control flow.
     */
    public static function reverseFor($order, string $reason): float
    {
        try {
            return self::reverse($order, $reason);
        } catch (\Throwable $e) {
            report($e);

            return 0.0;
        }
    }

    /**
     * The same, for a caller that holds an order id rather than the model.
     *
     * `OrderRefundObserver` is one: an `order_refunds` row names its order by a bare integer. The
     * `$storeId` a caller knows is COMPARED and never trusted — `order_refunds.order_id` has no
     * foreign key and that observer resolves no tenant, so a refund row filed under one store
     * naming another store's order must debit nobody. A caller that asserts no store asserts
     * nothing and is not refused for it, which is the documented degradation path for the
     * `nullable()` `order_refunds.store_id`.
     */
    public static function reverseForOrderId(int $orderId, string $reason, ?int $storeId = null): float
    {
        try {
            return self::reverse((object) array_filter(
                ['id' => $orderId, 'store_id' => $storeId],
                static fn ($value): bool => $value !== null
            ), $reason);
        } catch (\Throwable $e) {
            report($e);

            return 0.0;
        }
    }

    private static function reverse($order, string $reason): float
    {
        if (! self::available()) {
            return 0.0;
        }

        $orderId = (int) ($order->id ?? 0);

        if ($orderId <= 0) {
            return 0.0;
        }

        /*
         * THE STORE COMES FROM THE STORED ROW, NOT FROM THE OBJECT PASSED IN, and a claim that
         * DISAGREES with the row is refused outright. `ReferralRewards::reverse()`'s own docblock
         * carries the full argument and the review that produced it: the re-read alone only forces
         * the pair to be self-consistent, so a caller handing in another tenant's order id would
         * otherwise get a successful foreign debit rather than a refusal. This method debits a
         * person's points, so the same rule applies — derive the predicate from the record, never
         * from the input, even when today's only callers pass the real model.
         */
        $storeId = (int) (DB::table('orders')->where('id', $orderId)->value('store_id') ?? 0);

        if ($storeId <= 0) {
            return 0.0;
        }

        $claimedStoreId = (int) ($order->store_id ?? 0);

        if ($claimedStoreId !== 0 && $claimedStoreId !== $storeId) {
            return 0.0;
        }

        /*
         * Already reversed? The audit trail is the record, and the predicate is narrowed by
         * `store_id` as well as by subject: `AuditLog` is in no global scope, so a read keyed on
         * `subject_id` alone would trust that no other tenant's row carries this order's id — true
         * today and not a property this class controls. `self::REVERSED` is declared only here, so
         * no historical row of this action exists to be missed by the store predicate.
         *
         * A MISS HERE DEBITS A SHOPPER TWICE. A cancellation followed by a refund of the same order
         * fires two of this product's triggers, and that sequence is real rather than theoretical —
         * the referral half has a test named for it.
         */
        $reversed = AuditLog::query()
            ->where('action', self::REVERSED)
            ->where('store_id', $storeId)
            ->where('subject_type', Order::class)
            ->where('subject_id', $orderId)
            ->exists();

        if ($reversed) {
            return 0.0;
        }

        /*
         * WHAT WAS AWARDED, PER CUSTOMER, read off the vendored log.
         *
         * Grouped by customer rather than summed flat. One order has one customer in this product,
         * so the groups are almost always one — but `reward_club_points.customer_id` is a plain
         * column with no foreign key and the sum of a mixed set would be debited from whichever
         * customer happened to be first, which is a cross-customer debit arising from a data oddity
         * rather than from an attack. Grouping costs two lines and cannot do that.
         */
        $awarded = [];

        foreach (
            DB::table('reward_club_points')
                ->where('store_id', $storeId)
                ->where('order_id', $orderId)
                ->get(['customer_id', 'points']) as $row
        ) {
            $customerId = (int) ($row->customer_id ?? 0);

            if ($customerId <= 0) {
                continue;
            }

            $awarded[$customerId] = ($awarded[$customerId] ?? 0.0) + (float) ($row->points ?? 0);
        }

        $totalRecovered = 0.0;
        $details = [];

        foreach ($awarded as $customerId => $points) {
            $points = round($points, 2);

            if ($points < LoyaltyLedger::EPSILON) {
                /*
                 * Nothing was awarded that anyone can act on. A zero or negative award row is not a
                 * reversal and `LoyaltyLedger::record()` refuses a zero movement anyway.
                 */
                continue;
            }

            $recovered = self::debit($storeId, $customerId, $points, $orderId, $reason, $details);
            $totalRecovered += $recovered;
        }

        if ($details === []) {
            /*
             * No award this method could act on, so NO trail row — and therefore no idempotence
             * marker either. That is deliberate: a later trigger for the same order must be free to
             * find an award that this one could not see, rather than be refused by a marker left
             * for a reversal that reversed nothing.
             */
            return 0.0;
        }

        self::trail(self::REVERSED, $orderId, [
            'store_id' => $storeId,
            'reason' => $reason,
            'awarded' => round(array_sum($awarded), 2),
            'recovered' => round($totalRecovered, 2),
            'customers' => $details,
        ]);

        return round($totalRecovered, 2);
    }

    /**
     * Take the points off one customer's balance, clamped at zero, and record what could not be.
     *
     * @param  array<int, array<string, mixed>>  $details  appended to, for the trail row
     */
    private static function debit(
        int $storeId,
        int $customerId,
        float $points,
        int $orderId,
        string $reason,
        array &$details,
    ): float {
        /*
         * THE CACHE IS FLUSHED BEFORE THE BALANCE IS READ, and this is not defensive noise.
         * `Customer` is `Cachable`. The balance may have been moved earlier in this same request by
         * the vendored listener, whose write goes through Eloquent and therefore flushes — but a
         * reversal also runs from a console path and an observer, where the instance this read
         * returns may have been cached by an earlier read in the same process. A debit computed
         * from a stale balance clamps against a figure nobody holds.
         */
        (new Customer)->flushCache();

        /*
         * `withoutGlobalScopes()` AND AN EXPLICIT STORE PREDICATE. `Customer` IS one of the eleven
         * models whose `StoreScope` really filters, but `null_tenant => 'open'` means it adds no
         * predicate at all when no tenant resolves — the state of an observer and a console command
         * — and `customers.id` values are reused across tenants. Dropping the scopes also reaches a
         * SOFT-DELETED customer, which is right: a closed account's points are still points, and
         * its ledger rows do not disappear either.
         */
        $customer = Customer::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->whereKey($customerId)
            ->first();

        $before = $customer === null ? null : LoyaltyBalance::observedOn($customer);

        if ($customer === null || $before === null) {
            /*
             * THE CUSTOMER IS GONE, OR THEIR BALANCE IS UNOBSERVABLE, AND THE REVERSAL STILL
             * HAPPENED — as a record. Points were awarded, are owed back, and cannot be taken: a
             * silent return at zero would leave no trace of either fact. `null` is unobservable and
             * never zero, which is the distinction `LoyaltyBalance` exists to keep.
             */
            self::trail(self::SHORTFALL, $orderId, [
                'store_id' => $storeId,
                'customer_id' => $customerId,
                'reason' => $reason,
                'awarded' => $points,
                'recovered' => 0.0,
                'forgiven' => $points,
                'cause' => $customer === null
                    ? 'no such customer in this store'
                    : 'the balance column holds no value for this customer',
            ]);

            $details[] = [
                'customer_id' => $customerId,
                'awarded' => $points,
                'recovered' => 0.0,
                'forgiven' => $points,
            ];

            return 0.0;
        }

        /* `D-L-MKT-006-2`: the floor. See the class docblock. */
        $recovered = round(min($points, max($before, 0.0)), 2);
        $forgiven = round($points - $recovered, 2);
        $after = round($before - $recovered, 2);

        if ($recovered >= LoyaltyLedger::EPSILON) {
            /*
             * THE NOTE IS LEFT BEFORE THE SAVE, because the observer claims it DURING the save. It
             * is what puts the order and the cause on the ledger row; without it the row would say
             * a balance fell and not why.
             */
            app(LoyaltyAttribution::class)->attribute(
                customerId: $customerId,
                orderId: $orderId,
                redemptionClaimed: false,
                source: self::SOURCE,
                reason: self::SOURCE . ': ' . $reason,
                /*
                 * `reverse` AND NOT `redeem`, which is a reporting definition and not a label.
                 * `LoyaltyPointActivity` publishes "Times points were spent" off `redeem` and
                 * "Changes with no recorded cause" off `adjust`; a cancellation is neither, and
                 * filing it under either would make this slice misstate a figure a merchant reads.
                 * The observer accepts the hint only because its sign agrees with the debit.
                 */
                kind: LoyaltyLedger::REVERSE,
            );

            $customer->setAttribute(LoyaltyBalance::COLUMN, $after);
            $customer->save();
        }

        if ($forgiven >= LoyaltyLedger::EPSILON) {
            self::trail(self::SHORTFALL, $orderId, [
                'store_id' => $storeId,
                'customer_id' => $customerId,
                'reason' => $reason,
                'awarded' => $points,
                'recovered' => $recovered,
                'forgiven' => $forgiven,
                'cause' => 'the balance was below the award, so the remainder could not be taken back',
            ]);
        }

        $details[] = [
            'customer_id' => $customerId,
            'awarded' => $points,
            'recovered' => $recovered,
            'forgiven' => $forgiven,
            'balance_before' => $before,
            'balance_after' => $after,
        ];

        return $recovered;
    }

    /** One audit row against the order, the shape `ReferralRewards::trail()` uses. */
    private static function trail(string $action, int $orderId, array $details): void
    {
        AuditLog::record($action, Order::query()->whereKey($orderId)->first(), [], $details);
    }
}
