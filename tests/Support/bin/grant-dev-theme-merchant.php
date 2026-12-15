<?php

/**
 * GIVE THE DEV FIXTURE'S MERCHANT WHAT THE THEME EDITOR NEEDS TO RENDER ALL OF ITSELF.
 * =================================================================================================
 *
 * `GAP-098` / `GAP-111` / `GAP-113` (`P03-B-02`, `P03-E-01`, `P03-E-03`). A dev-fixture-only grant,
 * in the same family as `grant-dev-lynomia-merchant.php` and `grant-dev-operator-role.php`, and for
 * the same reason: without it a live harness measures a screen the product does not have and
 * reports success.
 *
 * `PHASE-03-THEME-EDITOR-SHELL-DISPOSITION.md` §5 asked for this script in prose -- *"the pattern
 * ... plus: Manage Themes on the merchant's role, and one published + one draft theme_versions row
 * (the version panel is `@includeWhen(isset($liveVersion) || isset($latestDraft))`)"*. Prose is not
 * a reproduction, and the four things below each cost a measurement to find.
 *
 *  1. `Manage Themes`, ON THE MERCHANT'S ROLE -- AND IT IS NOT WHAT LETS THE MERCHANT IN.
 *     `ThemeEditorGate` admits the verified tenant OWNER without any permission row, and the
 *     fixture merchant is `type = 'admin'` and owns store 1, so the editor opens for her either
 *     way. The permission is granted because the requirement names it ("as an authenticated
 *     merchant holding `Manage Themes`") and because a capture taken on the owner path alone
 *     would not show that the permission path renders the same screen. Both are true here and the
 *     script prints which door the fixture is standing in.
 *
 *  2. A PUBLISHED VERSION AND AN UNPUBLISHED DRAFT. `_version-panel.blade.php` is included by
 *     `@includeWhen(isset($liveVersion) || isset($latestDraft))`, and its three most interesting
 *     parts -- the draft badge, the publish form and the Preview-draft link -- each render only
 *     when `$latestDraft` is set. `themeCustomize()` calls `ensureBaseline()` itself, so the LIVE
 *     half appears on a first visit with no help; the DRAFT half appears only if something created
 *     one. Without this script the version panel renders as the empty state and a capture of it is
 *     a picture of `x-ss.empty`.
 *
 *  3. A PUBLICATION HISTORY ROW, which is what makes the history table render at all
 *     (`@if (!empty($history))`). A baseline alone gives one row; publishing the first draft gives
 *     the `publish` row AND a restorable earlier version, so the `Restore this version` control
 *     exists. With one row only, the rollback button is never built and a contrast walk measures
 *     nothing where it would have been.
 *
 *  4. THE `addons` ROWS, WITHOUT WHICH `/theme-customize` IS A BLANK BAR -- and the previous
 *     capture of this surface was exactly that. `ThemeCustomizeController::index()` builds the
 *     theme list from the plan and then renders a card only `@if (in_array($folder, $addons))`,
 *     where `$addons = Addon::where('status','1')->pluck('theme_id')`. `AddonSeeder` creates the
 *     three shipped rows and `DatabaseSeeder` calls it, so a real install has them -- but
 *     `seed-p2dev.php` does not run `DatabaseSeeder`, so the fixture's `addons` table is EMPTY and
 *     every card is skipped. MEASURED on this fixture before this script existed: `/theme-customize`
 *     rendered an empty white card in all four combinations, with the correct `h1` "Themes", so
 *     the premise held and the capture was of nothing.
 *
 *  5. THE ROWS ARE WRITTEN THROUGH THE REAL SERVICES, never by hand. `theme_versions` carries a
 *     settings hash (`ThemeVersion::hashIsIntact()`), and a hand-inserted row with a wrong hash
 *     renders a panel the product would never show. `ThemeConfigurationService::saveDraft()` and
 *     `ThemePublishingService::publish()` are the only writers that get it right, and they run
 *     through `ThemeEditorGate`, so this script has to act AS the merchant rather than as nobody.
 *
 * REFUSES OUTSIDE local/testing, like its two siblings: granting a permission is a privilege
 * change, and a claim that holds only because nobody ran it elsewhere is the kind this project has
 * been bitten by.
 *
 * usage:
 *   DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/p2dev.sqlite" CACHE_STORE=file \
 *   SESSION_DRIVER=file APP_ENV=local \
 *   php artisan tinker --execute="require 'tests/Support/bin/grant-dev-theme-merchant.php';"
 */

