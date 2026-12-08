<?php

namespace App\Services;

use App\Services\Dns\SystemTxtRecordResolver;
use App\Services\Dns\TxtRecordResolver;
use Illuminate\Support\Facades\DB;

/**
 * P1-SEC-32 (c) — PROOF OF CONTROL OF A CUSTOM DOMAIN.  `P01-LEDGER-SEC-32`.
 * =================================================================================================
 *
 * (a) and (b) of `P1-SEC-32` are {@see HostClaims}: a host another store holds cannot be taken, and
 * the platform's own host and its reserved labels cannot be taken at all. (c) is the remaining
 * question, approved in principle by owner decision `D-07`: a merchant who types `acme.com` into
 * the Domain tab has asserted nothing -- the first store to save a host used to be served at it,
 * and after (a)/(b) the first store to save it merely *excludes everyone else* from it. Nothing
 * asked whether they control the name.
 *
 * THE ROW THAT DISPATCHED THIS SAID *"the challenge needs a column, so it is gated on D-15"*, AND
 * THAT IS THE ONE THING MEASURED FALSE HERE. It needs no column and no table:
 *
 *   * `settings` is where a host claim ALREADY lives -- the claim is a `settings` row named
 *     `domains` plus a flag row named `enable_domain`, per store. A challenge is one more fact
 *     about the same claim, so it belongs in the same place, and the table takes it unchanged:
 *     `settings.value` is `longText` (measured in `2023_12_11_100148_create_settings_table.php`).
 *   * A NEW COLUMN WOULD HAVE BEEN A GATE F DECISION. `D-15` gates applying a migration to a
 *     server, and `CLAUDE.md` records that a `down()` written against a column that already
 *     existed destroyed 45 `cost_price` values. `AuditLog::IMPERSONATED_BY` took the same decision
 *     for the same reason and wrote its fact into an existing JSON bag rather than widen a
 *     measured table.
 * So (c) is NOT gated on `D-15` at all, and the gate is recorded as withdrawn rather than waived.
 *
 * ============================================================================================
 *  WHERE THE PROOF IS REQUIRED, AND WHY IT IS THE FLAG AND NOT THE HOST
 * ============================================================================================
 *
 * `HostClaims`' own definition of HOLDING a host is *the row AND that store's own flag* -- both
 * `row()` and `heldByAnotherStore()` require `enable_domain = on`, so a saved `domains` value with
 * the flag off excludes nobody and is served nowhere. The claim therefore becomes effective at the
 * FLAG, and that is where the proof is demanded.
 *
 * THAT ORDERING IS ALSO THE ONLY ONE THAT WORKS. A merchant cannot be shown the TXT record to
 * publish until the platform knows which host they mean, so refusing the `domains` SAVE would be a
 * deadlock: no save, no challenge, no proof, no save. Saving the host is therefore free, minting
 * the challenge is free, and switching the host ON requires the record to be live.
 *
 * ONLY A HOST OUTSIDE THE PLATFORM'S OWN ZONE IS CHALLENGED, which is the same boundary (b) draws.
 * `*.<APP_URL host>` is allocated by this platform, so demanding that a merchant prove control of
 * a name the platform itself publishes would be theatre that only locks merchants out --
 * `HostClaims::isReserved()` records the lockout direction as the one this codebase has already
 * paid for. With no `APP_URL` host configured nothing is inside the zone, so every custom domain
 * is challenged; that fails SAFE, unlike (b), which must fail open for the same configuration.
 *
 * A STORE THAT ALREADY HAS THE FLAG ON KEEPS IT. `HostClaims::assertFree()` returns early for a
 * re-save that changes none of (name, value, store), so the Domain tab's stale re-post is not a
 * claim and is not challenged. The consequence is stated rather than hidden: existing custom
 * domains are grandfathered, and a store that switches one OFF must prove control to switch it
 * back ON. That is the correct direction -- the unproven state is the one being retired -- and it
 * is why {@see proven()} is also a reader for the operator's screen, which lists exactly which
 * live claims have never been proven.
 *
 * ============================================================================================
 *  WHAT THE CHALLENGE IS, AND WHAT IT DELIBERATELY IS NOT
 * ============================================================================================
 *
 * A TXT record at `_storesyria-challenge.<host>` whose value contains `storesyria-domain-
 * verification=<token>`. The token is 32 random hex characters minted once per (store, host) and
 * kept, so the record a merchant publishes stays valid -- a token that changed on each page view
 * would be unpublishable.
 *
 * `random_bytes`, NOT `APP_KEY` AND NOT ANYTHING DERIVED FROM IT. The key is in this repository's
 * git history (`GAP-030`/`GAP-050` hold the rotation), so a challenge token derived from it would
 * be computable by anyone holding a clone -- i.e. forgeable by the very attacker (a) and (b)
 * exist to stop. `OrderDocumentToken` records the same decision for the same reason.
 *
 * THE TOKEN IS PER (STORE, HOST), so store B cannot publish store A's token: a token proven under
 * store A's claim says nothing about store B's, and {@see proven()} is asked with the store id.
 *
 * **A PROOF IS NEVER A TRANSFER, AND THAT IS OWNER DECISION `D4` VERBATIM:** *"DNS change alone
 * never transfers a claim"*. So this class NEVER writes a `domains` row, NEVER touches a flag and
 * NEVER looks at another store's claim. Proving control of a host another store holds leaves that
 * store holding it -- `HostClaims::heldByAnotherStore()` still refuses -- and the only way the
 * claim moves is {@see HostClaimRelease}, which is operator-only. A reader who "simplifies" this
 * by letting a successful proof release the previous holder has reversed `D4`.
 *
 * ============================================================================================
 *  STORAGE
 * ============================================================================================
 *
 * One `settings` row per store, named {@see self::SETTING}, whose value is a JSON object keyed by
 * the NORMALISED host: `{"acme.com": {"token": "...", "issued_at": 0, "proven_at": 0}}`.
 *
 * RAW `DB::table()`, DELIBERATELY, FOR THE TWO REASONS `OrderDocumentToken` RECORDS:
 *   1. `App\Models\Setting` is `Cachable`, so an Eloquent read of a row this class may have just
 *      written serves the pre-write miss for the rest of the process under `CACHE_STORE=array`.
 *      Here that would mean a second token minted after the first was stored -- i.e. the record the
 *      merchant was told to publish no longer being the one checked.
 *   2. `Setting`'s `saving` event is `HostClaims::assertFree()`. Writing the challenge through the
 *      model would route it through the very rule the challenge is a precondition of; the rule
 *      ignores this name, so it would not refuse -- but a control and its own precondition must
 *      not share a hook.
 * The host keys are normalised through `HostClaims::normalise()` so the challenge, the claim rule
 * and the storefront lookup all agree on every spelling of a host.
 */
