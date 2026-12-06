<?php

namespace Tests\Feature\Security;

use App\Models\PlanCoupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `GAP-448` — A `lockForUpdate()` ON A `Cachable` MODEL IS NOT A LOCK.
 * =================================================================================================
 *
 * **MEASURED 2026-12-06, and found by a harness disagreeing with itself.** The plan-coupon cap
 * harness raced the real `GuardsPlanActivation::recordPlanCouponRedemption()` and kept losing most
 * of its eight children to `SQLSTATE[40001] 1213 Deadlock found` — the signature of the
 * *unprotected* shape — while the identical sequence written with `DB::table()` never deadlocked
 * once in three passes. The difference was not the SQL. It was that the Eloquent version's lock was
 * **never sent**:
 *
 *     // cold cache
 *     PlanCoupon::query()->whereKey($id)->lockForUpdate()->first();
 *     //  -> select * from `plan_coupons` where `id` = ? limit 1 for update
 *
 *     // the SAME call after anything has read that row
 *     PlanCoupon::query()->whereKey($id)->first();              // warms the cache
 *     PlanCoupon::query()->whereKey($id)->lockForUpdate()->first();
 *     //  -> NO QUERY AT ALL
 *
 * The caching package builds its cache key from the query's wheres, columns, limits and eager
 * loads. **The lock clause is not part of the key**, so a locking read and a plain read of the same
 * row are the same cache entry — and the locking one is served from the entry the plain one left
 * behind. Nothing errors, nothing warns, and the code reads as locked.
 *
 * **WHY THAT IS WORSE THAN AN ABSENT LOCK.** An author who writes `lockForUpdate()` has decided
 * that a concurrent writer must wait. Every assertion they then write passes, because the FIGURES
 * are right whenever the race does not happen — and a Feature test cannot make it happen, since
 * `lockForUpdate()` compiles to nothing on SQLite, which is single-writer. So the guard is absent in
 * production, present in the source, and invisible to the suite. This file is the ratchet that was
 * missing, and the engine-level evidence is
 * `tests/Support/Security/bin/verify-plan-coupon-redemption-cap-on-mysql.php`.
 *
 * **THE CENSUS, AND IT IS A SAFE SET.** `CLAUDE.md` §3: a list of dangerous spellings is always
 * short by the one nobody thought of. So every `lockForUpdate()` in `app/` must be SAFE by one of
 * three structural properties — it goes through `DB::table()`, which never reaches the model layer;
 * or it carries `disableCache()` / `withoutCache()`; or the model it locks is not `Cachable` — and
 * anything else is a defect by default. 40 sites, 8 of which were unsafe when this was written and
 * all 8 fixed in the same change.
 *
 * **WHICH 8 MATTERS, because the good news is as measurable as the bad.** The money paths were
 * already safe, and not by luck: `StoreWallet`, `StoreWithdrawal` and `MarketingContactState` are
 * among the models this project deliberately keeps OUT of the cache (`CLAUDE.md` §1's exception
 * list), and `store_order_financials` is locked through `DB::table()`. The unsafe eight were the
 * three `User` deletion-blocker locks, the three in `StoreCurrencyConversionService` — which
 * rewrites every price in a store, so an unlocked read there is one concurrent write away from
 * converting a price twice — and the two cart/wishlist locks in `VariantRemovalPolicy`.
 */
class LockForUpdateSurvivesTheModelCacheTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    /**
     * Sites whose lock is NOT made real by one of the three structural properties.
     *
     * Empty, and it is meant to stay empty. An entry here is a lock that is not taken, so it needs
     * a reason naming why that is acceptable — which, for a lock, is a hard thing to write.
     *
     * @var array<string, string>
     */
    private const DECLARED_UNSAFE_LOCKS = [];

    /**
     * THE PREMISE, IN BOTH DIRECTIONS, ON THE SUITE'S OWN ENGINE.
     *
     * SQLite's grammar omits the lock clause entirely, so this cannot assert that `for update` is
     * sent. It asserts the thing that actually matters and that IS engine-independent: whether a
     * query is executed at all. A lock that executes no statement cannot lock on any engine.
     */
    public function test_a_cachable_models_lock_is_swallowed_by_a_warm_cache_and_disable_cache_restores_it(): void
    {
        config(['laravel-model-caching.disabled' => false]);

        $coupon = PlanCoupon::create([
            'name' => 'cache lock premise', 'code' => 'LOCKCACHE', 'discount' => 10, 'limit' => '2',
        ]);

        /* Warm the cache exactly as the product does: something reads the row before the lock. */
        PlanCoupon::query()->whereKey($coupon->id)->first();

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        PlanCoupon::query()->whereKey($coupon->id)->lockForUpdate()->first();

        $this->assertSame([], $statements, implode("\n", [
            'A `lockForUpdate()` on a warm `Cachable` model executed a statement, so the package has '
            . 'started including the lock clause in its cache key.',
            'THAT WOULD BE GOOD NEWS and it still fails this test on purpose: the whole of GAP-448 '
            . 'rests on this measurement, and the eight `disableCache()` calls it added are '
            . 'justified by it. Re-measure, then decide whether they are still needed -- do not '
            . 'delete this assertion to make the suite quiet.',
            'statements: ' . json_encode($statements),
        ]));

        $statements = [];

        PlanCoupon::disableCache()->whereKey($coupon->id)->lockForUpdate()->first();

        $this->assertCount(1, $statements, 'with `disableCache()` the read must reach the database, '
            . 'because that is the only way the lock can be taken. If this is 0, the fix in every '
            . 'one of the eight sites below is inert.');
        $this->assertStringContainsString('plan_coupons', $statements[0]);
    }

    public function test_every_lock_in_first_party_code_is_made_real_by_one_of_the_three_safe_shapes(): void
    {
        $unsafe = [];
        $sites = 0;

        foreach ($this->firstPartyPhpFiles() as $relativePath) {
            $code = $this->sourceWithoutComments($relativePath);
            $offset = 0;

            while (($position = strpos($code, 'lockForUpdate', $offset)) !== false) {
                $offset = $position + 1;
                $sites++;

                $statement = $this->statementEndingAt($code, $position);
                $line = substr_count(substr($code, 0, $position), "\n") + 1;
                $site = $relativePath . ':' . $line;

                if (str_contains($statement, 'DB::table(')
                    || str_contains($statement, 'disableCache(')
                    || str_contains($statement, 'withoutCache(')) {
                    continue;
                }

                foreach ($this->cachableModelsIn($statement) as $model) {
                    $unsafe[$site] = $model . ' is Cachable and the lock is neither through '
                        . 'disableCache() nor DB::table()';
                }
            }
        }

        $this->assertGreaterThan(30, $sites, 'the census found almost no lock sites, so the '
            . 'comparison below would be vacuous -- the recogniser, not the codebase, is the likely '
            . 'cause (40 sites when this was written).');

        ksort($unsafe);
        $declared = self::DECLARED_UNSAFE_LOCKS;
        ksort($declared);

        $this->assertSame($declared, $unsafe, implode("\n", [
            'These `lockForUpdate()` calls are on `Cachable` models without `disableCache()`, so on '
            . 'a warm cache they execute NO STATEMENT and take NO LOCK (GAP-448, measured).',
            'The fix is one call: `Model::disableCache()->…->lockForUpdate()`. It is not optional '
            . 'and it is not a performance question -- an unlocked read where the author asked for '
            . 'a lock is a race the code says cannot happen.',
            'If a site genuinely does not need its lock, DELETE the lock rather than declaring it '
            . 'here: a lock nobody relies on is a line that misleads the next reader.',
        ]));
    }

    /**
     * THE MONEY PATHS WERE SAFE, AND THIS SAYS SO IN A WAY THAT CANNOT DECAY.
     *
     * If `StoreWallet` or `StoreWithdrawal` ever becomes `Cachable`, every wallet and withdrawal
     * lock in this application stops being a lock -- silently, with no diff anywhere near them.
     * This is the tripwire for that, and it is a cheaper statement of the same thing as the census.
     */
    public function test_the_wallet_and_withdrawal_models_the_money_locks_rest_on_are_not_cachable(): void
    {
        foreach (['StoreWallet', 'StoreWithdrawal', 'StoreWalletTransaction'] as $model) {
            $this->assertNotContains(
                $model,
                $this->cachableModelNames(),
                "{$model} has become Cachable. Every `lockForUpdate()` on it is now swallowed by a "
                . 'warm model cache (GAP-448), which includes the merchant wallet and withdrawal '
                . 'locks in StoreFinanceController, OrderFinancialService, OrderEntitlementReversal '
                . 'and StoreWalletProvisioning. Either revert that, or add `disableCache()` to '
                . 'every one of those locks in the same change.'
            );
        }
    }

    /** @return string[] relative paths of every first-party PHP file */
    private function firstPartyPhpFiles(): array
    {
        $root = base_path();
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The statement a `lockForUpdate` at $position belongs to: back to the nearest `;` or `{`.
     *
     * A deliberately blunt recogniser, and the direction of its bluntness is stated: it can take
     * MORE text than the statement, never less, so it can only ever mistake an unsafe site for a
     * safe one if a `disableCache()` happens to sit in the same statement -- which is itself the
     * safe shape. It cannot miss a `disableCache()` that is there.
     */
    private function statementEndingAt(string $code, int $position): string
    {
        $head = substr($code, 0, $position);
        $cut = max((int) strrpos($head, ';'), (int) strrpos($head, '{'));

        return substr($code, $cut, $position - $cut);
    }

    /** @return string[] the Cachable model class names named in a statement */
    private function cachableModelsIn(string $statement): array
    {
        preg_match_all('/([A-Z][A-Za-z0-9_]*)::/', $statement, $matches);

        return array_values(array_intersect(array_unique($matches[1]), $this->cachableModelNames()));
    }

    /**
     * The `Cachable` models, read from `app/Models/` rather than listed here.
     *
     * Listing them would be a second copy of `CLAUDE.md` §1's census, which that file's own
     * paragraph forbids: *"DO NOT RESTATE THIS FIGURE ELSEWHERE"*. Reading the directory also means
     * a model that BECOMES Cachable is picked up with no edit here.
     *
     * @return string[]
     */
    private function cachableModelNames(): array
    {
        static $names = null;

        if ($names !== null) {
            return $names;
        }

        $names = [];

        foreach (glob(base_path('app/Models/*.php')) ?: [] as $path) {
            $relative = ltrim(str_replace(base_path(), '', $path), '/');

            if (preg_match('/\buse\s+[^;]*\bCachable\b/', $this->sourceWithoutComments($relative)) === 1) {
                $names[] = basename($path, '.php');
            }
        }

        sort($names);

        return $names;
    }
}
