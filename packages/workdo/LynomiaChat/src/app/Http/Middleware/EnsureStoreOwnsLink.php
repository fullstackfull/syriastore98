<?php

namespace Workdo\LynomiaChat\app\Http\Middleware;

use App\Models\Store;
use App\Policies\UserPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Workdo\LynomiaChat\app\Models\LynomiaStoreLink;

/**
 * Resolves the caller's own Lynomia link, or refuses.
 *
 * THE ROUTES CARRY NO {link} PARAMETER, ON PURPOSE. Every merchant-facing action in this
 * module acts on "the current store's link", resolved here from the session, never from an
 * id in the request. There is nothing for a caller to tamper with: no IDOR surface exists
 * because no identifier is accepted.
 *
 * THE STORE IS AUTHORIZED BEFORE THE LINK, AND THAT ORDER IS THE WHOLE POINT.
 * getCurrentStore() reads users.current_store, a column the caller can move --
 * /change-store/{id} exists and writes it. That route checks ownership today
 * (StoreController::changeStore), but a tenancy control that depends on another controller's
 * check staying correct is one refactor away from being wrong.
 *
 * An earlier version of this middleware authorized only the LINK: it refused when a link for
 * the store belonged to a different owner. That left the case where the foreign store has no
 * link YET wide open, which is the worst one -- there is nothing to compare against, so the
 * foreign store id reached the controller and provisioning claimed it. Proven, not theorised:
 * a merchant pointed current_store at another tenant's unconnected store, POSTed
 * /lynomia/connect/provision, and got an ACTIVE link with that tenant's store_id and their own
 * owner_user_id, three calls on the wire, and -- because store_id is unique -- the real owner
 * permanently unable to connect.
 *
 * So the store itself is authorized first, from Store.created_by against the resolved owner,
 * before any link is looked up and whether or not a link exists. The link lookup stays scoped
 * by owner as well: the store check answers "is this tenant's store", the link's own
 * owner_user_id answers "is this tenant's link", and they are not the same question once a
 * store can change hands.
 *
 * creatorId() resolves a staff member to their owning admin (User.php), so a merchant's staff
 * reach the same tenant as the merchant -- which is intended -- while a user from another
 * tenant resolves to a different owner and matches nothing.
 *
 * ============================================================================================
 *  P1-SEC-64b C-02 -- AND creatorId() WAS THE WRONG IDENTITY, BECAUSE A SELF-DEMOTION MOVES IT
 * ============================================================================================
 *
 * The paragraph above is still true about STAFF and is why the fix keeps that delegation. What
 * it did not ask is what creatorId() answers for a principal who is not staff and not an admin.
 * User::creatorId() returns created_by for any row whose type is not admin/super admin, and
 * EVERY merchant's created_by is the platform operator. The product lets a merchant change
 * their own type to a role name they created -- CLAUDE.md section 1 records that as a supported
 * action whose prohibition the owner has reserved -- so a self-demoted merchant's $ownerId
 * became the OPERATOR's id, the store check then passed for any store the operator created, and
 * forOwnedStore() was handed the same id and resolved the PLATFORM'S OWN LINK.
 *
 * MEASURED, AND THE READ SIDE IS WORSE THAN THE WRITE. Provisioning onto the operator's store
 * succeeded (and lynomia_store_links.store_id is UNIQUE, so it also leaves the operator unable
 * to connect that store themselves). GET /lynomia/open answered 302 to
 * <base>/app/login?email=...&sso_auth_token=... -- a single sign-on grant into the operator's
 * workspace. The work queue graded this row LOW on the strength of a listing; it is a
 * credential. Both are driven by LynomiaDemotedMerchantStoreOwnershipTest.
 *
 * UserPolicy::merchantTenantRoot() is the shared predicate -- creatorId() only when that id
 * names a type-`admin` row, null otherwise -- and ten-plus shipped sinks already answer this
 * question with it, StoreController::changeStore() among them.
 *
 * THE OPERATOR FALLBACK IS NOT A SPECIAL CASE BOLTED ON; IT IS THE SAME NUMBER. A super admin's
 * own row is not type `admin`, so merchantTenantRoot() answers null for them too -- a bare
 * substitution would have locked the platform out of its own store. isOperator() therefore falls
 * back to the operator's OWN id, which is exactly what creatorId() already returned for them
 * (it answers $this->id for admin/super admin alike). So the operator's answer is byte-identical,
 * and so are a merchant's and that of the staff of a merchant who is STILL type `admin`.
 *
 * THE COST IS NOT ZERO, AND THE FIRST DRAFT OF THIS PARAGRAPH SAID IT WAS. It claimed *"their
 * staff's is byte-identical ... and the only answer that changes is the one for a principal with no
 * merchant tenant at all"* -- which reads as a complete cost statement and is not one. THE STAFF OF
 * A SELF-DEMOTED MERCHANT lose this module's screens for their own employer's store: their
 * `creatorId()` still names the employer, so the old line matched `Store.created_by`, while
 * `merchantTenantRoot()` answers null because the employer's row is no longer type `admin`, and
 * they are not the operator. Reported by the independent tenancy review OF THIS CHANGE, not by a
 * test, which is why the measurement below was added with it.
 *
 * IT IS ACCEPTED, AND IT IS THE FORK THE OWNER ALREADY HOLDS, WIDENED BY ONE MODULE. The identical
 * population already loses `getAdminAllSetting()` (P1-SEC-67c subsection i), recorded there as an
 * owner decision pending. It FAILS CLOSED, so it is an availability regression and not a hole. The
 * alternative -- permitting a root that is merely not the operator -- is a LOCAL re-derivation of
 * the tenant-root rule the rest of the application has standardised on, which is how this class
 * came back the last three times. Measured in both directions by
 * `LynomiaDemotedMerchantStoreOwnershipTest`: the refusal by
 * `test_the_cost_staff_of_a_self_demoted_merchant_are_refused`, and the control that staff of an
 * UNDEMOTED merchant still pass, so the cost cannot be rediscovered as a surprise and cannot
 * silently widen.
 *
 * THE PRECONDITION, STATED SO NOBODY RE-GRADES THIS FROM THE CODE ALONE. Reaching it needs
 * current_store to point at an operator store, and changeStore() refuses a demoted row
 * (P1-SEC-67b) while an undemoted merchant does not own that store either -- so the pointer
 * arrives out of band, which is the stale and contaminated population P1-SEC-66 records. Closed
 * for legacy and out-of-band rows rather than against a live product path, and closed anyway
 * because leaving one unlisted copy of a predicate the rest of the application has standardised
 * is how the class comes back.
 */
