<?php

namespace App\Services\Orders;

use Illuminate\Support\Facades\DB;

/**
 * THE EMAILED ORDER-DOCUMENT CREDENTIAL.  `P01-LEDGER-ORD-09` / `P1-ORD-09`.
 * =================================================================================================
 *
 * WHAT THIS EXISTS TO REPAIR, IN THE LEDGER ROW'S OWN WORDS. `OrderDocumentAccessGuard` closed
 * `P01-SEC-11` by refusing `{storeSlug}/order/{id}` and `{storeSlug}/customerpayment/{id}` to every
 * anonymous caller, because `APP_KEY` is in this repository's git history, so the `Crypt::encrypt`
 * id in those URLs is forgeable and a stranger could render anyone's order. The disclosed cost was
 * that **a GUEST's emailed link stops working** -- `orders.customer_id` is 0 on a guest order, so
 * no signed-in principal owns it. That cost has been live ever since, and the row records three
 * things still open: *"no expiring per-order token"*, *"Guest emailed links are broken"* and
 * *"Owner decides the document-token lifetime"*.
 *
 * THE LIFETIME IS DECIDED HERE: **30 DAYS**, under the 2026-12-06 directive that put the open
 * decisions on this row to engineering. Reasoning, recorded so it can be overruled on its merits
 * rather than re-derived: the link's purpose is a receipt a buyer refers back to, and the thing
 * that bounds how long that matters is the return and refund window, not the checkout. Thirty days
 * covers an ordinary return window with room to spare, and is short enough that an old mailbox
 * archive is not a permanent door into an order. It is `config('order_documents.days')`
 * so an operator can change it without a release, and `mint()` takes an explicit override for a
 * caller that has a better reason.
 *
 * ============================================================================================
 *  WHY THIS IS AN HMAC AND NOT A ROW, AND WHY ITS SECRET IS NOT `APP_KEY`
 * ============================================================================================
 *
 * `APP_KEY` CANNOT BE THE SECRET. That is the entire premise of the defect this repairs: the key is
 * published in git history and unrotated (`GAP-030`/`GAP-050` hold the rotation, which is the
 * owner's), so anything signed or encrypted with it is forgeable by anyone holding a clone. A token
 * built on `Crypt`, `encrypt()`, `Hash::make` with the app key, or `URL::signedRoute` -- Laravel's
 * own signed URLs sign with `APP_KEY` -- would reproduce the hole it is meant to close. So this
 * class carries its own secret, and the one thing a future reader must not "simplify" is that.
 *
 * STATELESS, so no migration. The token is `base64url("<expiry>:<signature>")` and the signature is
 * an HMAC over the TABLE, the ORDER ID and the EXPIRY, so a token is bound to one document of one
 * order and cannot be replayed against another order, another table, or a later expiry. A
 * per-order row would buy per-token revocation; it would also add a table and an index to a schema
 * twelve other workstreams share. Revocation here is coarse -- rotating the secret invalidates
 * every outstanding link -- and that is stated rather than hidden, because it is the real cost of
 * this choice. Nothing in the product offers per-link revocation today, so nothing regresses.
 *
 * WHERE THE SECRET LIVES. `ORDER_DOCUMENT_TOKEN_KEY` in the environment if it is set -- which is
 * the production-correct answer and the one to use on a real server. With no such variable the
 * platform generates 32 random bytes once and keeps them in a `settings` row named
 * `order_document_token_secret` with a NULL `store_id`, so a fresh install works with no operator
 * step and every store's links verify under the same key.
 *
 * READ AND WRITTEN WITH RAW `DB::table()`, DELIBERATELY, FOR TWO REASONS THAT BOTH BITE:
 *   1. `App\Models\Setting` is `Cachable`. An Eloquent read of a row this method may have just
 *      inserted serves the pre-insert miss under `CACHE_STORE=array` for the rest of the process --
 *      `CLAUDE.md` records three measured false readings of exactly that shape -- and the failure
 *      here would be a second secret generated per request, i.e. every link invalid the moment it
 *      is e-mailed.
 *   2. `Setting`'s `saving` event runs `HostClaims::assertFree()`. That rule only acts on the
 *      `domains` and `subdomain` names, so it would not refuse this row -- but routing a platform
 *      secret through a hook whose job is to adjudicate host claims is a coupling nobody wants to
 *      discover later.
 * The read is also NOT memoised in a static: a static would survive across test classes with
 * different schemas, which is the hazard `OrderDocumentAccessGuard::tableHasGuestFlag()` documents
 * having had to reason about.
 *
 * `store_id` IS NULL AND `created_by` IS '0'. This is a PLATFORM secret, not a store's: a per-store
 * key would mean a token minted under one store's slug could not verify under another's, and the
 * two routes that mint are reached through the store's own slug anyway. `settings.created_by` is a
 * NOT NULL string column, so it is written explicitly rather than left to a default that does not
 * exist.
 *
 * ============================================================================================
 *  WHAT A VALID TOKEN DOES AND DOES NOT ENTITLE
 * ============================================================================================
 *
 * It entitles the holder to ONE order's documents, until the expiry. It is NOT a session, it grants
 * no write, and `OrderDocumentAccessGuard` consults it only on the GET uris in its own `TARGETS`
 * table -- so a token cannot reach the merchant's invoice-preview surface (that target carries no
 * order to own and still requires a `web` user) and cannot reach any POST.
 *
 * IT IS A URL PARAMETER (`?doc=`), which is logged by web servers and travels in a `Referer`. That
 * is the same exposure Laravel's own signed URLs carry and it is accepted here for the same reason:
 * the alternative is no guest access at all, which is the state being repaired. The mitigation is
 * that the credential is per-order, expiring and carries no identity -- it is strictly less
 * valuable than the forgeable `Crypt` id it replaces, which never expired and could be minted for
 * ANY order by anyone with a clone of this repository.
 */
