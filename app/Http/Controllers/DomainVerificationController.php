<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\User;
use App\Services\HostClaims;
use App\Services\HostControlProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE MERCHANT'S SIDE OF P1-SEC-32 (c): publish a TXT record, press Verify.
 * =================================================================================================
 *
 * WHY THIS IS A FIRST-PARTY SCREEN AND NOT AN ADDITION TO THE DOMAIN TAB. The Domain tab that saves
 * `domains` and `enable_domain` is the `domainsetting` action of the VENDORED `Marketing` module's
 * own store controller (`Workdo\Marketing\app\Http\Controllers\StoreController`), with its view
 * in the same module, and `packages/workdo/` must not be edited. **It is deliberately NOT written
 * in the `Class::method()` citation shape this project otherwise requires**: that class is a
 * DIFFERENT `StoreController` from this application's own, which has no such method, so a citation
 * would resolve to the wrong class and read as verified -- `CitedMethodsExistTest` refused exactly
 * that spelling here, twice, which is the one case its own instructions say to take out of the
 * shape rather than to re-point. The control itself
 * is host-side -- `HostClaims::assertFree()` runs from the `Setting` model's `saving` event, so the
 * vendored writer passes through it whether or not the vendored screen knows about it -- which is
 * the architecture `CLAUDE.md` records as the vehicle for exactly this situation. What a host-side
 * hook cannot do is TELL the merchant what to publish, so that is this screen.
 *
 * WITHOUT IT THE CONTROL WOULD BE A LOCKOUT. A merchant saving a new custom domain would be refused
 * with a message naming a DNS record they had no way to obtain, which is the failure direction
 * `HostClaims::isReserved()` already records this codebase paying for once. The flow is therefore:
 * save the host on the vendored tab (always allowed -- the flag is what claims it), come here for
 * the record, publish it, press Verify, then switch the domain on.
 *
 * THE GATE IS OPERATOR-FIRST, WHICH `CLAUDE.md` REQUIRES AND LARATRUST MAKES NECESSARY:
 * `permissions_as_gates` is false, so `@can()` and `$user->can()` are ALWAYS false here, and there
 * is no super-admin bypass -- `isAbleTo()` alone REFUSES the platform operator. So the operator is
 * tested first, by a string comparison on `users.type`, and only then the permission.
 *
 * THE STORE IS NEVER READ FROM THE REQUEST. `getCurrentStore()` for a merchant, and a `store`
 * query parameter is not consulted at all: `CLAUDE.md` records that a tenant predicate built from
 * caller-supplied input has produced four separate defects, and here it would let one merchant mint
 * and verify a challenge against another merchant's claim. The hosts listed are the ones this
 * store has SAVED, read with a `store_id` predicate rather than relying on a global scope --
 * `Setting` is not in `config/tenancy.php`'s `scoped_models`, so no scope would apply.
 */
class DomainVerificationController extends Controller
{
    /** The record to publish, per host this store has saved, with its current proof state. */
    public function index(Request $request)
    {
        $storeId = $this->storeOrRefuse();

        return view('domain_verification.index', [
            'store' => Store::query()->find($storeId),
            'hosts' => $this->hostsFor($storeId),
            'recordPrefix' => HostControlProof::RECORD_PREFIX,
            'enabled' => $this->customDomainIsOn($storeId),
        ]);
    }

    /**
     * Ask DNS for ONE of this store's own hosts.
     *
     * THE HOST IS VALIDATED AGAINST THIS STORE'S OWN SAVED SET, not merely normalised. A free-text
     * host would make this an open DNS-lookup endpoint driven by request input -- a merchant could
     * have the platform resolve arbitrary names -- and it would let a store mint a challenge for a
     * host it never saved. Both are closed by taking the posted value only as a SELECTOR into a
     * set the store already owns.
     */
    public function verify(Request $request)
    {
        $storeId = $this->storeOrRefuse();

        $wanted = HostClaims::normalise((string) $request->input('host', ''));
        $hosts = array_column($this->hostsFor($storeId), 'host');

        if ($wanted === '' || ! in_array($wanted, $hosts, true)) {
            return redirect()->route('domain.verification.index')
                ->with('error', __('Save the domain on the domain settings screen first.'));
        }

        if (HostControlProof::verify($storeId, $wanted)) {
            return redirect()->route('domain.verification.index')
                ->with('success', __('Domain control verified. You can switch this domain on now.'));
        }

        return redirect()->route('domain.verification.index')
            ->with('error', __('The verification record was not found in DNS yet. It can take up to an hour to publish.'));
    }

    /**
     * Every custom domain this store has saved, with what to publish and whether it is proven.
     *
     * `subdomain` IS NOT LISTED, because it is not challenged: a subdomain is a name this platform
     * publishes, so there is no zone the merchant could add a record to. `HostClaims` draws the
     * same boundary in `isCustomDomainName()`.
     *
     * @return list<array<string, mixed>>
     */
    private function hostsFor(int $storeId): array
    {
        $values = DB::table('settings')
            ->where('name', 'domains')
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->pluck('value')
            ->all();

        $hosts = [];

        foreach ($values as $value) {
            $host = HostClaims::normalise((string) $value);

            if ($host === '' || isset($hosts[$host])) {
                continue;
            }

            $hosts[$host] = [
                'host' => $host,
                'record_name' => HostControlProof::recordName($host),
                'record_value' => HostControlProof::expectedValue($storeId, $host),
                'required' => HostControlProof::required($host),
                'proven' => HostControlProof::proven($storeId, $host),
                'proven_at' => HostControlProof::provenAt($storeId, $host),
            ];
        }

        return array_values($hosts);
    }

    /** Is the store's custom domain switched on right now?  Read for the screen's own status line. */
    private function customDomainIsOn(int $storeId): bool
    {
        $value = DB::table('settings')
            ->where('name', 'enable_domain')
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->value('value');

        return is_string($value) && strtolower(trim($value)) === 'on';
    }

    /**
     * This merchant's own store id, or a 403.
     *
     * The operator clause is first because `isAbleTo()` would refuse them (no super-admin bypass),
     * and it is a normalised string comparison on `users.type` because the stored value's case and
     * padding are not guaranteed -- `CLAUDE.md`'s shape, character for character.
     */
    private function storeOrRefuse(): int
    {
        $user = auth('web')->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $isOperator = strtolower(trim((string) $user->type)) === 'super admin';

        if (! $isOperator && ! $user->isAbleTo('Manage Store Setting')) {
            abort(403);
        }

        $storeId = (int) getCurrentStore();

        if ($storeId <= 0) {
            abort(403);
        }

        return $storeId;
    }
}