use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\ThemeVersion;
use App\Models\User;
use App\Services\Theme\ThemeConfigurationService;
use App\Services\Theme\ThemePublishingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (! app()->environment(['local', 'testing'])) {
    throw new \RuntimeException(
        'grant-dev-theme-merchant.php is a development fixture and refuses to run outside '
        . 'local/testing. It grants a permission to a known account.'
    );
}

$merchant = User::where('email', 'merchant@example.test')->first();

if (! $merchant) {
    throw new \RuntimeException('fixture is missing merchant@example.test -- run database/seed-p2dev.php first');
}

$storeId = (int) $merchant->current_store;
$store = Store::query()->whereKey($storeId)->first();

if (! $store) {
    throw new \RuntimeException('the fixture merchant has no current_store -- run database/seed-p2dev.php first');
}

$theme = (string) ($store->theme_id ?: 'stylique');

// ---------------------------------------------------------------------------------------------
//  1. the permission
// ---------------------------------------------------------------------------------------------

$role = Role::where('created_by', $merchant->creatorId())->orderBy('id')->first();

if (! $role) {
    throw new \RuntimeException('the fixture merchant holds no role -- run database/seed-p2dev.php first');
}

$permission = Permission::firstOrCreate(
    ['name' => 'Manage Themes'],
    ['display_name' => 'Manage Themes', 'guard_name' => 'web']
);

/*
 * IDEMPOTENT, AND THE PIVOT IS READ DIRECTLY. `givePermission()` inserts unconditionally, so a
 * second run dies on the unique index; and `$role->hasPermission()` is not the way to avoid that,
 * because Laratrust MEMOISES a role's permission set on first read -- a probe taken before the
 * attach caches a stale set for the rest of the process. Same note as the Lynomia script's.
 */
$alreadyHeld = DB::table('permission_role')
    ->where('permission_id', $permission->id)
    ->where('role_id', $role->id)
    ->exists();

if (! $alreadyHeld) {
    $role->givePermission($permission);
}

$role->flushCache();
$merchant->flushCache();

// ---------------------------------------------------------------------------------------------
//  2. the `addons` rows the index screen filters on
// ---------------------------------------------------------------------------------------------

/*
 * `AddonSeeder` is the product's own creator of these rows and `DatabaseSeeder` calls it, so this
 * reproduces a real install rather than inventing a state. Run directly rather than copied, so the
 * fixture cannot drift from the seeder.
 */
$addonsBefore = \App\Models\Addon::where('status', '1')->count();
(new \Database\Seeders\AddonSeeder())->run();
(new \App\Models\Addon())->flushCache();
$addonsAfter = \App\Models\Addon::where('status', '1')->count();

// ---------------------------------------------------------------------------------------------
//  3-5. the version rows, through the real services, acting as the merchant
// ---------------------------------------------------------------------------------------------

/*
 * `Auth::setUser()` and not a login: both services resolve the principal through
 * `ThemeEditorGate`, which refuses `null`, and this runs in tinker with nobody signed in. The
 * user is also passed explicitly to every call below, so the two cannot disagree.
 */
Auth::setUser($merchant);

$configuration = new ThemeConfigurationService();
$publishing = new ThemePublishingService();

$configuration->ensureBaseline($storeId, $theme, $merchant);

$live = $configuration->liveSettings($storeId, $theme, $merchant);

if ($live === null) {
    throw new \RuntimeException(
        'the gate refused the fixture merchant on her own store: ' . ($configuration->refusal() ?? 'no reason given')
    );
}

/*
 * ONE CHANGED VALUE, and it has to be a field the theme's own JSON declares -- `ThemeSettingValidator`
 * drops anything else, and a draft whose every field was rejected is not created at all. The
 * catalogue is read rather than guessed for exactly that reason.
 */
