<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Segments\ProgrammeTier;
use Illuminate\Http\Request;

/**
 * THE SHOPPER'S MEMBERSHIP PAGE. `MKT-005` / `GAP-191`.
 *
 * WHAT A SHOPPER CAN SEE HERE AND NOWHERE ELSE: which membership tier they are in, in the words their
 * merchant wrote for them, and what that tier gives. Before this page the tier existed only as a
 * segment rule — the merchant could define it and the engine could assign it, and the person it was
 * about had no way of knowing it existed.
 *
 * THE STORE AND THE PERSON COME FROM THE SESSION, NEVER FROM THE REQUEST. The route carries a
 * `{storeSlug}`, as its neighbours do, and this handler does not consult it: the store is
 * `$customer->store_id` and the tier is resolved for that customer alone. A shopper who opens another
 * store's slug therefore reads their OWN store's programme, which is the same posture
 * `CommunicationPreferencesController` takes and for the same reason — CLAUDE.md records that a
 * tenant predicate built from caller-supplied input is not a tenant check.
 *
 * IT DISCLOSES NO SEGMENT INTERNALS, which is an owner ruling and not a preference.
 * {@see ProgrammeTier::publicPayload()} hands this controller two authored strings and nothing else:
 * no segment name, no kind, no rule, no threshold, and no other customer's price. The view is given
 * that array rather than a model precisely so there is nothing internal in scope to print.
 *
 * THE LOYALTY BALANCE IS SHOWN WHEN THE STORE RUNS THE FIRST-PARTY PROGRAMME, because "what tier am I
 * in" and "how many points do I have" are one question to a shopper, and the balance is already the
 * shopper's own figure on their own account. It is read through `LoyaltyProgramme`, which answers only
 * where the substrate exists and the programme is switched on — so a store that runs no programme
 * shows no points rather than a zero, since *no points* and *no programme* are different facts.
 */
final class MembershipController extends Controller
{
    public function show(Request $request)
    {
        $customer = $this->signedInShopper();
        $storeId = (int) $customer->store_id;

        return view('marketing.membership', [
            'tier' => ProgrammeTier::forShopper($customer),
            /*
             * A store that publishes NO tier at all gets a different sentence from a shopper who is
             * in none of the tiers that exist: "this shop has no membership programme" and "you are
             * not in a tier" are different facts, and telling a shopper the second where the first is
             * true reads as a refusal rather than an absence.
             */
            'programmeExists' => ProgrammeTier::storeHasPublishedTiers($storeId),
            'points' => $this->pointsFor($customer, $storeId),
        ]);
    }

    /**
     * The shopper's own points balance, or null when no programme is in force here.
     *
     * NULL IS NOT ZERO. A store with no loyalty programme must not be shown "0 points", which reads
     * as a balance that has been spent; `GAP-965` is the same distinction one screen along.
     */
    private function pointsFor(Customer $customer, int $storeId): ?float
    {
        // `rewardsAnything()` and not merely the toggle: a programme earning 0 points, or points
        // worth nothing, rewards nobody, and inviting a shopper to collect something unspendable is
        // the fault that method exists to prevent.
        if (! LoyaltyProgramme::forStore($storeId)->rewardsAnything()) {
            return null;
        }

        return LoyaltyProgramme::balanceFor($storeId, (int) $customer->id);
    }

    /**
     * The signed-in shopper, from the customers guard and nowhere else.
     *
     * The route's middleware already refuses a guest; this is the fail-closed restatement. It also
     * means the class never consults `getCurrentStore()`, which reads the WEB guard and would answer
     * for a merchant's panel session rather than for this shopper (CLAUDE.md, Authentication).
     */
    private function signedInShopper(): Customer
    {
        $customer = auth('customers')->user();

        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }
}
