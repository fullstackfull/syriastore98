<?php

namespace Tests\Support\Security;

use App\Services\HostClaims;
use App\Services\HostControlProof;
use Illuminate\Support\Facades\DB;

/**
 * RECORD THAT A STORE HAS PROVED DNS CONTROL OF A HOST, as a test fixture.
 * =================================================================================================
 *
 * `P01-LEDGER-SEC-32` put a guard on `Setting::save()`: a write that makes a custom-domain claim
 * LIVE is refused unless the store has already proved control of that host. The guard reads a
 * STORED fact and makes no DNS query -- deliberately, because a settings save that waited on a
 * resolver would hang a merchant's screen and a slow resolver would read as "not proven" against a
 * claim that is proven. {@see \App\Services\HostClaims} carries that argument.
 *
 * The consequence for tests is the reason this trait exists: **any fixture that switches a custom
 * domain on now has to prove control first**, whatever the test is actually about. Two cases in
 * `StorelessChromeRendersTest` -- about `HomeController::getThemeUrl()` and nothing to do with
 * domain claims -- began throwing that ValidationException the moment the guard merged, and the
 * exception is the guard working rather than a defect in either side.
 *
 * **IT IS A TRAIT AND NOT A SECOND COPY, WHICH IS THE POINT.** `HostClaimsTest` had this logic as a
 * private method first; it is moved here rather than duplicated, because a second copy of a fixture
 * that encodes a stored format is the same hazard as a second copy of a figure -- if the challenge
 * record ever grows a field, one copy learns about it and the other quietly keeps proving control
 * with a shape the service no longer accepts, and the test that uses the stale copy fails for a
 * reason that has nothing to do with what it asserts.
 *
 * WRITTEN RAW AND MERGED rather than overwritten, because a test may prove control of more than one
 * host and a second call must not discard the first. Raw is also what keeps it honest: writing this
 * through `Setting` would go through the very guard the fixture exists to satisfy. The token is a
 * fixed literal -- no resolver is bound in these suites, so it is never compared; only `proven_at`
 * is read ({@see \App\Services\HostControlProof::proven()}).
 */
trait ProvesHostControl
{
    /**
     * @param  \App\Models\Store|object  $store  anything carrying an `id`
     */
    protected function proveHostControl(object $store, string ...$hosts): void
    {
        $row = DB::table('settings')
            ->where('name', HostControlProof::SETTING)
            ->where('store_id', $store->id)
            ->orderBy('id')
            ->first(['id', 'value']);

        $challenges = $row === null ? [] : (json_decode((string) $row->value, true) ?: []);

        foreach ($hosts as $host) {
            $challenges[HostClaims::normalise($host)] = [
                'token' => str_repeat('a', 32),
                'issued_at' => 1,
                'proven_at' => 1,
            ];
        }

        $encoded = json_encode($challenges);

        if ($row !== null) {
            DB::table('settings')->where('id', $row->id)->update(['value' => $encoded, 'updated_at' => now()]);

            return;
        }

        DB::table('settings')->insert([
            'name' => HostControlProof::SETTING,
            'value' => $encoded,
            'created_by' => (string) $store->id,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