$editable = \App\Support\Theme\ThemeFieldCatalog::editableFields($theme);
$textField = null;

/* `editableFields()` returns `[name => TYPE STRING]`, not a definition array -- read, not assumed. */
foreach ($editable as $key => $type) {
    if ($type === 'text') {
        $textField = $key;
        break;
    }
}

if ($textField === null) {
    throw new \RuntimeException("theme {$theme} declares no editable text field, so no draft can be built");
}

$publishedCount = ThemeVersion::query()
    ->where('store_id', $storeId)->where('theme_id', $theme)
    ->where('status', ThemeVersion::STATUS_PUBLISHED)->count();

$events = DB::table('theme_publication_events')
    ->where('store_id', $storeId)->where('theme_id', $theme)->count();

/*
 * A FIRST DRAFT, PUBLISHED, so the history carries a `publish` row and an earlier version exists
 * to restore. Skipped when the fixture already has one, so the script is re-runnable.
 */
if ($events < 2) {
    $first = $configuration->saveDraft(
        $storeId,
        $theme,
        [$textField => 'Damascus Textiles'],
        'dev fixture: first published draft',
        $merchant
    );

    if (! $first) {
        throw new \RuntimeException(
            'saveDraft refused the first draft: ' . ($configuration->refusal() ?? 'no reason given')
        );
    }

    $result = $publishing->publish($storeId, $theme, (int) $first->id, $merchant);

    if (! $result) {
        throw new \RuntimeException(
            'publish refused the first draft: ' . ($publishing->refusal() ?? 'no reason given')
        );
    }
}

/*
 * AND AN UNPUBLISHED DRAFT LEFT STANDING. This is the one the panel's draft badge, publish form
 * and Preview-draft link are all keyed on.
 */
$draft = ThemeVersion::query()
    ->where('store_id', $storeId)->where('theme_id', $theme)
    ->where('status', ThemeVersion::STATUS_DRAFT)
    ->orderByDesc('version_no')->first();

if (! $draft) {
    $draft = $configuration->saveDraft(
        $storeId,
        $theme,
        [$textField => 'Damascus Textiles — unpublished edit'],
        'dev fixture: the unpublished draft',
        $merchant
    );

    if (! $draft) {
        throw new \RuntimeException(
            'saveDraft refused the standing draft: ' . ($configuration->refusal() ?? 'no reason given')
        );
    }
}

$liveVersion = $publishing->liveVersion($storeId, $theme, $merchant);
$history = (new ThemePublishingService())->history($storeId, $theme, $merchant);

echo 'merchant=' . $merchant->id
    . ' type=' . $merchant->type
    . ' store=' . $storeId . ' (' . $store->slug . ')'
    . ' theme=' . $theme
    . "\n";
echo 'Manage Themes: ' . ($alreadyHeld ? 'already held' : 'granted')
    . ' | isAbleTo=' . var_export($merchant->fresh()->isAbleTo('Manage Themes'), true)
    . ' | owner door also open: ' . var_export(strtolower((string) $merchant->type) === 'admin', true)
    . "\n";
echo 'addons rows with status=1 before/after=' . $addonsBefore . '/' . $addonsAfter
    . ' (' . \App\Models\Addon::where('status', '1')->pluck('theme_id')->implode('|') . ')'
    . " -- with 0 the index renders an empty card and its h1 still reads \"Themes\"\n";
echo 'live version=' . ($liveVersion ? '#' . $liveVersion->version_no . ' (id ' . $liveVersion->id . ')' : 'NONE')
    . ' | standing draft=#' . $draft->version_no . ' (id ' . $draft->id . ')'
    . ' | history rows=' . count($history)
    . ' | published versions before/after=' . $publishedCount . '/'
    . ThemeVersion::query()->where('store_id', $storeId)->where('theme_id', $theme)
        ->where('status', ThemeVersion::STATUS_PUBLISHED)->count()
    . "\n";
echo "NOW run: php artisan cache:clear (with the four variables PREFIXED, never exported)\n";
