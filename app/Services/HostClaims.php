<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which store HOLDS a host?  P1-SEC-29.
 *
 * The storefront answers a request by looking its host up in `settings`: a row named `domains` (a custom domain) or `subdomain` whose
 * value is the host, belonging to a store that has the matching flag (`enable_domain` / `enable_subdomain`) on. Before this class the
 * lookup was `Setting::where('name', 'domains')->where('value', $host)->first()` -- no store predicate, no ORDER BY -- and nothing kept
 * a host unique, so the row with the lowest id of ANY tenant won: a merchant whose rows pre-dated a victim's could save the victim's
 * host as their own and be served in its place (EXECUTED, P1-SEC-29).
 *
 * WRITE. A store cannot save, or switch on, a host that ANOTHER store holds. "Holds" is the row AND that store's own flag, in either
 * name -- the two names are one namespace because the lookup tries `subdomain` first, then `domains`. A host a store has switched off
 * is free; it is then held by whoever took it, and the first store cannot take it back while it is. The check lives in the `Setting`
 * model's `saving` event so that every Eloquent writer -- the generic web handlers, ThemeSettings, and any vendored module that saves
 * through the host model -- passes through it; a raw `DB::table('settings')` write does not (none of those writes these names).
 *
 * READ. row() returns the row only when its store has the flag on, so a duplicate that is ALREADY in the data (the repository cannot see
 * the live table: P1-OWN-11) resolves to the store that is actually serving the host and not to a stale row with a lower id. Among
 * several enabled holders the lowest id wins, which is what the old `->first()` did.
 *
 * Comparison is case-insensitive and ignores `www.`, as the lookups do (they lower-case the request host and strip `www.`), and MySQL's
 * collation does for the stored value.
 *
 * WHICH WRITE IS A CLAIM is decided by the engine that answers the lookups, not by PHP. The lookups compare names and the flag value in
 * SQL under utf8mb4_unicode_ci, which is case-, accent- and PAD-SPACE-insensitive and ignores some control bytes, so on MySQL `dómains` IS
 * the stored `domains` row, `enablé_domain` IS the flag and a flag value of `ón` IS 'on' -- and a PHP `=== 'domains'` let an owner post
 * them and rewrite the real rows past this hook (review of the first fix; EXECUTED on MySQL 8.0.46:
 * tests/Support/Security/bin/verify-host-claims-on-mysql.php; SQLite compares bytes, so the suite cannot show it). A name or value that is
 * plain printable ASCII can only fold by case and by surrounding spaces -- that script measures, on the server it runs against, that no
 * such character is ignorable, that two of them are equal only as a case pair and that no two equal one -- so those take the PHP path;
 * anything else is put to the engine. The name is judged as it will be STORED (cut to the column's 255 characters).
 *
 * Six host lookups in app/ go through row(). THE SEVENTH -- in the vendored ThemeCustomizer module's view composer, which cannot be
 * edited (P1-SEC-31) -- now applies the same predicate without being edited: `HostRowClaimScope` is a global scope on `App\Models\Setting`
 * that recognises the host question (`name` = one of the two names AND a `value` predicate) and narrows the query through
 * `enabledHolderExists()` below, so all seven are one rule. That class carries why the three other seams considered cannot close it.
 * This class itself reads through `DB::table()`, so the definition of a claim is not constrained by its own rule.
 */
final class HostClaims
{
    /** the two names that hold a host, and the flag that switches each on */
    private const FLAGS = ['domains' => 'enable_domain', 'subdomain' => 'enable_subdomain'];

    /**
     * P1-SEC-32 (a) and (b), under owner decision D-07: "Platform-owned hosts and system labels are
     * reserved."
     *
     * THE LABELS. RFC 2142's mailbox names plus the hosting-panel set every control panel creates by
     * default. The list is a CONVENTION, not a business policy -- it is the set whose capture would
     * take over the platform's own mail, panel or API rather than merely look confusing -- so it is
     * settled here and recorded rather than put back to the owner, and the owner can amend it in one
     * place. It is deliberately SHORT: a long list refuses legitimate merchant names (`shop`, `store`,
     * `my`) for no security gain, and every entry below is one the platform or its host either already
     * answers or would answer after any ordinary panel install.
     *
     * WHAT A RESERVED LABEL MEANS HERE. Only under the PLATFORM's own registrable host. `admin.acme.com`
     * is Acme's business; `admin.<APP_URL host>` is the platform's. A merchant's own custom domain is
     * not inspected for these labels at all, which is why this is a reservation and not a blocklist.
     */
    public const RESERVED_LABELS = [
        'www', 'admin', 'api', 'app', 'mail', 'smtp', 'imap', 'pop', 'pop3', 'ftp', 'sftp',
        'ns', 'ns1', 'ns2', 'mx', 'cpanel', 'whm', 'webmail', 'webdisk', 'autodiscover',
        'autoconfig', 'cdn', 'static', 'assets', 'status', 'billing', 'account', 'accounts',
        'login', 'auth', 'sso', 'support', 'help', 'abuse', 'postmaster', 'hostmaster',
        'webmaster', 'security', 'noc', 'test', 'staging', 'dev', 'localhost',
    ];

    /**
     * the length of `settings.name` in the migration (database/migrations/2023_12_11_100148_create_settings_table.php: a plain string() column). The migrations are not the schema:
     * StoredPathPolicy reads the live width from information_schema and passes it to asStored(); this is what the host-claim rule, which does not, assumes.
     */
    public const NAME_LENGTH = 255;

    /**
     * The bare host a stored or posted value means. It reads a value the way the hosting-panel block of ThemeSettings does (trim `/`,
     * prefix `http://` when there is no scheme, parse_url's host) so the early check and the panel agree on EVERY spelling -- a leading
     * slash, several `@`, a port, a query -- and then drops the root dot (`shop.example.` is the DNS name `shop.example`; Symfony accepts
     * it as a Host) and `www.`. A value parse_url cannot read falls back to cutting at the first `/ ? #`, user-info and port.
     */
    public static function normalise(string $host): string
    {
        $host = strtolower(trim($host));
        $trimmed = trim($host, '/');
        $parts = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#', $trimmed) ? $trimmed : 'http://' . $trimmed);

        if (is_array($parts) && isset($parts['host']) && $parts['host'] !== '') {
            $host = $parts['host'];
        } else {
            $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host) ?? $host;
            $host = preg_split('#[/?\#]#', $host, 2)[0];
            $host = preg_replace('#^[^@]*@#', '', $host) ?? $host;
            $host = preg_replace('#:\d*$#', '', $host) ?? $host;
        }

        return rtrim(str_replace('www.', '', $host), '.');
    }

    /**
     * The flag that switches `$name` on, or null when `$name` does not hold a host.
     *
     * THE SINGLE STATEMENT OF THE MAPPING, exposed because `HostRowClaimScope` needs it to decide
     * whether a query is asking the host question. A second copy of this list in that class would
     * be the duplicated-figure hazard in table form: a name added here and not there would be
     * governed by `row()` and bypassed by the scope, which is the exact split `P1-SEC-31` is.
     */
    public static function flagFor(string $name): ?string
    {
        return self::FLAGS[$name] ?? null;
    }

    /**
     * ONLY A ROW WHOSE OWN STORE HAS THE FLAG ON -- as a `whereExists` callback, for any builder.
     *
     * Factored out of `row()` so that the SEVENTH host lookup -- the vendored ThemeCustomizer
     * composer's, intercepted by `HostRowClaimScope` on the `Setting` model -- applies the
     * identical predicate rather than a second copy of it. `$table` is a parameter because the
     * scope runs against the Eloquent model's own table name while `row()` names `settings`
     * directly; everything else is the same statement.
     *
     * TWO THINGS ABOUT ITS SHAPE ARE LOAD-BEARING, AND BOTH WERE LEARNED BY REDDENING A CENSUS.
     *
     *   IT RETURNS A CALLBACK rather than taking the query. Written as
     *   `constrainToEnabledHolder($query, ...)` it split `row()`'s single chained statement in two,
     *   and `ServiceLayerRawQueryInventoryTest` -- which recognises a statement by its `DB::table(`
     *   entry point and then asks whether that statement names `store_id` -- reported `row()` as a
     *   raw statement with no tenant term at all.
     *
     *   AND THE CALLER NAMES THE COLUMN, which is why this takes `settings.store_id` and not
     *   `settings`. With the table name alone, the `store_id` appeared only INSIDE this method and
     *   `row()`'s statement still read as store-less to that census and to the per-table one. The
     *   predicate was no weaker in either arrangement -- the CENSUS could no longer see it, which
     *   is precisely the read-then-compare hazard those censuses record elsewhere, arriving in the
     *   code that was trying to share a predicate. A figure that stops being visible is a figure
     *   that stops being checked, so the join column is written where the statement is.
     */
    public static function enabledHolderExists(string $storeIdColumn, string $flag): \Closure
    {
        return function ($q) use ($storeIdColumn, $flag) {
            $q->select(DB::raw(1))
                ->from('settings as f')
                ->whereColumn('f.store_id', $storeIdColumn)
                ->where('f.name', $flag)
                ->where('f.value', 'on');
        };
    }

    /** The row that makes `$host` this store's, when its store has the matching flag on; null otherwise. A stdClass (properties as the columns). */
    public static function row(string $name, string $host): ?object
    {
        $flag = self::FLAGS[$name];
        $host = rtrim($host, '.');   // the root dot: `shop.example.` is the DNS name `shop.example`

        return DB::table('settings')
            ->where('settings.name', $name)
            ->where('settings.value', $host)
            ->whereExists(self::enabledHolderExists('settings.store_id', $flag))
            ->orderBy('settings.id')
            ->first();
    }

    /** Does a store OTHER than `$exceptStoreId` hold `$host` (a row in either name, with its own flag on)? */
    public static function heldByAnotherStore(string $host, $exceptStoreId = null): bool
    {
        $wanted = self::normalise($host);

        if ($wanted === '') {
            return false;
        }

        $query = DB::table('settings')
            ->whereNotNull('settings.store_id')
            ->whereIn(DB::raw('LOWER(TRIM(settings.name))'), array_keys(self::FLAGS))
            ->whereRaw("REPLACE(LOWER(TRIM(settings.value)), 'www.', '') = ?", [$wanted])
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('settings as f')
                    ->whereColumn('f.store_id', 'settings.store_id')
                    ->where('f.value', 'on')
                    ->whereRaw("LOWER(TRIM(f.name)) = CASE LOWER(TRIM(settings.name)) WHEN 'domains' THEN 'enable_domain' ELSE 'enable_subdomain' END");
            });

        if ($exceptStoreId !== null && $exceptStoreId !== '') {
            $query->where('settings.store_id', '<>', $exceptStoreId);
        }

        return $query->exists();
    }

    /**
     * The platform's own host, lower-cased and www-stripped -- or '' when APP_URL has none.
     *
     * Read from `config('app.url')` with the SAME normalisation the claim path uses, because the two
     * must agree on every spelling. The five existing readers of this value all do a bare
     * `parse_url(config('app.url'))['host']`, which answers null for a configured value with no scheme
     * (`storesyria.com`) and then compares null against a host; normalise() handles that shape, so this
     * method is the one place that gets it right and the comparison below cannot be defeated by how
     * the environment happens to spell APP_URL.
     */
    public static function platformHost(): string
    {
        return self::normalise((string) config('app.url'));
    }

    /**
     * P1-SEC-32 (a) and (b). Is `$host` the platform's own, or a reserved label under it?
     *
     * TWO QUESTIONS, ONE ANSWER, and they are different claims:
     *
     *   (a) `$host` IS the platform host. Today a store owner who can save the Custom tab may set
     *       `domains = <APP_URL host>` with `enable_domain = on`, and the platform's own landing page
     *       and login redirect are then answered by that store's storefront through
     *       HomeController::Landing. That is the whole platform, not one tenant's data.
     *   (b) `$host` is `<label>.<platform host>` for a label in RESERVED_LABELS -- `admin.`, `api.`,
     *       `mail.`, `www.`. Capturing one of those takes over a name the platform or its hosting
     *       panel answers, or would answer after any ordinary install.
     *
     * ONLY UNDER THE PLATFORM'S OWN HOST. A merchant's `admin.acme.com` is Acme's business and is not
     * inspected: the suffix test is what makes this a reservation rather than a blocklist on the word
     * "admin".
     *
     * `www.` NEEDS NO SPECIAL CASE and must not have one: normalise() strips it from both sides, so
     * `www.<platform host>` reduces to the platform host and is caught by limb (a). The label stays in
     * RESERVED_LABELS for the two-level case (`www.shop.<platform host>`), which normalise() does not
     * touch.
     *
     * AN UNCONFIGURED APP_URL RESERVES NOTHING, deliberately. With no platform host there is no
     * namespace to reserve, and inventing one would refuse every merchant host on a misconfigured
     * install -- a lockout, which is the failure direction this codebase has already paid for once
     * (App\Http\Middleware\FinancePermission).
     */
    public static function isReserved(string $host): bool
    {
        $wanted = self::normalise($host);
        $platform = self::platformHost();

        if ($wanted === '' || $platform === '') {
            return false;
        }

        // (a) the platform host itself. `www.` on either side is already gone.
        if ($wanted === $platform) {
            return true;
        }

        // (b) a reserved label directly under it. The suffix must be a LABEL boundary: `notstoresyria.com`
        // must not match `storesyria.com`, which a bare str_ends_with would let through.
        $suffix = '.' . $platform;

        if (! str_ends_with($wanted, $suffix)) {
            return false;
        }

        $prefix = substr($wanted, 0, -strlen($suffix));

        // Every label of the prefix is examined, not just the first: `api.shop.<platform>` reserves on
        // `api` and `shop.api.<platform>` reserves on `api` too. A deeper name under a reserved label
        // is still under it.
        foreach (explode('.', $prefix) as $label) {
            if (in_array($label, self::RESERVED_LABELS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `saving` hook of App\Models\Setting: refuse a write that would make this store hold a host another store holds.
     *
     * A re-save that changes none of what a claim is made of -- name, value, store -- is not a claim and is let through: the Domain
     * tab re-posts a stale hidden `domains` and the Home and Checkout tabs re-post whatever they were given, and a store that is
     * already in a duplicate (P1-OWN-11) must still be able to save what it already has.
     *
     * @throws ValidationException
     */
    public static function assertFree(Setting $setting): void
    {
        $storeId = $setting->store_id;

        if ($storeId === null) {
            return;
        }

        if ($setting->exists && ! $setting->isDirty(['name', 'value', 'store_id'])) {
            return;
        }

        $name = self::canonicalName((string) $setting->name);

        if ($name === null) {
            return;
        }

        if (isset(self::FLAGS[$name])) {
            $hosts = [(string) $setting->value];
        } else {
            // a flag: only SWITCHING ON matters, and the hosts it switches on are every one this store has saved under the matching
            // name (the lookups accept ANY row, not the newest)
            if (! self::isOn((string) $setting->value)) {
                return;
            }

            $held = array_search($name, self::FLAGS, true);
            $hosts = DB::table('settings')->where('store_id', $storeId)->whereRaw('LOWER(TRIM(name)) = ?', [$held])->pluck('value')->all();
        }

        foreach ($hosts as $host) {
            /*
             * P1-SEC-32 (a)/(b), D-07. The reservation is checked BEFORE the held-by-another-store
             * question and is a different refusal: nobody holds the platform host, so
             * heldByAnotherStore() answers false for it and the old message would have been a lie.
             *
             * A STORE THAT ALREADY HOLDS ONE KEEPS IT until it saves that tab, because assertFree()
             * returns early for a re-save that changes none of (name, value, store). That is the
             * stated compatibility impact, and it is the right one: refusing a stale re-post would
             * lock such a store out of its own settings screen entirely.
             */
            if (self::isReserved((string) $host)) {
                throw ValidationException::withMessages([$name => [__('This domain is reserved by the platform and cannot be used by a store.')]]);
            }

            if (self::heldByAnotherStore((string) $host, $storeId)) {
                throw ValidationException::withMessages([$name => [__('This domain is already used by another store.')]]);
            }

            /*
             * P1-SEC-32 (c), D-07: PROOF OF CONTROL. {@see HostControlProof} has the full
             * reasoning; three things about this call site in particular.
             *
             * IT IS LAST, after the reservation and the held-by-another-store refusals, because
             * those two are about the host and this one is about this store: telling a merchant to
             * publish a TXT record for a name the platform reserves, or that somebody else holds,
             * would send them to do work that cannot succeed.
             *
             * IT READS A STORED FACT AND MAKES NO DNS QUERY. A settings save that waited on a
             * resolver would hang the merchant's screen for its timeout, and a slow or unreachable
             * resolver would read as "not proven" against a claim that IS proven -- i.e. somebody
             * else's nameserver taking a merchant's storefront down. The lookup happens only when
             * the merchant presses Verify.
             *
             * BOTH WRITES THAT MAKE A CLAIM EFFECTIVE ARRIVE HERE, which is the half a check on
             * the flag alone would miss: `$hosts` above is the posted value for a `domains` write
             * and EVERY saved host for a flag write, and {@see claimWouldBeLive()} is what decides
             * that a `domains` write by a store whose flag is already on is itself a live claim. A
             * store that only saves the host with the flag off is not claiming anything and is not
             * challenged -- that is what lets it obtain the challenge at all.
             */
            if (self::isCustomDomainName($name)
                && self::claimWouldBeLive($name, $storeId)
                && HostControlProof::required((string) $host)
                && ! HostControlProof::proven((int) $storeId, (string) $host)) {
                throw ValidationException::withMessages([$name => [__('Add the DNS verification record for this domain and verify it before switching it on.')]]);
            }
        }
    }

    /**
     * Is this write about a CUSTOM DOMAIN rather than a platform subdomain?
     *
     * ONLY THE CUSTOM-DOMAIN PAIR IS CHALLENGED, and it is decided here rather than left to
     * `HostControlProof::required()`'s zone test, which would reach the right answer for the wrong
     * reason and fail in the one configuration that matters. A `subdomain` value is a name this
     * platform publishes -- there is nothing for a merchant to prove and no zone they could
     * publish a record in -- so it is out of scope by the feature's own definition. The zone test
     * ALONE would agree only while `APP_URL` names a host: with none configured it answers "not
     * inside the zone" for everything, which is the safe direction for a custom domain and a
     * DEADLOCK for a subdomain, because no TXT record under a platform host that does not exist
     * can ever be published. One screen's misconfiguration would then lock every store out of its
     * own subdomain.
     */
    private static function isCustomDomainName(string $name): bool
    {
        return $name === 'domains' || $name === self::FLAGS['domains'];
    }

    /**
     * Would this write leave the store HOLDING the host -- row AND flag -- rather than merely
     * having saved it?
     *
     * `row()` and `heldByAnotherStore()` both require the store's own flag to be `on`, so a saved
     * host with the flag off is served nowhere and excludes nobody. Two shapes make a claim live:
     *
     *   * the FLAG being switched on (`assertFree()` has already returned for a flag written
     *     `off`), which makes every host the store has saved under the matching name live; and
     *   * the HOST being written while that flag is ALREADY on, which is the shape a check on the
     *     flag alone would miss entirely -- a store with a proven `acme.com` could then retype the
     *     value as `victim.com` and hold it unproven, because the flag row never moved.
     */
    private static function claimWouldBeLive(string $name, $storeId): bool
    {
        if (in_array($name, self::FLAGS, true)) {
            return true;
        }

        $flag = self::FLAGS[$name] ?? null;

        if ($flag === null) {
            return false;
        }

        $current = DB::table('settings')
            ->where('store_id', $storeId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [$flag])
            ->orderBy('id')
            ->value('value');

        return is_string($current) && self::isOn($current);
    }

    /**
     * Plain printable ASCII, spaces aside: the only strings whose fold under the collation is a case fold and nothing more.
     *
     * Public since P1-SEC-78: StoredPathPolicy::setting() asks the same question of a setting NAME, and one definition is the point.
     */
    public static function plain(string $text): bool
    {
        // trim()'s default would also strip NUL, tab and newline -- exactly the bytes a collation may ignore
        return preg_match('/[^\x21-\x7E]/', trim($text, ' ')) !== 1;
    }

    /**
     * Which of the four names is this?  Null for any other. A non-plain name is asked of the engine the lookups run on.
     *
     * The name is judged as it will be STORED. `settings.name` is VARCHAR(255) and production runs with `strict => false`, so MySQL keeps
     * the first 255 characters and the spaces that remain are PAD SPACE: `domains` + 300 spaces + `x` is stored as `domains`
     * (EXECUTED on MySQL 8.0.46 -- verify-host-claims-on-mysql.php; found by the second review of this fix).
     */
    private static function canonicalName(string $name): ?string
    {
        $name = self::asStored($name);

        if (self::plain($name)) {
            $normal = strtolower(trim($name, ' '));

            return isset(self::FLAGS[$normal]) || in_array($normal, self::FLAGS, true) ? $normal : null;
        }

        $row = DB::selectOne("select case lower(trim(?)) when 'domains' then 'domains' when 'subdomain' then 'subdomain' "
            . "when 'enable_domain' then 'enable_domain' when 'enable_subdomain' then 'enable_subdomain' end as n", [$name]);

        return $row->n ?? null;
    }

    /**
     * The name as the column keeps it. Non-strict MySQL stores the first 255 characters, and ends the value at the first byte that is
     * not valid UTF-8 (EXECUTED on 8.0.46 through the native prepared statements Laravel uses: `domains\xFFx` is stored as `domains`,
     * while the hook's own SELECT on that string answered NULL -- verify-host-claims-on-mysql.php, which failed on it before this).
     *
     * Public since P1-SEC-78, for the same reason as plain(): StoredPathPolicy::setting() judges a setting name as it will be STORED, and passes the width the live column
     * really has ($length; the migration's 255 when the caller does not know better).
     */
    public static function asStored(string $name, int $length = self::NAME_LENGTH): string
    {
        // N characters are at most 4N bytes; the rest can only matter if everything before it is valid
        $name = substr($name, 0, 4 * $length + 4);

        if (! mb_check_encoding($name, 'UTF-8')) {
            preg_match('/\A(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})*/', $name, $valid);
            $name = $valid[0] ?? '';
        }

        return mb_substr($name, 0, $length, 'UTF-8');
    }

    /** Is this flag value 'on' to the lookups?  (`f.value = 'on'` in SQL.) */
    private static function isOn(string $value): bool
    {
        if (self::plain($value)) {
            return strtolower(trim($value, ' ')) === 'on';
        }

        return (bool) (DB::selectOne("select (lower(trim(?)) = 'on') as o", [$value])->o ?? false);
    }
}