final class OrderDocumentToken
{
    /** The `settings` row that holds the generated secret when the environment names none. */
    public const SECRET_SETTING = 'order_document_token_secret';

    /** The query parameter the credential travels in. */
    public const PARAMETER = 'doc';

    /** The lifetime used when neither the caller nor the configuration names one. */
    public const DEFAULT_DAYS = 30;

    /**
     * A credential for one order's documents.
     *
     * @param  string  $table     the orders table the document is drawn from, as
     *                            `OrderDocumentAccessGuard::TARGETS` names it
     * @param  int     $orderId   the order's primary key
     * @param  int|null $days     an explicit lifetime in days; null takes the configured one
     */
    public static function mint(string $table, int $orderId, ?int $days = null): string
    {
        $expiry = self::clock() + (self::days($days) * 86400);

        return self::encode($expiry . ':' . self::signature($table, $orderId, $expiry));
    }

    /**
     * Does this presented credential entitle its holder to THIS order's documents?
     *
     * Fails closed on everything: a null or empty token, a token that is not valid base64url, one
     * with the wrong number of parts, a non-numeric expiry, an expired one, and a signature that
     * does not match. `hash_equals` rather than `===` so a near-miss cannot be measured.
     */
    public static function admits(string $table, int $orderId, ?string $token): bool
    {
        if (! is_string($token) || $token === '' || $orderId <= 0 || $table === '') {
            return false;
        }

        $decoded = self::decode($token);

        if ($decoded === null) {
            return false;
        }

        $parts = explode(':', $decoded);

        if (count($parts) !== 2 || ! ctype_digit($parts[0])) {
            return false;
        }

        $expiry = (int) $parts[0];

        // EXPIRED IS REFUSED BEFORE THE SIGNATURE IS COMPARED, so an expired-but-authentic token
        // and a forged one take the same branch and neither is an oracle for the other.
        if ($expiry <= self::clock()) {
            return false;
        }

        return hash_equals(self::signature($table, $orderId, $expiry), $parts[1]);
    }

    /** The lifetime in days this platform mints with. */
    public static function days(?int $days = null): int
    {
        if ($days !== null) {
            return max(1, $days);
        }

        $configured = config('order_documents.days', self::DEFAULT_DAYS);

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : self::DEFAULT_DAYS;
    }

    /**
     * Append the credential to a URL a caller has already built.
     *
     * Kept here rather than at each call site so that the parameter's NAME lives in one place --
     * the guard reads the same constant, so the two cannot drift. Preserves an existing query
     * string, which `HomeController::order_track()`'s url does not have today and a later caller's
     * might.
     */
    public static function appendTo(string $url, string $table, int $orderId, ?int $days = null): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . self::PARAMETER . '=' . urlencode(self::mint($table, $orderId, $days));
    }

    /**
     * THE CLOCK, AND WHY IT IS NOT `time()`.
     *
     * `now()->getTimestamp()` rather than `time()` so that `$this->travel(...)` moves it. That is
     * not a convenience: with `time()` the EXPIRY LIMB IS UNTESTABLE, because the shortest
     * lifetime `days()` will produce is one day and no test can wait for it. Measured -- the
     * expiry case read **HTTP 200** against a token the test had just aged two days, because the
     * framework's travel helper moves Carbon and `time()` is the system clock. An uncovered
     * expiry limb is the one limb of this class whose failure is silent: a token that never
     * expires looks exactly like one that does, forever.
     *
     * `getTimestamp()` is absolute, so the application timezone cannot shift a lifetime.
     */
    private static function clock(): int
    {
        return now()->getTimestamp();
    }

    private static function signature(string $table, int $orderId, int $expiry): string
    {
        return hash_hmac('sha256', $table . '|' . $orderId . '|' . $expiry, self::secret());
    }

    /**
     * The signing secret: the environment's if it names one, else a generated platform row.
     *
     * THE INSERT IS GUARDED BY A RE-READ RATHER THAN BY A LOCK, and the direction of the race is
     * the reason that is enough: two requests generating at the same instant both insert, and the
     * `orderBy('id')` below then makes every later reader -- minting and verifying alike -- agree
     * on the lower row. So the worst outcome is one orphan row, never a link that verifies under a
     * secret no reader will choose.
     */
    private static function secret(): string
    {
        $fromEnvironment = config('order_documents.secret');

        if (is_string($fromEnvironment) && trim($fromEnvironment) !== '') {
            return trim($fromEnvironment);
        }

        $stored = self::storedSecret();

        if ($stored !== null) {
            return $stored;
        }

        DB::table('settings')->insert([
            'name' => self::SECRET_SETTING,
            'value' => bin2hex(random_bytes(32)),
            'created_by' => '0',
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $stored = self::storedSecret();

        if ($stored === null) {
            // A write that did not land must not silently fall back to a guessable secret: without
            // this the next line would sign with '' and every token would verify for everyone.
            throw new \RuntimeException('The order-document token secret could not be stored.');
        }

        return $stored;
    }

    private static function storedSecret(): ?string
    {
        $value = DB::table('settings')
            ->where('name', self::SECRET_SETTING)
            ->whereNull('store_id')
            ->orderBy('id')
            ->value('value');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function encode(string $plain): string
    {
        return rtrim(strtr(base64_encode($plain), '+/', '-_'), '=');
    }

    private static function decode(string $token): ?string
    {
        $padded = strtr($token, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        $decoded = base64_decode($padded, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }
}
