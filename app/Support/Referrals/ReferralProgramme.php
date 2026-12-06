<?php

namespace App\Support\Referrals;

use App\Models\Customer;
use App\Scopes\StoreScope;
use Illuminate\Support\Facades\DB;

/**
 * `MKT-005` — THE REFERRAL JOURNEY, which is the half `ReferralRewards` deliberately does not own.
 * =================================================================================================
 *
 * {@see ReferralRewards} is the MONEY: the rule, the grant, the reversal, the ledger. It was built
 * to be exactly that and its own docblock is explicit about what it leaves out. What nobody had
 * built is the journey around it, and without that journey the money path can never fire:
 *
 *   - a shopper had **no way to see their own referral link**. The code exists in a column and is
 *     printed on no screen in this application, so the only way to refer anybody was to be told
 *     your own six-digit number by somebody with database access;
 *   - **attribution on signup was taken from request input with no store predicate**, so a code
 *     belonging to another merchant's shopper was stored as this shopper's referrer — permanently,
 *     and it can never pay, because the grant-time predicate (correctly) states the store;
 *   - a merchant had **no view of their programme at all**: no referred-customer count, no total
 *     granted, no total reversed. The vendored module's own screens exist only where the module is
 *     installed and show the module's own reading.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY QUESTION HERE IS ASKED PER STORE, AND THAT IS THE DEFECT CLASS THIS FILE IS ABOUT
 * -------------------------------------------------------------------------------------------------
 *
 * `Customer` IS in `config/tenancy.php`'s `scoped_models`, and that is exactly why the existing
 * cross-tenant reads looked safe. `StoreScope::resolveTenant()` reads the DEFAULT guard, which on a
 * storefront request is `web` with nobody in it, so the scope resolves no tenant and
 * `null_tenant => 'open'` adds **no predicate at all**. A six-digit code therefore matched across
 * every tenant on the platform. So every read in this class states its store explicitly and several
 * also drop the scope with `withoutGlobalScope(StoreScope::class)`, so that the predicate is the
 * written one rather than whichever tenant happened to resolve.
 *
 * -------------------------------------------------------------------------------------------------
 * POLICY DECISIONS
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A CODE IS ISSUED ON DEMAND AND NEVER CHANGES.** A shopper who has none gets one the first
 *    time they look at the panel, rather than only at registration. Registration-time issuance is
 *    gated on `module_is_active('ProductAffiliate')`, which depends on the store owner's PLAN, so
 *    every shopper who registered while that module was outside the plan has no code for ever —
 *    and a merchant who upgrades would find their existing customers unable to refer anybody.
 *    Issuing on demand repairs that without touching anybody's existing code.
 *
 * 2. **A CODE IS UNIQUE WITHIN A STORE AND NOT ACROSS THE PLATFORM.** The existing issuer checks
 *    `Customer::where('affiliate_code', $code)->exists()` with no store predicate, which under a
 *    resolved tenant is a per-store check and under none is a global one — i.e. it is whichever the
 *    request happens to make it. Per store is the right question, because every read of a code is
 *    per store, and a global uniqueness check across a large platform would eventually exhaust a
 *    six-digit space for everybody. {@see self::issueCodeFor()} states the store and retries.
 *
 * 3. **AN UNRESOLVABLE INBOUND CODE IS DROPPED, NOT STORED.** A referral code that names nobody in
 *    THIS store is stored as {@see self::NO_CODE} rather than kept as typed. Keeping it would write
 *    an attribution that can never pay and would show in no report, which is worse than no
 *    attribution: a shopper and a referrer both believe a referral happened.
 *
 * 4. **SELF-REFERRAL IS REFUSED AT ATTRIBUTION TIME TOO**, not only at grant time. The grant-time
 *    check exists and holds; refusing earlier means the shopper's record never claims a referral
 *    that will never pay.
 *
 * 5. **THE PANEL IS SHOWN ONLY WHERE THE PROGRAMME CAN ACTUALLY PAY.** {@see self::enabledFor()}
 *    requires the substrate AND a merchant rule that rewards something. A referral link offered by
 *    a store with no rule is an invitation to work for nothing.
 *
 * NO NEW TABLE AND NO NEW MODEL, for the reasons `ReferralRewards` sets out at length: the tables
 * are vendored-owned, a first-party Eloquent model over them would be a second authority for the
 * same rows, and the vendored models are not reliably autoloadable here. `customers` is reached
 * through its existing first-party model because it is `Cachable` and a raw write would leave later
 * Eloquent reads serving the pre-write row.
 *
 * @see \App\Support\Referrals\ReferralRewards  the money half
 */