class EnsureStoreOwnsLink
{
    public const ATTRIBUTE = 'lynomia_link';
    public const STORE_ATTRIBUTE = 'lynomia_store_id';

    public function handle(Request $request, Closure $next, string $requirement = 'any'): Response
    {
        $user = auth()->user();

        if (! $user) {
            // `auth` runs ahead of this on every route in the module and owns the anonymous
            // case; answering here would replace its sign-in redirect with a bare 403.
            return $next($request);
        }

        $storeId = (int) getCurrentStore();

        if ($storeId <= 0) {
            return $this->refuse($request, __('No store is selected.'));
        }

        // P1-SEC-64b C-02. NOT creatorId(): see the header. merchantTenantRoot() answers
        // creatorId() only when that id names a type-`admin` row, so a self-demoted merchant
        // resolves to null here instead of to the platform operator.
        $ownerId = UserPolicy::merchantTenantRoot($user);

        if ($ownerId === null && UserPolicy::isOperator($user)) {
            // A super admin's own row is not type `admin` either, so merchantTenantRoot() answers
            // null for the platform operator as well. creatorId() already returned their own id
            // ($this->id for admin AND super admin), so this limb preserves that answer rather
            // than inventing one -- without it the substitution would lock the platform out of
            // its own store.
            $ownerId = (int) $user->getKey();
        }

        if ($ownerId === null) {
            // No merchant tenant root and not the operator. There is no store such a principal
            // owns, and refusing is the same answer the store check below would give for every
            // store -- stated here so the reason is the identity, not an id that happens not to
            // match.
            return $this->refuse($request, __('You do not have access to this store.'), 403);
        }

        $ownerId = (int) $ownerId;
        $store = Store::find($storeId);

        // Authorize the STORE first -- before the link, and whether or not a link exists.
        // Without this, a caller whose current_store points at another tenant's unconnected
        // store reaches the controller holding that store's id.
        if (! $store || (int) $store->created_by !== $ownerId) {
            return $this->refuse($request, __('You do not have access to this store.'), 403);
        }

        $link = LynomiaStoreLink::forOwnedStore($storeId, $ownerId)->first();

        if ($requirement === 'existing' && $link === null) {
            return $this->refuse($request, __('This store is not connected to Lynomia Chat.'));
        }

        $request->attributes->set(self::ATTRIBUTE, $link);
        $request->attributes->set(self::STORE_ATTRIBUTE, $storeId);

        return $next($request);
    }

    private function refuse(Request $request, string $message, int $status = 403): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['is_success' => false, 'msg' => $message], $status);
        }

        return redirect()->route('dashboard')->with('error', $message);
    }
}
