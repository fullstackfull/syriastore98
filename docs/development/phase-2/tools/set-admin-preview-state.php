<?php

/**
 * Put the MERCHANT ADMIN into a known theme / direction / language, server-side.
 *
 * WHY THIS EXISTS BESIDE set-preview-state.php. That one writes `cust_darklayout` and `SITE_RTL`,
 * which is the whole story for the storefront. The merchant admin layout is different:
 * `resources/views/layouts/app.blade.php:42-50` derives the direction from the USER'S LANGUAGE and
 * OVERRIDES the setting --
 *
 *     $setting['currantLang'] = auth()->user()->language;
 *     if ($setting['currantLang'] == 'ar' || $setting['currantLang'] == 'he') {
 *         $setting['SITE_RTL'] = 'on';
 *     }
 *
 * -- so for a merchant whose `users.language` is 'ar', writing `SITE_RTL = off` changes nothing at
 * all. Measured: flipping that setting on, off and on again produced three identical renders, all
 * `dir="rtl"`. A measurement run on that state control reported five en/ltr failures that were the
 * harness being wrong, not the page -- it had measured ar/rtl twice and en/ltr never.
 *
 * AND EVERY WRITE GOES THROUGH ELOQUENT. `Setting` and `User` both use
 * GeneaLabs\LaravelModelCaching's `Cachable`, so a `DB::table()->update()` leaves Eloquent reads
 * serving the pre-write row -- the trap CLAUDE.md records under "Model caching", and the reason
 * the first attempt at this appeared to do nothing.
 *
 * THE ENVIRONMENT IS NOT OPTIONAL AND IS NO LONGER ONLY DOCUMENTED. `DevFixtureDatabaseGuard`
 * refuses, before the application boots, anything that is not an EXISTING `p2dev.sqlite` on a
 * sqlite connection, checking every source rather than the first one present. Prefix the command;
 * do NOT `export` those variables -- `serve-dev.sh` records that exporting them destroyed the
 * fixture twice.
 *
 * usage:
 *   DB_CONNECTION=sqlite DB_DATABASE=<repo>/database/p2dev.sqlite CACHE_STORE=file \
 *     php set-admin-preview-state.php <storeId> <light|dark> <ltr|rtl> <lang> <email>
 */

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

require __DIR__ . '/../../../../vendor/autoload.php';

/*
 * THIS WAS THE ONE WRITE TOOL OF ITS FAMILY WITH NO GUARD, AND IT IS THE MOST-CALLED ONE.
 * -------------------------------------------------------------------------------------------------
 * `P2.5-SAFETY-W` put `DevFixtureDatabaseGuard` in front of every WRITING dev tool under
 * `docs/development/phase-2.5/tools/` -- six of them -- because each resolved its target purely
 * from the environment and carried only a comment saying which environment to pass, and the owner's
 * directive is explicit that a written warning is not a control. This file was missed, while thirty
 * harnesses execute it once per combination. It UPDATES OR CREATES two `settings` rows, WRITES
 * `users.language` on whichever principal it is handed, and calls `Cache::flush()`.
 *
 * MEASURED 2026-12-01, before this guard existed: run with DB_CONNECTION and DB_DATABASE unset it
 * fell through to the configured default, failed with `no such table: users` -- AND EXITED 0. So a
 * caller's `execFileSync` did not throw, and the harness carried on believing the theme, direction
 * and language had been set. On a developer's machine or a server, where `.env` names the real
 * MySQL, the same run would have changed a REAL user's interface language and the store's dark-mode
 * setting, flushed the cache, and printed its success line.
 *
 * The guard lives under `tests/`, which composer maps by autoload-DEV, so on a production install
 * this class does not exist and the refusal below is unconditional. That is deliberate and is the
 * strongest form of it.
 */
if (! class_exists(\Tests\Support\DevFixtureDatabaseGuard::class)) {
    fwrite(STDERR, "REFUSING TO WRITE: Tests\\Support\\DevFixtureDatabaseGuard is not autoloadable, "
        . "which means this is a --no-dev install. Development fixture tools do not run here.\n");
    exit(1);
}

try {
    \Tests\Support\DevFixtureDatabaseGuard::assertCurrentEnvironmentIsADevFixture();
} catch (\RuntimeException $e) {
    fwrite(STDERR, "\n" . $e->getMessage() . "\n\n");
    exit(1);
}

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/*
 * AND A FAILURE AFTER THE BOOT MUST BE A NON-ZERO EXIT, which it was not.
 *
 * `HandleExceptions::bootstrap()` installs Laravel's own handler, which RENDERS a fatal and leaves
 * the exit status at 0. Measured: `no such table: users` printed a Symfony error block and exited
 * 0, so `execFileSync` returned normally and every caller treated a tool that had written NOTHING
 * as a tool that had set the state. This replaces that handler, after the boot so it wins, and is
 * the exit-code half of the rule this file's own summary line already follows: report what
 * happened, not what was asked for.
 */
