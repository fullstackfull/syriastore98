<?php

namespace Tests\Feature\Security;

use App\Models\Setting;
use App\Models\Store;
use App\Services\HostClaims;
use App\Services\HostRowClaimScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;

/**
 * THE SEVENTH HOST LOOKUP.  `P01-LEDGER-SEC-32` residual (2) / `P1-SEC-31` / `P1-SEC-29`.
 * =================================================================================================
 *
 * `HostClaims` closed six host lookups and recorded a seventh it could not reach: the vendored
 * `ThemeCustomizer` module's view composer runs
 *
 *     Setting::where('name', 'subdomain')->where('value', $remote)->first();
 *
 * which is `P1-SEC-29`'s statement verbatim — no store predicate, no flag check, no `ORDER BY`.
 * Nothing keeps a host unique in `settings`, so the LOWEST-ID row of any tenant won and the
 * composer pushed THAT store's theme customisation into the storefront layout.
 *
 * `HostRowClaimScope`, a global scope on the host's own `Setting` model, narrows the query where it
 * is built. The module is not edited. Its docblock carries why a composer, a creator and a
 * middleware each cannot close it.
 *
 * THE CASES BELOW ARE DRIVEN AGAINST THE MODULE'S OWN STATEMENT, not against a paraphrase: each
 * builds `Setting::where('name', <name>)->where('value', <host>)->first()` exactly as the composer
 * does. A test that drove `HostClaims::row()` instead would prove nothing about the seventh lookup,
 * because that method was never the one bypassing the rule.
 */
final class ThemeCustomizerHostLookupTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const COMPOSER = 'packages/workdo/ThemeCustomizer/src/app/Providers/ViewComposer.php';

    /**
     * A store that holds `$host` under `$name`, with the matching flag either on or off.
     *
     * WRITTEN WITH RAW `DB::table()`, AND THAT IS NOT A SHORTCUT. `Setting`'s `saving` event is
     * `HostClaims::assertFree()` plus the `P01-LEDGER-SEC-32` DNS-control gate, so an Eloquent
     * write of a contested host is REFUSED by the product's own write rule -- correctly. These
     * cases are about the READ half, and the data they need is data the write half exists to
     * prevent: two stores holding one host, which the repository cannot see in the live table
     * (`P1-OWN-11`) but which is the state `P1-SEC-29` was executed against. A raw insert is the
     * only way to put the suite in it.
     *
     * `flushCache()` afterwards because `Setting` is `Cachable` and a raw write leaves Eloquent
     * reads -- these cases' entire instrument -- serving the pre-write miss for the rest of the
     * process under `CACHE_STORE=array`.
     */
    private function claim(string $name, string $host, bool $enabled): Store
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $this->rawSetting($name, $host, $store);
        $this->rawSetting((string) HostClaims::flagFor($name), $enabled ? 'on' : 'off', $store);

        return $store;
    }

    private function rawSetting(string $name, string $value, Store $store): void
    {
        \Illuminate\Support\Facades\DB::table('settings')->insert([
            'name' => $name,
            'value' => $value,
            'store_id' => $store->id,
            'created_by' => (string) $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new Setting)->flushCache();
    }

    /** The module's statement, byte for byte in shape. */
    private function asTheComposerAsks(string $name, string $host): ?Setting
    {
        return Setting::where('name', $name)->where('value', $host)->first();
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE SHAPE STILL EXISTS IN THE MODULE. If the vendored file ever stops asking this way, this
     * whole file is measuring a defect that is no longer there — and the scope would be carrying
     * risk for nothing.
     */
    #[Test]
    public function test_premise_the_module_still_asks_the_question_this_scope_intercepts(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::COMPOSER));

        foreach (['subdomain', 'domains'] as $name) {
            $this->assertStringContainsString(
                "Setting::where('name', '" . $name . "')->where('value', \$remote)->first()",
                $source,
                'the ThemeCustomizer composer no longer asks the host question in the shape '
                . '`HostRowClaimScope` recognises. Re-read the module: either the lookup moved (and '
                . 'the scope is now protecting nothing) or it was spelled differently (and the '
                . 'bypass is open again).'
            );
        }
    }

    /**
     * AND IT IS THE ONLY LIVE SITE, which is what makes the scope's narrow recognition affordable.
     * A second copy of the shape is governed for free; a DIFFERENT spelling would not be, and this
     * census is how somebody finds out.
     */
    #[Test]
    public function test_premise_the_shape_occurs_at_exactly_one_live_site(): void
    {
        $sites = [];

        foreach (['app', 'packages/workdo'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($directory), \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                // A Blade template's extension is also `php`, and `sourceWithoutComments()` refuses
                // one because stripping a pure-markup file leaves nothing -- which would turn a
                // census into a free pass. The lookup under census is PHP source, so Blade is out.
                if ($file->getExtension() !== 'php' || str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                // NARROWED ON THE RAW BYTES FIRST, THEN DECIDED ON THE STRIPPED ONES. The raw match
                // is a superset of the real one, so nothing is lost -- and it keeps the stripper
                // away from the files it refuses outright: `sourceWithoutComments()` asserts that
                // stripping did not empty the file, which a route file holding nothing but a
                // comment does. That assertion is right (a stripper that eats a file turns a
                // census into a free pass); it just must not be asked about a file that cannot be
                // a site anyway.
                if (! str_contains((string) file_get_contents($file->getPathname()), 'Setting::where(')) {
                    continue;
                }

                $source = $this->sourceWithoutComments($file->getPathname());

                if (preg_match('/Setting::where\(\s*[\'"]name[\'"]\s*,\s*[\'"](?:domains|subdomain)[\'"]\s*\)\s*->where\(\s*[\'"]value[\'"]/', $source)) {
                    $sites[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
                }
            }
        }

        $this->assertSame([self::COMPOSER], array_map(
            fn ($p) => str_replace(DIRECTORY_SEPARATOR, '/', $p), $sites
        ), 'the set of Eloquent host-row lookups moved. A NEW one is already governed by the scope '
            . '-- that is the point -- but it should be read, because the same author may have '
            . 'written an UNgoverned spelling beside it. Comments are stripped first: the sentence '
            . 'in `HostClaims`\' docblock that quotes this exact statement must neither satisfy nor '
            . 'break this census.');
    }

    // =============================================================================================
    //  THE RULE
    // =============================================================================================

    #[Test]
    public function test_a_row_whose_store_has_the_flag_off_no_longer_answers(): void
    {
        $this->claim('subdomain', 'shop.example.test', false);

        $this->assertNull($this->asTheComposerAsks('subdomain', 'shop.example.test'),
            'a host row whose own store has `enable_subdomain` off still answered the module\'s '
            . 'lookup, so a store that has switched a host OFF is still served in its place. This is '
            . 'the READ half of P1-SEC-29 and `HostClaims::row()` has refused it for the six '
            . 'lookups it reaches since that row was closed.');
    }

    #[Test]
    public function test_an_enabled_holder_still_answers(): void
    {
        $store = $this->claim('domains', 'acme.example.test', true);

        $row = $this->asTheComposerAsks('domains', 'acme.example.test');

        $this->assertNotNull($row,
            'the scope refuses a LEGITIMATE holder, so the module\'s composer now pushes no theme '
            . 'customisation at all on a custom domain. The scope must narrow, not close.');
        $this->assertSame((int) $store->id, (int) $row->store_id);
    }

    /**
     * THE DEFECT, DRIVEN. Two stores hold one host; the earlier row's store has the flag OFF. The
     * unordered `->first()` returned the lowest id — the wrong tenant — and the scope now returns
     * the store that is actually serving the host.
     */
    #[Test]
    public function test_the_lowest_id_row_no_longer_beats_the_store_that_actually_serves_the_host(): void
    {
        $host = 'contested.example.test';
        $squatter = $this->claim('domains', $host, false);
        $holder = $this->claim('domains', $host, true);

        $row = $this->asTheComposerAsks('domains', $host);

        $this->assertNotNull($row, 'neither store answered, so the host resolves to nothing.');
        $this->assertSame((int) $holder->id, (int) $row->store_id, sprintf(
            "the host resolved to store %d, whose own flag is OFF, rather than to store %d, which "
            . "is serving it. Nothing keeps a host unique in `settings`, so before this scope the "
            . "row with the LOWEST ID of any tenant won -- which is how a merchant whose rows "
            . "pre-dated a victim's was served in the victim's place (P1-SEC-29, EXECUTED).",
            (int) ($row->store_id ?? 0), (int) $holder->id
        ));
    }

    /** Among several ENABLED holders the lowest id wins, which is what the old `->first()` did. */
    #[Test]
    public function test_among_two_enabled_holders_the_lowest_id_wins_as_before(): void
    {
        $host = 'both-on.example.test';
        $first = $this->claim('subdomain', $host, true);
        $this->claim('subdomain', $host, true);

        $row = $this->asTheComposerAsks('subdomain', $host);

        $this->assertSame((int) $first->id, (int) $row->store_id,
            'the tie-break changed. `HostClaims::row()` orders by id so the outcome is deterministic '
            . 'and matches what the six fixed lookups answer; an unordered `->first()` picks '
            . 'whatever the engine returns.');

        /*
         * AND THE ASSERTION ABOVE CANNOT, ON ITS OWN, SHOW THAT THE ORDER IS THERE -- MEASURED.
         * Removing `orderBy()` from the scope leaves this file 9 PASSED, because SQLite returns
         * rows in rowid order and the rowids here ARE the ids, so an unordered `->first()` answers
         * the lowest id by accident. Production is MySQL, where an unordered read may return any
         * matching row and the store serving a contested host would change between requests.
         *
         * So the ORDER is asserted structurally as well. A claim about the emitted SQL is normally
         * the weaker instrument -- a document compared with a document -- and it is used here
         * because it is the only one this engine admits, which is stated rather than hidden.
         */
        $this->assertStringContainsString('order by', strtolower(
            Setting::where('name', 'subdomain')->where('value', $host)->toSql()
        ), 'the host lookup emits no ORDER BY, so on MySQL the store serving a contested host is '
            . 'whichever row the engine happens to return first -- which is the non-determinism '
            . 'P1-SEC-29 turned into a takeover. SQLite cannot show this: see the comment above.');
    }

    #[Test]
    public function test_the_two_names_are_one_namespace(): void
    {
        $host = 'cross.example.test';
        $this->claim('subdomain', $host, false);

        $this->assertNull($this->asTheComposerAsks('subdomain', $host));
        $this->assertNull($this->asTheComposerAsks('domains', $host),
            'a `subdomain` row answered a `domains` lookup. Each name is constrained by ITS OWN '
            . 'flag, which is what makes the two one namespace rather than two.');
    }

    // =============================================================================================
    //  IT MUST NOT TOUCH ANY OTHER SETTINGS READ
    // =============================================================================================

    /**
     * THE FALSE-POSITIVE DIRECTION, WHICH IS THE ONLY DANGEROUS ONE. A spelling the scope fails to
     * recognise keeps today's behaviour; a read it recognises WRONGLY starts returning nothing.
     */
    #[Test]
    public function test_an_ordinary_settings_read_is_untouched(): void
    {
        $store = $this->claim('domains', 'ordinary.example.test', false);

        $this->assertNotNull(
            Setting::where('name', 'domains')->where('store_id', $store->id)->first(),
            'a merchant reading their OWN host row by store now gets nothing, because the scope '
            . 'recognised a query that is not the host question. It is the `value` predicate that '
            . 'makes a query ask "which store holds this host?"; `name` alone is an ordinary read, '
            . 'and the merchant settings screens use exactly that shape.'
        );

        $this->rawSetting('company_name', 'Acme', $store);

        $this->assertNotNull(
            Setting::where('name', 'company_name')->where('value', 'Acme')->first(),
            'a settings read on a name that is not a host name was narrowed. Only `domains` and '
            . '`subdomain` hold a host (`HostClaims::flagFor()`), and the scope reads that mapping '
            . 'from there rather than carrying a second copy.'
        );
    }

    /** The escape hatch is real, and `HostClaims` itself is not constrained by its own rule. */
    #[Test]
    public function test_the_raw_row_is_still_reachable_and_hostclaims_is_not_circular(): void
    {
        $store = $this->claim('subdomain', 'hatch.example.test', false);

        $this->assertNotNull(
            Setting::withoutGlobalScope(HostRowClaimScope::class)
                ->where('name', 'subdomain')->where('value', 'hatch.example.test')->first(),
            'the raw row is unreachable, so a writer that must see a disabled claim cannot.'
        );

        // `HostClaims` reads through `DB::table()`, so it is unaffected by a scope on the model --
        // which matters, because the class that DEFINES a claim must not be filtered by it.
        $this->assertNull(HostClaims::row('subdomain', 'hatch.example.test'),
            'HostClaims::row() admitted a holder whose flag is off, so the six lookups and the '
            . 'seventh now disagree -- which is the split this change exists to remove.');

        $this->assertFalse(HostClaims::heldByAnotherStore('hatch.example.test', (int) $store->id + 9999),
            'a host whose only holder has the flag OFF reads as held by another store, so no store '
            . 'could ever take it. The write rule and the read rule must agree about what "holds" '
            . 'means, and the scope must not have changed either of them.');
    }

    /**
     * THE ONE COMBINATION NO CENSUS CAN SEE: A GLOBAL SCOPE ON A `Cachable` MODEL.
     *
     * `Setting` is in the cached majority, so an Eloquent read here goes through the caching
     * package's `CachedBuilder` and is answered from a key built from the query. The scope adds a
     * `whereExists` whose subquery is built by a closure. If that predicate does not reach the key,
     * then the scoped read and `withoutGlobalScope(...)`'s raw read COLLIDE: whichever runs first
     * poisons the other, and the direction that matters is the dangerous one -- the module's
     * composer being served the RAW row out of the cache, which is precisely the defect this scope
     * exists to prevent, reinstated by a cache hit.
     *
     * `ClaudeMdCachableModelClaimTest` keys on the `Cachable` trait and `ClaudeMdScopedModelClaimTest`
     * on `config/tenancy.php`, so neither can see this; it is asserted here, in both directions,
     * because nothing else in the repository would notice.
     */
    #[Test]
    public function test_the_scoped_and_the_raw_read_do_not_share_a_cache_entry(): void
    {
        // PREMISE, MEASURED, AND IT IS WHAT KEEPS THE TWO ASSERTIONS BELOW FROM PASSING FOR THE
        // WRONG REASON: the caching package really answers THIS query shape from cache. A raw
        // write never reaches the model layer and so never flushes -- the hazard `CLAUDE.md`
        // records -- and here that is the instrument: with the flag flipped on underneath it, the
        // cached read must still answer null. If the package ever stops caching this shape, this
        // premise fails and says so, rather than the collision cases quietly measuring nothing.
        $engaged = $this->claim('subdomain', 'engaged.example.test', false);

        $this->assertNull($this->asTheComposerAsks('subdomain', 'engaged.example.test'));

        \Illuminate\Support\Facades\DB::table('settings')
            ->where('store_id', $engaged->id)
            ->where('name', (string) HostClaims::flagFor('subdomain'))
            ->update(['value' => 'on']);

        $this->assertNull($this->asTheComposerAsks('subdomain', 'engaged.example.test'),
            'premise: this query shape is NOT answered from cache, so neither direction below is '
            . 'evidence about cache keys and both must be re-designed.');

        (new Setting)->flushCache();

        $this->assertNotNull($this->asTheComposerAsks('subdomain', 'engaged.example.test'),
            'premise: the enabled holder answers once the cache is flushed, which is what makes '
            . 'the previous null a CACHE reading rather than a wrong predicate.');

        $this->claim('subdomain', 'scoped-first.example.test', false);

        // SCOPED FIRST. The claim is off, so the scope answers null; a shared key would then serve
        // that null to the raw read below, which must see the row.
        $this->assertNull($this->asTheComposerAsks('subdomain', 'scoped-first.example.test'),
            'premise: a holder whose flag is off does not answer the composer\'s question.');

        $this->assertNotNull(
            Setting::withoutGlobalScope(HostRowClaimScope::class)
                ->where('name', 'subdomain')->where('value', 'scoped-first.example.test')->first(),
            'the raw read was served the SCOPED read\'s cached null, so the two queries share a '
            . 'cache entry and a writer that must see a disabled claim cannot see it.'
        );

        $this->claim('subdomain', 'raw-first.example.test', false);

        // RAW FIRST, and this is the direction that would reinstate the defect: the module's
        // composer must not be handed the unfiltered row out of the cache.
        $this->assertNotNull(
            Setting::withoutGlobalScope(HostRowClaimScope::class)
                ->where('name', 'subdomain')->where('value', 'raw-first.example.test')->first(),
            'premise: the raw read sees the row whatever the claim says.'
        );

        $this->assertNull($this->asTheComposerAsks('subdomain', 'raw-first.example.test'),
            'the composer\'s question was answered from the RAW read\'s cache entry, so the flag '
            . 'predicate is absent from the cache key and the seventh host lookup is unguarded '
            . 'again whenever an unscoped read of the same host ran first.'
        );
    }
}