final class HostControlProof
{
    /** The `settings` row, per store, that holds this store's challenges. */
    public const SETTING = 'domain_control_challenges';

    /** The label the challenge record is published under, prefixed to the host. */
    public const RECORD_PREFIX = '_storesyria-challenge';

    /** The token's prefix inside the TXT value, so the record is self-describing in a zone file. */
    public const VALUE_PREFIX = 'storesyria-domain-verification=';

    /** The DNS name the merchant publishes the challenge at, or '' for a host that is not one. */
    public static function recordName(string $host): string
    {
        $host = HostClaims::normalise($host);

        return $host === '' ? '' : self::RECORD_PREFIX . '.' . $host;
    }

    /**
     * Is this host inside the platform's own DNS zone, and so allocated rather than claimed?
     *
     * The platform host ITSELF is not "inside the zone" for this purpose -- it is the platform's
     * own name and `HostClaims::isReserved()` refuses it outright, so it never reaches here.
     */
    public static function insidePlatformZone(string $host): bool
    {
        $wanted = HostClaims::normalise($host);
        $platform = HostClaims::platformHost();

        if ($wanted === '' || $platform === '') {
            return false;
        }

        return str_ends_with($wanted, '.' . $platform);
    }

    /** Does switching this host on require a published challenge? */
    public static function required(string $host): bool
    {
        return HostClaims::normalise($host) !== '' && ! self::insidePlatformZone($host);
    }

    /**
     * This store's challenge token for this host, minting and storing one on first ask.
     *
     * IDEMPOTENT BY CONSTRUCTION: the stored token is returned unchanged on every later call, so
     * the record a merchant has already published keeps verifying. Nothing here proves anything --
     * asking for a challenge is not passing it.
     */
    public static function token(int $storeId, string $host): string
    {
        $host = HostClaims::normalise($host);

        if ($storeId <= 0 || $host === '') {
            return '';
        }

        $challenges = self::challenges($storeId);

        if (isset($challenges[$host]['token']) && is_string($challenges[$host]['token']) && $challenges[$host]['token'] !== '') {
            return $challenges[$host]['token'];
        }

        $challenges[$host] = [
            'token' => bin2hex(random_bytes(16)),
            'issued_at' => now()->getTimestamp(),
            'proven_at' => 0,
        ];

        self::put($storeId, $challenges);

        return $challenges[$host]['token'];
    }

    /** The whole TXT value the merchant publishes, so the UI and the check cannot drift. */
    public static function expectedValue(int $storeId, string $host): string
    {
        $token = self::token($storeId, $host);

        return $token === '' ? '' : self::VALUE_PREFIX . $token;
    }