set_exception_handler(function (\Throwable $e): void {
    fwrite(STDERR, 'FAILED: ' . get_class($e) . ': ' . $e->getMessage() . "\n"
        . '  nothing is guaranteed to have been written. ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});

[$self, $storeId, $theme, $dir, $lang, $email] = array_pad($argv, 6, null);

if (! $storeId || ! $theme || ! $dir || ! $lang || ! $email) {
    fwrite(STDERR, "usage: set-admin-preview-state.php <storeId> <light|dark> <ltr|rtl> <lang> <email>\n");
    exit(2);
}

/**
 * THE ROW IS CREATED WHEN IT IS ABSENT, AND THE SUMMARY SAYS WHICH HAPPENED.
 *
 * This used to warn on STDERR and return — while the success line at the bottom printed
 * `cust_darklayout=on` regardless. A rebuilt `p2dev.sqlite` has NO `settings` rows at all
 * (`seed-p2dev.php` seeds products, orders and categories, not settings), so every "dark" run of
 * every dashboard harness silently measured the LIGHT theme and reported it as dark: eight
 * configurations that were really four, each measured twice. Caught only when a theme PREMISE
 * assertion was added to `shoot-wsc-dashboard-live.cjs` — the same assertion the P2-01-14 ledger
 * row says had to be added for the same reason, to a different harness, a fortnight earlier.
 *
 * A warning nobody reads, next to a summary that contradicts it, is worse than no warning.
 *
 * Creating a row is correct here and nowhere else: this script exists only to put a DEV fixture
 * into a known state, and it refuses to run against anything it did not create (the caller passes
 * the sqlite path). `updateOrCreate` through Eloquent, never `DB::table()`, because `Setting` is
 * `Cachable`.
 *
 * @return string what actually happened, for the summary
 */
$write = function (string $name, string $value, User $principal) use ($storeId): string {
    /*
     * THE ROW HAS TO BE OWNED BY THE PRINCIPAL WHOSE CHROME IS BEING SET, and for the platform
     * operator that is NOT the merchant's row. Measured 2026-11-24, after a capture run produced
     * four byte-identical light/dark pairs for `/platform/analytics`:
     *
     *   layouts/app.blade.php:2-7  takes `getAdminAllSetting()` for type `admin` and
     *                              `getSuperAdminAllSetting()` for everyone else.
     *   helper.php:753             getSuperAdminAllSetting() reads
     *                              `Setting::where('created_by', $operator->id)
     *                                      ->where('store_id', $operator->current_store)`
     *                              and the operator's `current_store` is NULL, which Laravel
     *                              compiles to `store_id is null` (confirmed with ->toSql()).
     *
     * So a row written as (store_id = 1, created_by = <first admin>) is invisible to the
     * operator's layout, and every "dark" operator capture silently rendered LIGHT -- the exact
     * failure the note further down this file records happening once before, for a different
     * reason. Writing the row the principal can actually read is what fixes it, and it was proved
     * by inserting that row by hand first: both operator screens then reported
     * `data-ss-theme=dark`, `source=host`, `bg=rgb(34,36,44)`.
     *
     * A MERCHANT'S BEHAVIOUR IS UNCHANGED, deliberately: the old `created_by` was "the first
     * type-`admin` user", which for the merchant principal is that merchant, and `$storeId` is
     * still the caller's argument. Every existing harness passes a merchant e-mail.
     */
    $isOperator = \App\Policies\UserPolicy::isOperator($principal);
    $owner = $isOperator ? $principal->id : (\App\Models\User::where('type', 'admin')->value('id') ?? 1);
    $store = $isOperator ? $principal->current_store : $storeId;

    $query = Setting::where('name', $name)->where('created_by', $owner);
    $store === null ? $query->whereNull('store_id') : $query->where('store_id', $store);
    $row = $query->first();

    if (! $row) {
        Setting::create([
            'name' => $name,
            'value' => $value,
            'store_id' => $store,
            'created_by' => $owner,
        ]);

        return "{$name}={$value} (row created for created_by={$owner} store_id=" . var_export($store, true) . ')';
    }

    $row->value = $value;
    $row->save();

    return "{$name}={$value}";
};

$user = User::where('email', $email)->first();

if (! $user) {
    fwrite(STDERR, "error: no user {$email}\n");
    exit(3);
}

$written = [];
$written[] = $write('cust_darklayout', $theme === 'dark' ? 'on' : 'off', $user);
$written[] = $write('SITE_RTL', $dir === 'rtl' ? 'on' : 'off', $user);

$user->language = $lang;
$user->save();

(new Setting)->flushCache();
(new User)->flushCache();
Cache::flush();

/* THE SUMMARY REPORTS WHAT WAS WRITTEN, not what was asked for. The previous version echoed
   the ARGUMENTS, so it said `cust_darklayout=on` on a run that had written nothing at all. */
echo "store={$storeId} " . implode(' ', $written)
   . " users.language={$lang} ({$email}, type={$user->type}, current_store="
   . var_export($user->current_store, true) . ")\n";