final class ReferralProgramme
{
    /** The column's "no referrer" value, as `ReferralRewards` reads it. */
    public const NO_CODE = 0;

    private const CODE_MIN = 100000;

    private const CODE_MAX = 999999;

    /** Enough attempts that exhaustion is a real condition rather than bad luck. */
    private const ISSUE_ATTEMPTS = 25;

    /** How many ledger rows one merchant summary reads. See {@see self::summaryFor()}. */
    private const SUMMARY_SCAN_LIMIT = 2000;

    private function __construct()
    {
    }

    /**
     * Can this store's programme actually pay anybody?
     *
     * THE SUBSTRATE AND THE RULE, BOTH. `ReferralRewards::available()` answers the first and
     * `rewardRule()` the second; a store with the tables and no enabled rule rewards nothing, so a
     * surface that showed a link on the strength of the tables alone would be inviting shoppers to
     * refer friends for no reward.
     */
    public static function enabledFor(int $storeId): bool
    {
        return $storeId > 0
            && ReferralRewards::available()
            && ReferralRewards::rewardRule($storeId) !== null;
    }

    /**
     * This shopper's own referral code, issuing one if they have none.
     *
     * Returns null when the programme cannot pay (so nothing is issued to nobody's benefit) or when
     * a code could not be issued. Never throws: this is called from a storefront page render.
     */
    public static function codeFor(int $storeId, int $customerId): ?int
    {
        if (! self::enabledFor($storeId)) {
            return null;
        }

        try {
            $customer = self::customerInStore($storeId, $customerId);

            if ($customer === null) {
                return null;
            }

            $existing = (int) ($customer->affiliate_code ?? 0);

            if ($existing > 0) {
                return $existing;
            }

            return self::issueCodeFor($storeId, $customer);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Issue a fresh code, unique within this store.
     *
     * WRITTEN THROUGH ELOQUENT. `Customer` is `Cachable`, and CLAUDE.md measures the difference in
     * both directions: a `DB::table()` write leaves later Eloquent reads -- route-model binding
     * included -- serving the pre-write row. A shopper would see their panel issue a code and then
     * show none.
     *
     * UNIQUE WITHIN THE STORE, which is policy decision 2 and is the predicate the existing issuer
     * leaves to chance. Exhaustion returns null rather than looping or colliding.
     */
    private static function issueCodeFor(int $storeId, Customer $customer): ?int
    {
        for ($attempt = 0; $attempt < self::ISSUE_ATTEMPTS; $attempt++) {
            $code = random_int(self::CODE_MIN, self::CODE_MAX);

            $taken = Customer::withoutGlobalScope(StoreScope::class)
                ->where('customers.store_id', $storeId)
                ->where('customers.affiliate_code', $code)
                ->exists();

            if ($taken) {
                continue;
            }

            $customer->affiliate_code = $code;
            $customer->save();

            return $code;
        }

        return null;
    }

    /**
     * THE REFERRER AN INBOUND CODE NAMES IN THIS STORE, or null.
     *
     * `$rawCode` IS REQUEST INPUT and is treated as such: parsed with `FILTER_VALIDATE_INT` rather
     * than `is_numeric` (which accepts `1e3` and leading whitespace), range-checked, and then looked
     * up with the store stated and the global scope dropped, because on a storefront request that
     * scope resolves no tenant and adds no predicate.
     *
     * `$excludeCustomerId` IS THE SELF-REFERRAL REFUSAL. Policy decision 4.
     */
    public static function resolveReferrer(int $storeId, $rawCode, ?int $excludeCustomerId = null): ?Customer
    {
        $code = self::parseCode($rawCode);

        if ($code === null || $storeId <= 0) {
            return null;
        }

        $referrer = Customer::withoutGlobalScope(StoreScope::class)
            ->where('customers.store_id', $storeId)
            ->where('customers.affiliate_code', $code)
            ->first();

        if ($referrer === null) {
            return null;
        }

        if ($excludeCustomerId !== null && (int) $referrer->id === $excludeCustomerId) {
            return null;
        }

        return $referrer;
    }

    /**
     * What a registering shopper's `used_affiliate_code` should be set to.
     *
     * {@see self::NO_CODE} for anything that does not resolve to another shopper of THIS store --
     * policy decision 3. The value is deliberately an int and never the raw string: the column is an
     * `integer`, and `customers.used_affiliate_code` is currently written as `$request->ref_code ??
     * ''`, whose empty string survives only because
     * `config('database.connections.mysql.strict')` is false. In strict mode that write is error
     * 1366 on every referral-less registration, which `ReferralRewards`'s docblock records as a
     * latent dependency; this returns `0` and does not have that dependency.
     */
    public static function attributionFor(int $storeId, $rawCode, ?int $excludeCustomerId = null): int
    {
        $referrer = self::resolveReferrer($storeId, $rawCode, $excludeCustomerId);

        return $referrer === null ? self::NO_CODE : (int) $referrer->affiliate_code;
    }

    /**
     * THE LINK A SHOPPER SHARES.
     *
     * THE PARAMETER NAMES ARE THE ROUTE'S OWN AND THE FIRST DRAFT INVENTED BOTH OF THEM. It read
     * `['slug' => $storeSlug, 'ref' => $code]`, and `customer.register` is declared
     * `{storeSlug?}/register/{ref_id?}` -- so Laravel, finding neither name among the route's
     * parameters, appended both as a QUERY STRING to a URL with no store segment at all. The
     * generated link was `/register?slug=...&ref=...`, which resolves to no store and carries no
     * code the handler reads, i.e. every referral link would have been dead on arrival while
     * `linkFor()` returned a plausible-looking string. `ReferralProgrammeServiceTest` pins the
     * generated path.
     */
    public static function linkFor(string $storeSlug, int $code): string
    {
        return route('customer.register', ['storeSlug' => $storeSlug, 'ref_id' => $code]);
    }

    /**
     * WHAT ONE SHOPPER'S REFERRALS HAVE DONE, for their own panel.
     *
     * @return array{signed_up: int, rewarded: int, earned: float, balance: float}
     */
    public static function resultsFor(int $storeId, int $customerId): array
    {
        $empty = ['signed_up' => 0, 'rewarded' => 0, 'earned' => 0.0, 'balance' => 0.0];

        if (! self::enabledFor($storeId)) {
            return $empty;
        }

        try {
            $customer = self::customerInStore($storeId, $customerId);

            if ($customer === null) {
                return $empty;
            }

            $code = (int) ($customer->affiliate_code ?? 0);

            if ($code <= 0) {
                return $empty;
            }

            /*
             * THE SIGN-UP COUNT IS A COUNT OF CUSTOMERS OF THIS STORE, not of attribution rows:
             * `used_affiliate_code` is where attribution lives and the predicate names both the
             * store and the code. The scope is dropped for the reason this class exists.
             */
            $signedUp = Customer::withoutGlobalScope(StoreScope::class)
                ->where('customers.store_id', $storeId)
                ->where('customers.used_affiliate_code', $code)
                ->where('customers.id', '!=', $customer->id)
                ->count();

            /*
             * AND THE MONEY COMES FROM THE LEDGER AND NEVER FROM THE BALANCE COLUMN. The balance is
             * a running figure the vendored payout path also debits, so it answers "what can I
             * withdraw" and not "what have I earned". Both are shown, separately, because a shopper
             * whose payout was approved would otherwise read their programme as having stopped
             * working.
             *
             * THE REFERRER IS NAMED BY `affiliate_code` AND NOT BY A CUSTOMER ID, and that is the
             * table's shape rather than a choice: `affiliate_transactions` carries `company_id`
             * (the BUYER), `order_id`, `final_price`, `commission` (the RATE) and `affiliate_code`
             * (the code that was used). There is no referrer id column and no stored amount at all
             * -- which is also why the amount is recomputed here through
             * {@see ReferralRewards::commissionOn()}, the one place that arithmetic lives, rather
             * than summed from a column that does not exist. A first draft of this method read
             * `user_id` and `commission_amount`; both are inventions, and against SQLite they would
             * have thrown rather than quietly answered zero.
             *
             * SUMMED IN PHP OVER A BOUNDED READ. The product of two columns is not a portable SQL
             * expression here -- a `selectRaw` would land in `BuilderRawQueryVisibilityTest`'s
             * blind spot for no benefit -- and the rows are one per rewarded order for one shopper.
             */
            $rows = DB::table('affiliate_transactions')
                ->where('store_id', $storeId)
                ->where('affiliate_code', $code)
                ->get(['final_price', 'commission']);

            $earned = 0.0;

            foreach ($rows as $row) {
                $earned += ReferralRewards::commissionOn(
                    (float) ($row->final_price ?? 0),
                    (float) ($row->commission ?? 0)
                );
            }

            $rewarded = $rows->count();

            return [
                'signed_up' => $signedUp,
                'rewarded' => $rewarded,
                'earned' => round($earned, 2),
                'balance' => round((float) ($customer->commission_amount ?? 0), 2),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }

    /**
     * THE MERCHANT'S VIEW OF THEIR OWN PROGRAMME.
     *
     * @return array{enabled: bool, percentage: ?float, minimum_payout: ?float, referrers: int, referred: int, rewards: int, granted: float, granted_is_partial: bool, reversed: float, reversals: int, substrate: bool}
     */
    public static function summaryFor(int $storeId): array
    {
        $rule = $storeId > 0 && ReferralRewards::available() ? ReferralRewards::rewardRule($storeId) : null;

        $summary = [
            'enabled' => $rule !== null,
            'percentage' => $rule === null ? null : $rule['percentage'],
            'minimum_payout' => $rule === null ? null : $rule['minimum_payout'],
            'referrers' => 0,
            'referred' => 0,
            'rewards' => 0,
            'granted' => 0.0,
            'granted_is_partial' => false,
            'reversed' => 0.0,
            'reversals' => 0,
            'substrate' => ReferralRewards::available(),
        ];

        if ($storeId <= 0 || ! ReferralRewards::available()) {
            return $summary;
        }

        try {
            $summary['referrers'] = Customer::withoutGlobalScope(StoreScope::class)
                ->where('customers.store_id', $storeId)
                ->where('customers.affiliate_code', '>', 0)
                ->count();

            $summary['referred'] = Customer::withoutGlobalScope(StoreScope::class)
                ->where('customers.store_id', $storeId)
                ->where('customers.used_affiliate_code', '>', 0)
                ->count();

            $summary['rewards'] = (int) DB::table('affiliate_transactions')
                ->where('store_id', $storeId)
                ->count();

            /*
             * GRANTED IS RECOMPUTED FROM THE LEDGER'S OWN TWO COLUMNS, through the one place that
             * arithmetic lives. See {@see self::resultsFor()} for why there is no amount column to
             * sum, and why this is a bounded read summed in PHP rather than a raw projection.
             *
             * THE SCAN IS CAPPED. A store with a very long history must not turn one screen into a
             * full-table walk; past the cap the figure is reported as being of the newest rows,
             * which the view says in words. A `selectRaw` product would have been exact and
             * unbounded, and would have added a dynamic raw site to a census for a figure that is
             * decoration on a merchant's dashboard.
             */
            $ledger = DB::table('affiliate_transactions')
                ->where('store_id', $storeId)
                ->orderByDesc('id')
                ->limit(self::SUMMARY_SCAN_LIMIT)
                ->get(['final_price', 'commission']);

            $granted = 0.0;

            foreach ($ledger as $row) {
                $granted += ReferralRewards::commissionOn(
                    (float) ($row->final_price ?? 0),
                    (float) ($row->commission ?? 0)
                );
            }

            $summary['granted'] = round($granted, 2);
            $summary['granted_is_partial'] = $summary['rewards'] > self::SUMMARY_SCAN_LIMIT;

            /*
             * REVERSALS ARE A COUNT AND NOT A TOTAL, and the reason is the architecture rather than
             * laziness. `ReferralRewards::reverse()` keeps the ledger row and records the reversal
             * in `audit_logs`, where the amount lives inside a JSON `details` column -- summing
             * that portably across MySQL and SQLite needs a raw JSON expression, which is precisely
             * the dynamic raw site a census exists to make somebody justify. A COUNT is exact,
             * indexed, and answers the question a merchant actually asks of this screen ("is
             * anything being taken back?"); the amounts are in the audit trail, which is where a
             * reconciliation belongs.
             */
            $summary['reversed'] = 0.0;
            $summary['reversals'] = self::reversalCountFor($storeId);
        } catch (\Throwable $e) {
            report($e);
        }

        return $summary;
    }

    /** The reversal count, which `audit_logs` can answer exactly. */
    public static function reversalCountFor(int $storeId): int
    {
        if ($storeId <= 0 || ! ReferralRewards::available()) {
            return 0;
        }

        try {
            return (int) DB::table('audit_logs')
                ->where('action', ReferralRewards::REVERSED)
                ->where('store_id', $storeId)
                ->count();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** @return list<object> the most recent reward rows of one store, newest first */
    public static function recentRewards(int $storeId, int $limit = 20): array
    {
        if ($storeId <= 0 || ! ReferralRewards::available()) {
            return [];
        }

        try {
            return DB::table('affiliate_transactions')
                ->where('store_id', $storeId)
                ->orderByDesc('id')
                ->limit(max(1, min(100, $limit)))
                ->get()
                ->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * THE SHOPPER, READ UNDER THE STORE, WITH THE SCOPE DROPPED.
     *
     * `disableCache()` is NOT used here and the omission is deliberate: this reads a row in order to
     * WRITE a code to it through the same model, and the write flushes. A cached read followed by an
     * Eloquent write is the safe direction; it is the raw write followed by an Eloquent read that
     * CLAUDE.md measures as stale.
     */
    private static function customerInStore(int $storeId, int $customerId): ?Customer
    {
        if ($storeId <= 0 || $customerId <= 0) {
            return null;
        }

        return Customer::withoutGlobalScope(StoreScope::class)
            ->where('customers.store_id', $storeId)
            ->where('customers.id', $customerId)
            ->first();
    }

    /**
     * `FILTER_VALIDATE_INT`, NOT `is_numeric`. The project skill's rule: `is_numeric` accepts
     * `'1e3'`, `' 12'` and `'0x1A'` on some paths, and a code is an exact six-digit integer.
     */
    private static function parseCode($raw): ?int
    {
        if (is_int($raw)) {
            $code = $raw;
        } else {
            if (! is_string($raw) && ! is_float($raw)) {
                return null;
            }

            $parsed = filter_var(trim((string) $raw), FILTER_VALIDATE_INT);

            if ($parsed === false) {
                return null;
            }

            $code = $parsed;
        }

        return ($code >= self::CODE_MIN && $code <= self::CODE_MAX) ? $code : null;
    }
}
