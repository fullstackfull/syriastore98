<?php

namespace Tests\Unit\Security;

use App\Support\ModuleRouteManifest;
use Tests\Support\ScansPhpMethods;
use Tests\TestCase;

/**
 * EVERY WRITER OF `stores.slug`, AND WHAT EACH ONE CONSTRAINS -- P1-SEC-99's writer limb.
 * =================================================================================================
 *
 * THE COUNT HAS BEEN WRONG THREE TIMES, ALWAYS LOW, NEVER BY THE PERSON WHO WROTE IT:
 *
 *   - a comment in `User::slugs()` called it *"the ONE place store slugs are minted"*;
 *   - an independent review of Phase 03 M5 found two more, and the corrected comment, the model's
 *     docblock and `ReservedStoreSlugTest`'s own TITLE then said THREE -- *"BY ANY OF THE THREE
 *     WRITERS"*, a suite driving "all" of a set it had itself enumerated;
 *   - a census for `P1-SEC-99` (2026-12-13) measured a FOURTH, the vendored Marketing business-card
 *     save, which consulted no reserved list and no character rule: a merchant took `platform` on
 *     their own store through it, and wrote `../../etc/passwd` into the same column.
 *
 * Three prose statements of a number, nothing asserting any of them. CLAUDE.md's rule is that *"a
 * duplicated figure is only safe if something checks it"*; this is the check. The set itself is
 * stated once, on `Store::RESERVED_SLUGS`' docblock -- the model that owns the column -- and the
 * other three places now point at it.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW A WRITER IS RECOGNISED, AND THE SPELLING THIS CENSUS'S OWN FIRST DRAFT MISSED.
 *
 * Three recognitions, each a REGEX rather than a list of literals -- because the first draft of this
 * census keyed on the literals `'slug' =>`, `"slug" =>` and `'slug'=>` and reported **32** methods
 * where the regex reports **51**. The nineteen it missed were aligned array keys
 * (`'slug'             => $slug`), and one of them was a real store-slug writer:
 * `Api\DashboardController::createStoreApi`, the Flutter store-create door (a property write since
 * 2026-12-22). A census hunting for
 * dangerous spellings is short by the one nobody thought of -- in this case by WHITESPACE, inside the
 * very census written to answer that question for this column.
 *
 *   A  a property write whose receiver is named for a store: `$store->slug = `, `$business->slug = `.
 *   B  a store that is made: `new Store([...])`, or `Store::` create / firstOrNew / firstOrCreate /
 *      updateOrCreate / forceCreate / insert.
 *   C  a RAW write to the table, which reaches no model and no mutator at all. Empty today, and
 *      asserted empty, because that is the shape a future writer takes when somebody avoids the model.
 *
 * WHAT IT CANNOT DO, stated rather than left to be discovered: a `stores` row held in a variable named
 * for nothing (`$row->slug = ...`, `$x->slug = ...`) is invisible to A. That is narrowed by B and C
 * covering the ways such a row is usually obtained, and by the per-writer constraint assertions below
 * -- but it is a real limit, and the honest reason it is accepted is the alternative: the conjunction
 * "names a store AND assigns a slug anywhere in the method" matches 51 methods, most of them writing a
 * PRODUCT, CATEGORY or TAG slug, and a 51-row ratchet taxes every lane in the repository for one
 * column. If this census is ever widened, widen it to that and declare all 51.
 */
final class StoreSlugWriterCensusTest extends TestCase
{
    use ScansPhpMethods;

    /** A property write on a receiver named for a store. */
    private const PROPERTY_WRITE = '/\$[a-zA-Z_]*(?:[Ss]tore|[Bb]usiness)[a-zA-Z_]*\s*->\s*slug\s*=(?!=)/';

    /** A creation through the host `Store` model. `(new Store)->flushCache()` makes none and is not one. */
    private const MODEL_CREATE = '/\bStore::(?:create|firstOrNew|firstOrCreate|updateOrCreate|forceCreate|insert)\s*\(|\bnew\s+\\\\?(?:App\\\\Models\\\\)?Store\s*\(\s*[^)\s]/';

    /** A raw write to the table, reaching no model. */
    private const RAW_WRITE = '/table\(\s*[\'"]stores[\'"]\s*\)(?:(?!;).)*->\s*(?:update|insert|upsert|updateOrInsert)\s*\(/s';