    /**
     * Has this store ALREADY proven control of this host?  A stored fact, not a lookup.
     *
     * Read by `HostClaims::assertFree()` on the flag write, so a settings save never makes a DNS
     * query: a save that blocked on a resolver would hang the merchant's settings screen for the
     * resolver's timeout, and a resolver that was slow or unreachable would read as "not proven"
     * on a claim that IS proven. The lookup happens only when the merchant presses Verify.
     */
    public static function proven(int $storeId, string $host): bool
    {
        $host = HostClaims::normalise($host);

        if ($storeId <= 0 || $host === '') {
            return false;
        }

        $challenge = self::challenges($storeId)[$host] ?? null;

        return is_array($challenge) && (int) ($challenge['proven_at'] ?? 0) > 0;
    }

    /** When this store proved control, as a timestamp, or 0. */
    public static function provenAt(int $storeId, string $host): int
    {
        $host = HostClaims::normalise($host);
        $challenge = $storeId > 0 && $host !== '' ? (self::challenges($storeId)[$host] ?? null) : null;

        return is_array($challenge) ? (int) ($challenge['proven_at'] ?? 0) : 0;
    }

    /**
     * Ask DNS, and record the answer when it is yes.
     *
     * A FAILED CHECK NEVER CLEARS AN EARLIER PROOF. The direction matters: zones go briefly
     * unreachable, resolvers time out, and a merchant who removes the TXT record after their
     * domain is live has not stopped controlling it. Clearing on failure would turn a transient
     * SERVFAIL into "your domain is now unverified", and because the flag rule reads
     * {@see proven()} that would be an outage of the merchant's own storefront caused by somebody
     * else's nameserver. Revoking a proof is an OPERATOR act -- {@see HostClaimRelease} -- which is
     * `D4`'s answer, not a side effect of a timeout.
     *
     * THE COMPARISON IS `str_contains`, not equality, because a zone may carry the token appended
     * to an existing TXT record, and `hash_equals` on the token itself, because a prefix match on
     * a secret is measurable. A published value is not a secret an attacker must guess -- it is in
     * public DNS -- but the token is also what the platform stores, and one comparison discipline
     * for tokens is cheaper than deciding per site which ones are exempt.
     */
    public static function verify(int $storeId, string $host): bool
    {
        $host = HostClaims::normalise($host);
        $token = self::token($storeId, $host);

        if ($token === '' || $host === '') {
            return false;
        }

        $name = self::recordName($host);
        $resolver = app()->bound(TxtRecordResolver::class)
            ? app(TxtRecordResolver::class)
            : new SystemTxtRecordResolver();

        $matched = false;

        foreach ($resolver->txt($name) as $value) {
            foreach (self::tokensIn((string) $value) as $published) {
                if (hash_equals($token, $published)) {
                    $matched = true;

                    break 2;
                }
            }
        }

        if (! $matched) {
            return false;
        }

        $challenges = self::challenges($storeId);
        $challenges[$host]['proven_at'] = now()->getTimestamp();
        self::put($storeId, $challenges);

        return true;
    }

    /**
     * Withdraw a proof. OPERATOR USE ONLY -- {@see HostClaimRelease} is its one caller.
     *
     * The challenge TOKEN is kept rather than deleted, so a merchant who re-proves control
     * publishes the record they already have; what is withdrawn is the platform's assertion that
     * control was shown, which is the thing an operator is correcting.
     */
    public static function withdrawProof(int $storeId, string $host): void
    {
        $host = HostClaims::normalise($host);

        if ($storeId <= 0 || $host === '') {
            return;
        }

        $challenges = self::challenges($storeId);

        if (! isset($challenges[$host])) {
            return;
        }

        $challenges[$host]['proven_at'] = 0;
        self::put($storeId, $challenges);
    }

    /** Every token-shaped value inside a published TXT string. @return list<string> */
    private static function tokensIn(string $value): array
    {
        preg_match_all('/' . preg_quote(self::VALUE_PREFIX, '/') . '([0-9a-f]{32})/i', $value, $matches);

        return array_map('strtolower', $matches[1] ?? []);
    }

    /** @return array<string, array<string, mixed>> */
    private static function challenges(int $storeId): array
    {
        $raw = DB::table('settings')
            ->where('name', self::SETTING)
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->value('value');

        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array<string, mixed>> $challenges */
    private static function put(int $storeId, array $challenges): void
    {
        $encoded = json_encode($challenges, JSON_UNESCAPED_SLASHES);

        $existing = DB::table('settings')
            ->where('name', self::SETTING)
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->value('id');

        if ($existing !== null) {
            DB::table('settings')->where('id', $existing)->update([
                'value' => $encoded,
                'updated_at' => now(),
            ]);

            return;
        }

        // `settings.created_by` is a NOT NULL string column with no default, so it is written
        // explicitly; the store's own id is the honest creator of its own challenge row.
        DB::table('settings')->insert([
            'name' => self::SETTING,
            'value' => $encoded,
            'created_by' => (string) $storeId,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
