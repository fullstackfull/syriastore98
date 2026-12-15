#!/usr/bin/env php
<?php
/**
 * `SUPPORT-004` / `J30` — THE DEV FIXTURE THE CONSENT SCREEN NEEDS TO HAVE ANYTHING ON IT.
 * =================================================================================================
 *
 * `measure-support-access-consent-contrast.cjs` measures the merchant's consent screen in the four
 * real configurations. With no grants against the dev merchant's store the screen renders its EMPTY
 * state — which is a valid page, and a contrast run over it would report a comfortable pass while
 * measuring none of the badges, controls or definition lists the screen actually paints. That is
 * the shape CLAUDE.md warns about: a measurement that silently stops measuring reads exactly like a
 * result.
 *
 * SO IT SEEDS ONE GRANT PER PAINTED STATE, five in all, chosen by reading the view rather than by
 * imagining them:
 *
 *   waiting      an unanswered `support` grant — the `info` badge, the PRIMARY "allow" control and
 *                the SECONDARY "refuse" control. The state the screen exists for.
 *   allowed      consented, and used twice — the `success` badge and the "end this access" control,
 *                plus the use count and the "last on" line.
 *   emergency    an `emergency` grant — the `warning` badge, the `ss-help` note, and NO consent
 *                control (`SUPPORT-005`: emergency access is authorised by approvals, not consent).
 *   ended        revoked — the `neutral` badge and no control at all.
 *   run out      past its expiry — the `neutral` badge with a withdraw control still offered.
 *
 * IT GOES THROUGH `SupportAccessGrants`, NOT THROUGH THE MODEL, for the reason the model's own
 * docblock gives: `consented_at`, `revoked_at` and the use counters are OUTSIDE `$fillable` because
 * they decide whether a grant is active. A fixture that wrote them directly would be a fixture of a
 * state the product cannot reach — and `expires_at` is the one exception here, written with
 * `forceFill` after the fact precisely because `request()` refuses to MINT a grant that has already
 * run out, and "run out" is a state the screen must paint.
 *
 * DEV ONLY, AND ENFORCED RATHER THAN DOCUMENTED, the same way `database/seed-p2dev.php` is: it
 * refuses outside `local`/`testing`.
 *
 * usage (never with the variables EXPORTED — see serve-dev.sh, it destroys the fixture):
 *   DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
 *   APP_ENV=local php tests/Support/bin/seed-dev-support-access-grants.php
 */

use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Support\Carbon;

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment(['local', 'testing'])) {
    fwrite(STDERR, "This is a development fixture and refuses to run outside local/testing.\n");
    exit(2);
}

$merchant = User::withoutGlobalScopes()->where('email', 'merchant@example.test')->first();

if (! $merchant) {
    fwrite(STDERR, "fixture is missing merchant@example.test — run database/seed-p2dev.php first\n");
    exit(2);
}

$store = Store::withoutGlobalScopes()->where('created_by', $merchant->id)->orderBy('id')->first();

if (! $store) {
    fwrite(STDERR, "fixture merchant owns no store\n");
    exit(2);
}

/*
 * THE GRANTEE MUST BE A PLATFORM OPERATOR — `SupportAccessGrants::request()` refuses anything else,
 * because a grant naming a merchant would be a cross-tenant authorisation written by the product.
 * The dev fixture's operator is reused when it exists rather than a second one being created.
 */
$operator = User::withoutGlobalScopes()->where('email', 'operator@example.test')->first();

if (! $operator) {
    $operator = User::create([
        'name' => 'Platform Operator',
        'email' => 'operator@example.test',
        'password' => bcrypt('password'),
        'type' => 'super admin',
        'language' => 'en',
        'is_active' => 1,
        'email_verified_at' => now(),
    ]);
    echo "created operator@example.test\n";
}

// Idempotent: this script is run again after every fixture rebuild.
SupportAccessGrant::query()->where('store_id', (int) $store->id)->delete();

$make = static function (string $kind, string $scope, string $reason, int $minutes) use ($operator, $store): SupportAccessGrant {
    return SupportAccessGrants::request($operator, (int) $store->id, $kind, $scope, $reason, $minutes);
};

$waiting = $make(
    AccessKind::SUPPORT,
    SupportAccessScope::FULL,
    'A customer reported that checkout failed twice on order #1004, and I need to see the order to tell you why.',
    240
);

$allowed = $make(AccessKind::SUPPORT, SupportAccessScope::ORDERS, 'Checking why two orders show no shipping address.', 240);
SupportAccessGrants::consent($allowed, $merchant);
SupportAccessGrants::recordUse($allowed->fresh(), $operator, ['door' => 'impersonation']);
SupportAccessGrants::recordUse($allowed->fresh(), $operator, ['door' => 'impersonation']);

$emergency = $make(AccessKind::EMERGENCY, SupportAccessScope::FULL, 'Suspected payment duplication affecting live orders.', 120);

$ended = $make(AccessKind::SUPPORT, SupportAccessScope::CATALOGUE, 'Fixing product images that did not upload.', 240);
SupportAccessGrants::revoke($ended, $merchant);

$ran_out = $make(AccessKind::SUPPORT, SupportAccessScope::SETTINGS, 'Reviewing the tax settings you asked about.', 60);
// See the docblock: `request()` refuses to mint an already-expired grant, which is correct.
$ran_out->forceFill(['expires_at' => Carbon::now()->subHours(3)])->save();

printf(
    "seeded support_access_grants for store %d (merchant %d): waiting=%d allowed=%d emergency=%d ended=%d ran_out=%d\n",
    $store->id,
    $merchant->id,
    $waiting->id,
    $allowed->id,
    $emergency->id,
    $ended->id,
    $ran_out->id
);
