<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlanOrder extends Model
{
    use HasFactory, Cachable;
    protected $fillable = [
        'order_id',
        'name',
        'card_number',
        'card_exp_month',
        'card_exp_year',
        'plan_name',
        'plan_id',
        'discount_price',
        'price',
        'price_currency',
        'txn_id',
        'payment_type',
        'payment_status',
        'receipt',
        'user_id',
        'store_id',
    ];
    public static function total_plan_price()
    {
        return PlanOrder::sum('price');
    }
    /**
     * `ADM-001` — THE OPERATOR DASHBOARD'S `Total Plan Orders` CARD, WITH A STATED BASIS.
     *
     * `GAP-231` recorded three cards on that dashboard carrying no `payment_status` predicate, and
     * `ADM-001`'s next action asks for *"a `payment_status` predicate or a stated basis, as the
     * merchant metric layer already requires"*. This method was `return PlanOrder::count();` — a
     * bare row count sitting beside two cards whose basis is documented, which is the asymmetry
     * that made it a gap. The count itself is **correct** under `J48`; what was missing was
     * anything in the code saying so.
     *
     * OWNER DECISION `J48`, 2026-11-29: *"Exclude cancelled orders while retaining valid orders
     * regardless of payment status."* A plan purchase carries **no lifecycle column at all** —
     * measured in `App\Support\Operator\OperatorPlanRankings`, which classifies all eight
     * `payment_status` spellings the application writes and finds that **not one means
     * cancelled** — so the one approved exclusion has nothing to exclude and no status predicate
     * remains. The figure is identical either way, and that is the point: narrowing it to settled
     * purchases would be engineering extending a decision to a figure it does not name, which is
     * what `J48` overruled.
     *
     * DELEGATED RATHER THAN DOCUMENTED IN PLACE, for the reason `Plan::most_purchese_plan()` was:
     * the three cards sit beside each other on one screen and must not drift apart. One class
     * holds the rule, the tripwire that reddens when a real cancellation state arrives, and the
     * orphan disclosure. A comment here would have been a second copy of a rule.
     *
     * AND THE SCREEN SAYS WHAT IT COUNTS. `resources/views/superadmin/dashboard.blade.php` prints
     * the basis for all three cards in both languages, pinned by
     * `OperatorDashboardDisclosureNamesItsCardsTest`, because a figure whose basis lives only in a
     * docblock is a figure the operator reads as something else.
     */
    public static function total_orders()
    {
        return \App\Support\Operator\OperatorPlanRankings::totalPlanOrders();
    }
    public function total_coupon_used()
    {
        return $this->hasOne('App\Models\PlanUserCoupon', 'order', 'order_id');
    }
}