    /**
     * `relative/path.php::method` => what that writer constrains.
     *
     * Keyed by METHOD, never by line: CLAUDE.md records a `\Log::warning` that moved from `:2014` to
     * `:2096` and was reported as undocumented -- *"the entry did not rot; the KEY rotted"*. And
     * And `AppSettingController::store()` is how SIX citations across `app/`, `tests/` and the security
     * queue named the second writer. That method EXISTS -- it is a different handler on the same
     * controller -- so `CitedMethodsExistTest` read every one of them as sound while all six sent a
     * reader to the wrong place: a citation can be stale while still pointing at plausible code. The
     * writer is `ThemeSettings()`, which this census's key says and a prose citation did not.
     *
     * @var array<string, string>
     */
    private const DECLARED_WRITERS = [
        // ---- the mint, and the four doors that call it. `User::slugs()` suffixes a reserved slug.
        'app/Http/Controllers/StoreController.php::store'
            => 'MINT: $store->slug = User::slugs($request->storename) right before the save for a merchant, Store::create() for the operator -- the store-create screen.',
        'app/Http/Controllers/StoreController.php::update'
            => 'MINT: $store->slug = User::slugs($request->storename) -- rename follows the store NAME, not a slug field.',
        'app/Http/Controllers/Auth/RegisteredUserController.php::store'
            => 'MINT: two Store::create() calls (merchant self-registration), both with User::slugs().',
        'app/Http/Controllers/Api/DashboardController.php::createStoreApi'
            => 'MINT: $store->slug = User::slugs() right before the save, from the Flutter app. THE WRITER THE LITERAL-KEYED DRAFT OF THIS CENSUS MISSED.',

        // ---- the rename doors, which REFUSE rather than suffix, because a merchant typing a name is told.
        'app/Http/Controllers/AppSettingController.php::ThemeSettings'
            => 'RENAME: $store->slug = $request->store_slug, behind Store::slugIsReserved() AND the only character rule in the application, regex:/^[a-z0-9-]+$/.',
        'app/Http/Controllers/Api/DashboardController.php::updateStoreOwnerInfo'
            => 'RENAME: $store->slug = Str::slug($validated[store_slug]), behind Store::slugIsReserved() on the slugged value.',

        // ---- the fourth writer: vendored, constrained host-side because the file is not edited.
        'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::updatedata'
            => 'RENAME, VENDORED: $store->slug = $request->slug with a uniqueness count and nothing else. Constrained by ModuleRouteManifest::STORE_SLUG_WRITERS + ModuleAdministrativeRouteGuard::mayWriteStoreSlug() (P1-SEC-99).',

        // ---- not merchant-reachable, declared so the set is complete rather than filtered.
        'packages/workdo/LynomiaChat/src/database/seeders/LynomiaStagingFixtureSeeder.php::storeFor'
            => 'DEV FIXTURE: Store::firstOrNew([slug => "staging-{$key}"]) in a seeder, not a request path.',
    ];

    /** @return list<string> every `.php` under `app/` and `packages/workdo/`, relative to the repository root */
    private function firstPartyAndVendoredFiles(): array
    {
        $files = [];

        foreach (['app', 'packages/workdo'] as $prefix) {
            $root = $this->repositoryRoot() . '/' . $prefix;

            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            ) as $entry) {
                if ($entry->isFile() && $entry->getExtension() === 'php') {
                    $files[] = $prefix . substr($entry->getPathname(), strlen($root));
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every method whose COMMENT-STRIPPED body matches any of the recognitions, as `relative::method`.
     *
     * Comment-stripped by `ScansPhpMethods::methodsIn()`, which drops T_COMMENT and T_DOC_COMMENT:
     * CLAUDE.md records eight occasions on which a census was satisfied -- or broken -- by prose about
     * the thing it measures, and this file's own docblock contains `$store->slug = `.
     *
     * @param  list<string>  $patterns
     * @return array<string, string> site => the first matching line, for the failure message
     */
    private function sites(array $patterns): array
    {
        $found = [];

        foreach ($this->firstPartyAndVendoredFiles() as $relative) {
            foreach ($this->methodsIn($relative) as $method) {
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $method['body']) !== 1) {
                        continue;
                    }

                    $line = '';

                    foreach (preg_split('/\n/', $method['body']) ?: [] as $candidate) {
                        if (preg_match($pattern, $candidate) === 1) {
                            $line = trim($candidate);
                            break;
                        }
                    }

                    $found[$relative . '::' . $method['name']] = $line;
                    break;
                }
            }
        }

        ksort($found);

        return $found;
    }

    public function test_the_recognitions_find_the_writer_this_census_exists_for(): void
    {
        /* PREMISE. A broken regex makes every set comparison below pass against an empty scan, and
           the writer that was missed for three corrections running is the one to pin. */
        $sites = $this->sites([self::PROPERTY_WRITE, self::MODEL_CREATE]);

        $this->assertArrayHasKey(
            'packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php::updatedata',
            $sites,
            'The recognition no longer finds the fourth writer, so this whole census is vacuous.'
        );

        $this->assertArrayHasKey(
            'app/Http/Controllers/Api/DashboardController.php::createStoreApi',
            $sites,
            'The recognition no longer finds the Flutter store-create door, which the literal-keyed '
            . 'first draft of this census missed.'
        );
    }

    public function test_every_writer_of_the_store_slug_is_declared(): void
    {
        $sites = $this->sites([self::PROPERTY_WRITE, self::MODEL_CREATE]);

        $undeclared = array_diff_key($sites, self::DECLARED_WRITERS);
        $vanished = array_diff_key(self::DECLARED_WRITERS, $sites);

        $this->assertSame([], array_map(
            fn (string $site, string $line) => $site . ' -> ' . $line,
            array_keys($undeclared),
            $undeclared
        ), implode("\n", [
            'A NEW WRITER OF `stores.slug` IS NOT DECLARED. The slug is the storefront\'s public identity',
            '(`cards/{slug}`, `api/{slug}/...`, and `{storeSlug?}/login` and `{storeSlug?}/register` in',
            'routes/customer.php). Say here what this writer constrains, and make sure it consults',
            '`Store::slugIsReserved()` -- a store slugged `platform` serves ITS customer sign-in and',
            'registration forms at the platform\'s own URLs, which is why that list exists. The writer set',
            'is documented on `Store::RESERVED_SLUGS`\' docblock; update it there, not in a fourth place.',
        ]));

        $this->assertSame([], array_keys($vanished),
            'A declared writer of `stores.slug` is gone. Delete its entry -- a stale one hides the next '
            . 'writer that reuses the method name, the same way a stale route key does in '
            . 'ModuleRouteManifest.');
    }

    public function test_no_writer_reaches_the_column_through_a_raw_query(): void
    {
        /* A raw builder write fires no model event, passes no mutator and is invisible to every
           model-level control -- CLAUDE.md records the stale-read half of the same hazard. There are
           none today; asserted so that the first one is a red build rather than a silent bypass. */
        $this->assertSame([], $this->sites([self::RAW_WRITE]),
            'A raw write to the `stores` table bypasses every control on the slug column.');
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function constraints(): array
    {
        return [
            'the mint reserves' => ['app/Models/User.php::slugs', ['Store::slugIsReserved']],
            'the store-create screen mints' => ['app/Http/Controllers/StoreController.php::store', ['User::slugs(']],
            'the store rename screen mints' => ['app/Http/Controllers/StoreController.php::update', ['User::slugs(']],
            'self-registration mints' => ['app/Http/Controllers/Auth/RegisteredUserController.php::store', ['User::slugs(']],
            'the Flutter store-create mints' => ['app/Http/Controllers/Api/DashboardController.php::createStoreApi', ['User::slugs(']],
            'the App Setting rename refuses' => ['app/Http/Controllers/AppSettingController.php::ThemeSettings', ['slugIsReserved', '^[a-z0-9-]+$']],
            'the Flutter rename refuses' => ['app/Http/Controllers/Api/DashboardController.php::updateStoreOwnerInfo', ['slugIsReserved', 'Str::slug']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('constraints')]
    public function test_each_host_writer_still_carries_the_constraint_it_is_declared_with(string $site, array $expected): void
    {
        [$relative, $method] = explode('::', $site, 2);

        $body = null;

        foreach ($this->methodsIn($relative) as $candidate) {
            if ($candidate['name'] === $method) {
                $body = $candidate['body'];
                break;
            }
        }

        $this->assertIsString($body, "the census names {$site}, which no longer exists");

        foreach ($expected as $needle) {
            $this->assertStringContainsString($needle, $body,
                "{$site} no longer carries `{$needle}`. The writer census declares it as the thing that "
                . 'constrains this door; without it the door is the fourth writer again.');
        }
    }

    public function test_the_vendored_writer_is_constrained_by_the_manifest_rather_than_by_an_edit(): void
    {
        $body = null;

        foreach ($this->methodsIn('packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php') as $candidate) {
            if ($candidate['name'] === 'updatedata') {
                $body = $candidate['body'];
                break;
            }
        }

        $this->assertIsString($body, 'the vendored writer is gone');

        /* The vendored file is NOT edited (ModuleRouteManifest records it as such, and P1-SEC-95
           closed this route's ownership half the same way), so the absence of a check in the handler
           is the premise of the host-side rule -- not an oversight. */
        $this->assertStringNotContainsString('slugIsReserved', $body,
            'The vendored handler now checks the reserved list itself. That is a vendored EDIT: either '
            . 'it is deliberate and this census and ModuleRouteManifest should say so, or a module '
            . 'update has brought in a different file.');

        /* `Route::any`: every verb reaches the same handler, and `input()` reads the query string, so
           a rule keyed on one verb is not a rule. */
        foreach (['DELETE', 'GET', 'OPTIONS', 'PATCH', 'POST', 'PUT'] as $verb) {
            $this->assertSame('slug',
                ModuleRouteManifest::storeSlugWriterKey($verb, 'marketing/Store/update/{id}'),
                "The host-side rule does not cover {$verb} on the vendored card-save route, which is "
                . 'declared with Route::any -- so that verb writes the storefront identity unjudged.');
        }
    }
}
