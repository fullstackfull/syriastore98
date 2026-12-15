<?php

namespace Tests\Feature\Storefront;

use App\Models\Blog;
use App\Models\Category;
use App\Models\ProductBrand;
use App\Models\Store;
use App\Models\Testimonial;
use App\Models\User;
use App\Observers\StorefrontImageVariantObserver;
use App\Services\ImageVariants;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE FOUR NON-PRODUCT STOREFRONT PICTURES REALLY GET VARIANTS, AND THE MARKUP REALLY OFFERS THEM.
 * =================================================================================================
 *
 * GAP-274 / `P03-A-03`. `ProductImageVariantObserver` has covered `products.cover_image_path` and
 * `product_images.image_path` since the first GAP-274 slice. Nothing covered the other four tables
 * a storefront picture is stored in, so a category icon, a brand logo, a blog cover and a
 * reviewer's avatar had **no variant on disk whatever the markup asked for** -- and that is the
 * failure mode worth naming, because it is invisible from either end on its own:
 * `storefront_webp_source()` returns an EMPTY STRING when no variant exists, so a `<picture>` wrap
 * over an uncovered column renders a perfectly valid page that silently delivers nothing but the
 * original. A markup test passes. A generation test passes. The feature is off.
 *
 * SO THIS FILE DRIVES THE WHOLE CHAIN, in the order a defect would hide in:
 *
 *   1. the observer is bound -- asked of the EVENT DISPATCHER, not of the provider's source, so a
 *      registration that was deleted, renamed or shadowed answers here rather than in a grep;
 *   2. the declared columns are the registered models' columns -- in both directions, and against
 *      `Schema`, so a column renamed in a migration cannot leave the map pointing at nothing;
 *   3. `gd` really writes the rungs, for every column of every one of the four models;
 *   4. the `saved` guard really guards -- a save that changes nothing generates nothing;
 *   5. a row whose path names ANOTHER store's folder gets nothing (the confinement, measured here
 *      because the observer is the thing that chooses which store id to hand `generate()`, and
 *      CLAUDE.md records four defects from taking that from request input instead of the row);
 *   6. the rendered home page of each of the three themes really carries a `<source>` for the
 *      elements this slice wrapped.
 *
 * REAL FILES, NOT `Storage::fake()` -- for the reason `ImageVariantGenerationTest`'s docblock sets
 * out at length and which is not re-derived here: `ImageVariants` resolves through
 * `realpath(base_path(...))` and `gd` reads with ordinary file functions, so a faked disk would put
 * the fixture where `base_path()` cannot see it and every assertion below would be satisfied by
 * "there was no original". `setUp()` asserts the folder is not already there and `tearDown()`
 * removes it.
 */
class StorefrontImageVariantObserverTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** Forced as the store's id so that "the route's store", "the folder" and "the id handed to generate()" are ONE number. */
    private const STORE_ID = 987322;

    /** A second tenant, for the confinement case. */
    private const OTHER_STORE_ID = 987323;

    private User $merchant;
    private Store $store;

    /**
     * EVERY uploads folder this test created, so `tearDown()` can remove the ones a FAILING case
     * never reached -- the theme case below makes one per store and the store ids are
     * auto-increment, so a leftover folder made the next run fail in `mkdir()` rather than in the
     * assertion that was really broken. Found exactly that way.
     *
     * @var list<string>
     */
    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        foreach ([self::STORE_ID, self::OTHER_STORE_ID] as $id) {
            $this->assertDirectoryDoesNotExist(
                base_path('uploads/' . $id),
                'premise: uploads/' . $id . ' must not exist yet, or what is read back could be a previous run\'s'
            );

            $this->makeFolder((int) $id);
        }

        $this->merchant = User::forceCreate([
            'name' => 'Variant Observer Merchant', 'email' => 'variant-observer@example.test',
            'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $this->store = Store::forceCreate([
            'id' => self::STORE_ID,
            'name' => 'Variant Observer Store', 'email' => 'variant-observer-store@example.test',
            'slug' => 'variant-observer-store', 'theme_id' => 'greentic',
            'created_by' => $this->merchant->id, 'is_active' => 1, 'default_language' => 'en',
        ]);

        Store::forceCreate([
            'id' => self::OTHER_STORE_ID,
            'name' => 'Other Tenant', 'email' => 'variant-observer-other@example.test',
            'slug' => 'variant-observer-other', 'theme_id' => 'greentic',
            'created_by' => $this->merchant->id, 'is_active' => 1, 'default_language' => 'en',
        ]);

        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');
    }

    /** An uploads folder for one store, remembered so tearDown removes it however this case ends. */
    private function makeFolder(int $id): void
    {
        $this->folders[] = base_path('uploads/' . $id);

        if (! is_dir(base_path('uploads/' . $id))) {
            mkdir(base_path('uploads/' . $id), 0o755, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_unique($this->folders) as $folder) {
            foreach (['variants', ''] as $sub) {
                $dir = rtrim($folder . '/' . $sub, '/');

                if (! is_dir($dir)) {
                    continue;
                }

                foreach ((array) glob($dir . '/*') as $entry) {
                    if (is_file($entry)) {
                        unlink($entry);
                    }
                }

                @rmdir($dir);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** A real image on the real disk, returned as its stored path. */
    private function writeOriginal(string $name, int $storeId = self::STORE_ID, int $width = 900, int $height = 900): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 70, 140, 110));
        $relative = 'uploads/' . $storeId . '/' . $name . '.png';
        imagepng($image, base_path($relative));
        imagedestroy($image);

        return $relative;
    }

    /**
     * One row of each of the four models, every picture column filled with its own real original.
     *
     * @return array<class-string, Model>
     */
    private function oneOfEach(?int $storeId = null): array
    {
        $storeId ??= self::STORE_ID;

        return [
            Category::class => Category::forceCreate([
                'name' => 'Spices', 'slug' => 'spices-' . $storeId, 'status' => 1,
                'store_id' => $storeId,
                'image_path' => $this->writeOriginal('cat-tile-' . $storeId, $storeId),
                'icon_path' => $this->writeOriginal('cat-icon-' . $storeId, $storeId),
            ]),
            ProductBrand::class => ProductBrand::forceCreate([
                'name' => 'Aleppo Works', 'slug' => 'aleppo-works-' . $storeId, 'status' => 1,
                'store_id' => $storeId, 'created_by' => $this->merchant->id,
                'logo' => $this->writeOriginal('brand-logo-' . $storeId, $storeId),
            ]),
            Blog::class => Blog::forceCreate([
                'title' => 'How we roast', 'slug' => 'how-we-roast-' . $storeId,
                'store_id' => $storeId,
                'cover_image_path' => $this->writeOriginal('blog-cover-' . $storeId, $storeId),
            ]),
            Testimonial::class => Testimonial::forceCreate([
                'username' => 'Lina', 'description' => 'Arrived quickly.', 'rating_no' => 5,
                /* `testimonials.category_id` is `->default(0)->nullable()` with a FOREIGN KEY onto
                 * `categories`, and no category has id 0 -- so the DEFAULT violates the constraint and
                 * an insert that omits the column fails outright. Named explicitly. */
                'category_id' => null,
                'status' => 1, 'store_id' => $storeId,
                'avatar' => $this->writeOriginal('avatar-' . $storeId, $storeId),
            ]),
        ];
    }

    // =============================================================================================
    // 1. the observer is bound -- asked of the dispatcher
    // =============================================================================================

    #[Test]
    public function test_the_observer_is_bound_to_every_model_it_declares_a_column_for(): void
    {
        /*
         * ASKED OF THE EVENT DISPATCHER AND NOT OF THE PROVIDER'S SOURCE. A `::observe()` line can
         * be present and still not be in effect -- the provider's `boot()` can return early, the
         * class can be registered under a different name, a later registration can replace it -- and
         * a source grep would read all three as wired. `hasListeners()` is what the model will
         * really consult when a row is saved.
         */
        foreach (array_keys(StorefrontImageVariantObserver::COLUMNS) as $model) {
            foreach (['created', 'saved'] as $event) {
                $this->assertTrue(
                    Model::getEventDispatcher()->hasListeners('eloquent.' . $event . ': ' . $model),
                    $model . ' has no `' . $event . '` listener, so no variant is generated for it however '
                    . 'the storefront markup is written -- and `storefront_webp_source()` answers an empty '
                    . 'string when there is no variant, so the page would still render and the feature '
                    . 'would simply be off.'
                );
            }
        }
    }

    #[Test]
    public function test_the_declared_models_are_the_registered_ones(): void
    {
        /*
         * BOTH DIRECTIONS, over the provider's COMMENT-STRIPPED source -- CLAUDE.md §3 gives eight
         * measured instances of a census satisfied by prose about the thing it measures, and the
         * block above these registrations names all four models in a comment.
         *
         * A model registered WITHOUT an entry in `COLUMNS` silently generates nothing (the observer
         * loops over an empty column list), which is the exact shape this map was declared to make
         * loud; an entry with no registration never runs at all.
         */
        $source = $this->sourceWithoutComments('app/Providers/AppServiceProvider.php');

        preg_match_all(
            '/\\\\?(App\\\\Models\\\\[A-Za-z0-9_]+)::observe\(\s*\\\\?App\\\\Observers\\\\StorefrontImageVariantObserver::class\s*\)/',
            $source,
            $m
        );

        $registered = array_values(array_unique($m[1] ?? []));
        sort($registered);

        $declared = array_keys(StorefrontImageVariantObserver::COLUMNS);
        sort($declared);

        $this->assertSame($declared, $registered,
            "the models registered to StorefrontImageVariantObserver and the models it declares a\n"
            . "picture column for have diverged. A registration without a column generates nothing;\n"
            . 'a column without a registration never runs.');
    }

    /**
     * THE COLUMN MAP, PINNED AS LITERALS -- WRITTEN IN RESPONSE TO A SURVIVING MUTATION.
     *
     * Dropping `icon_path` from `COLUMNS` left every case in this file GREEN, because each of them
     * iterated `COLUMNS` to build its expectation: removing a column removed the assertion about it
     * at the same time. A case that takes its expectation from the thing under test cannot see that
     * thing change -- CLAUDE.md records the same hole twice, and this slice met it twice.
     *
     * So the five columns are named here, and `COLUMNS` is where the production code reads them.
     * `test_every_declared_column_is_a_real_column_on_its_table` then checks these names against
     * `Schema`, which is the half that notices a migration renaming one.
     */
    #[Test]
    public function test_the_column_map_is_the_measured_one(): void
    {
        $this->assertSame(
            [
                Category::class => ['image_path', 'icon_path'],
                ProductBrand::class => ['logo'],
                Blog::class => ['cover_image_path'],
                Testimonial::class => ['avatar'],
            ],
            StorefrontImageVariantObserver::COLUMNS,
            "the set of storefront picture columns changed. A column REMOVED here stops generating\n"
            . "silently -- the page still renders, `storefront_webp_source()` just answers an empty\n"
            . 'string -- so nothing but this literal says it is gone.'
        );
    }

    #[Test]
    public function test_every_declared_column_is_a_real_column_on_its_table(): void
    {
        foreach (StorefrontImageVariantObserver::COLUMNS as $model => $columns) {
            /** @var Model $instance */
            $instance = new $model();

            foreach ($columns as $column) {
                $this->assertTrue(
                    Schema::hasColumn($instance->getTable(), $column),
                    $instance->getTable() . ' has no `' . $column . '` column, so the observer reads null for it '
                    . 'and generates nothing -- which is indistinguishable from a merchant who uploaded no image.'
                );
            }

            $this->assertTrue(
                Schema::hasColumn($instance->getTable(), 'store_id'),
                $instance->getTable() . ' has no `store_id`, so the observer cannot tell `generate()` which '
                . 'tenant owns the folder and the confinement falls back to the path alone.'
            );
        }
    }

    // =============================================================================================
    // 2. gd really writes them
    // =============================================================================================

    #[Test]
    public function test_a_new_row_gets_variants_for_every_picture_column_it_declares(): void
    {
        $rows = $this->oneOfEach();

        /* THE LIST IS LITERAL HERE, not read from `COLUMNS`. See
         * `test_the_column_map_is_the_measured_one`: a mutation that dropped `icon_path` from the
         * map left this case green when it iterated the map, because the removal took the assertion
         * with it. */
        foreach ([
            Category::class => ['image_path', 'icon_path'],
            ProductBrand::class => ['logo'],
            Blog::class => ['cover_image_path'],
            Testimonial::class => ['avatar'],
        ] as $model => $columns) {
            foreach ($columns as $column) {
                $path = (string) $rows[$model]->{$column};

                $this->assertFileExists(base_path($path),
                    'premise: the fixture original for ' . $model . '::' . $column . ' is not on disk, so '
                    . 'nothing below is about generation');

                $this->assertNotSame([], ImageVariants::existing($path, self::STORE_ID),
                    $model . '::' . $column . ' got no variants when the row was created. Laravel\'s '
                    . '`performInsert()` never calls `syncChanges()`, so a `saved`-only hook sees '
                    . '`wasChanged()` as FALSE on a new row -- which is why `created` is hooked too.');
            }
        }
    }

    #[Test]
    public function test_the_rungs_written_are_the_ladder_below_the_original(): void
    {
        /* The ladder itself is `ImageVariantPathTest`'s subject; what is asserted here is that the
         * observer hands `generate()` a path and a store it can actually act on -- a wrong store id
         * produces an EMPTY result, not an error, so "some variants exist" is the real signal. */
        $category = Category::forceCreate([
            'name' => 'Ladder', 'slug' => 'ladder-cat', 'status' => 1, 'store_id' => self::STORE_ID,
            'icon_path' => $this->writeOriginal('ladder-icon', self::STORE_ID, 500, 500),
        ]);

        $widths = [];

        foreach (ImageVariants::existing((string) $category->icon_path, self::STORE_ID) as $width => $relative) {
            $widths[] = $width;
            $this->assertFileExists(base_path($relative), 'existing() named a file that is not there');
            $this->assertStringEndsWith('.webp', $relative);
        }

        sort($widths);

        $this->assertSame([160, 320, 480], $widths,
            'a 500px original should get the three rungs below it and none above; got '
            . implode(', ', $widths));
    }

    // =============================================================================================
    // 3. the `saved` guard
    // =============================================================================================

    #[Test]
    public function test_a_changed_picture_column_generates_for_the_new_path(): void
    {
        $brand = ProductBrand::forceCreate([
            'name' => 'Rotating Logo', 'slug' => 'rotating-logo', 'status' => 1,
            'store_id' => self::STORE_ID, 'created_by' => $this->merchant->id,
            'logo' => $this->writeOriginal('logo-before'),
        ]);

        $after = $this->writeOriginal('logo-after');

        $this->assertSame([], ImageVariants::existing($after, self::STORE_ID),
            'premise: the replacement must have no variants before the save, or the assertion below '
            . 'would pass on the fixture rather than on the observer');

        $brand->logo = $after;
        $brand->save();

        $this->assertNotSame([], ImageVariants::existing($after, self::STORE_ID),
            'replacing a brand logo generated nothing, so the `saved` arm is not running');
    }

    #[Test]
    public function test_a_save_that_does_not_touch_the_picture_generates_nothing(): void
    {
        /*
         * THE GUARD IS THE WHOLE POINT OF `wasChanged()`: without it every save of a category --
         * a rename, a status flip, a merchant reordering the home page -- would re-run up to five
         * `gd` resizes per column. The variants being idempotent does not make that free; it makes
         * it silent.
         */
        $category = Category::forceCreate([
            'name' => 'Untouched', 'slug' => 'untouched-cat', 'status' => 1, 'store_id' => self::STORE_ID,
            'icon_path' => $this->writeOriginal('untouched-icon'),
        ]);

        $variants = ImageVariants::existing((string) $category->icon_path, self::STORE_ID);

        $this->assertNotSame([], $variants, 'premise: creation must have generated something');

        /*
         * THE VARIANTS ARE DELETED FIRST, AND THAT IS THE WHOLE INSTRUMENT -- WRITTEN IN RESPONSE
         * TO A SURVIVING MUTATION.
         *
         * The first version of this case back-dated the files' mtimes and asserted they had not
         * moved. Replacing `wasChanged($column)` with `true` SURVIVED it, for a reason worth
         * recording: `ImageVariants::generate()` SKIPS a rung already on disk, so re-running it
         * rewrites nothing and the mtimes are identical whether or not the guard is there. The
         * extra work is real -- a re-decode of the source per column on every save -- but it leaves
         * no trace in the files, which is exactly why "idempotent" does not make an ungated hook
         * harmless.
         *
         * With the rungs REMOVED, the two behaviours finally differ: a guarded `saved` leaves them
         * absent and an ungated one puts them straight back.
         */
        foreach ($variants as $relative) {
            unlink(base_path($relative));
        }

        $this->assertSame([], ImageVariants::existing((string) $category->icon_path, self::STORE_ID),
            'premise: the rungs must really be gone before the save below');

        $category->name = 'Untouched, renamed';
        $category->save();

        $this->assertSame(
            [],
            ImageVariants::existing((string) $category->icon_path, self::STORE_ID),
            'a save that changed only the name re-generated the icon, so the column guard is not '
            . 'guarding: every category save now costs a source decode per picture column, every '
            . 'rename and every status flip, for nothing.'
        );
    }

    // =============================================================================================
    // 4. the confinement -- the store comes from the ROW
    // =============================================================================================

    #[Test]
    public function test_a_row_whose_picture_lives_in_another_tenants_folder_gets_nothing(): void
    {
        /*
         * The observer hands `generate()` `$model->store_id` AS PERSISTED. CLAUDE.md records a
         * tenant predicate built from caller-supplied input as the shape of four separate defects,
         * and this is the point at which that choice is made for five columns at once.
         *
         * The row belongs to store A; the path names store B's folder. Nothing may be written --
         * neither into B's folder (one merchant doing work in another's directory) nor into A's
         * (the path is not A's to resize).
         */
        $foreign = $this->writeOriginal('foreign-icon', self::OTHER_STORE_ID);

        $category = Category::forceCreate([
            'name' => 'Borrowed', 'slug' => 'borrowed-cat', 'status' => 1,
            'store_id' => self::STORE_ID,
            'icon_path' => $foreign,
        ]);

        $this->assertSame([], ImageVariants::existing($foreign, self::OTHER_STORE_ID),
            'a row owned by store ' . self::STORE_ID . ' caused a write into store '
            . self::OTHER_STORE_ID . "'s folder");

        $this->assertFalse(
            is_dir(base_path('uploads/' . self::OTHER_STORE_ID . '/variants')),
            'the other tenant\'s variants directory was created by this store\'s save'
        );

        $this->assertSame([], ImageVariants::existing((string) $category->icon_path, self::STORE_ID));
    }

    // =============================================================================================
    // 5. the rendered page -- the whole chain, per theme
    // =============================================================================================

    /**
     * EVERY THEME THAT WRAPS ONE OF THESE OFFERS IT ON THE REAL HOME PAGE.
     *
     * The three `main_file.blade.php` copies wrap different elements -- greentic a category icon, a
     * brand logo and a reviewer avatar; techzonix a category icon and a reviewer avatar; stylique a
     * reviewer avatar -- so a single-theme render would prove one third of this.
     *
     * `getFinder()->flush()` BEFORE EACH PAGE, which is load-bearing and not hygiene: Laravel's
     * `FileViewFinder` memoises resolved view names and `Theme::set()`'s `prependLocation()` does
     * not clear the memo, so the first `main_file` resolved in this PHPUnit process would otherwise
     * answer for all three stores and this case would measure one theme three times. CLAUDE.md
     * records a mutation surviving for exactly that reason.
     */
    #[Test]
    public function test_each_theme_home_page_offers_webp_for_the_elements_it_wraps(): void
    {
        $expected = [
            'greentic' => 3,
            'techzonix' => 2,
            'stylique' => 1,
        ];

        foreach ($expected as $theme => $count) {
            $store = Store::forceCreate([
                'name' => 'Theme ' . $theme, 'email' => 'variant-' . $theme . '@example.test',
                'slug' => 'variant-' . $theme, 'theme_id' => $theme,
                'created_by' => $this->merchant->id, 'is_active' => 1, 'default_language' => 'en',
            ]);

            $this->makeFolder((int) $store->id);

            Category::forceCreate([
                'name' => 'Spices', 'slug' => 'spices-' . $store->id, 'status' => 1,
                'store_id' => $store->id,
                'icon_path' => $this->writeOriginal('icon', (int) $store->id),
            ]);
            ProductBrand::forceCreate([
                'name' => 'Aleppo Works', 'slug' => 'aleppo-' . $store->id, 'status' => 1,
                'store_id' => $store->id, 'created_by' => $this->merchant->id,
                'logo' => $this->writeOriginal('logo', (int) $store->id),
            ]);
            Testimonial::forceCreate([
                'username' => 'Lina', 'description' => 'Arrived quickly.', 'rating_no' => 5,
                'status' => 1, 'store_id' => $store->id, 'category_id' => null,
                'avatar' => $this->writeOriginal('avatar', (int) $store->id),
            ]);

            $this->app['view']->getFinder()->flush();

            $response = $this->get('/' . $store->slug . '/home');

            $this->assertSame(200, $response->status(),
                'premise: ' . $theme . "'s home page did not render (HTTP " . $response->status() . ')');

            $html = (string) $response->getContent();

            preg_match_all('/<picture\b.*?<\/picture>/s', $html, $blocks);

            $withSource = 0;

            foreach ($blocks[0] as $block) {
                if (str_contains($block, '<source') && str_contains($block, 'image/webp')) {
                    $withSource++;
                }
            }

            $this->assertSame($count, $withSource, sprintf(
                "%s's home page offers %d WebP sources rather than %d. An uncovered column renders a\n"
                . "valid page with NO <source> at all -- `storefront_webp_source()` answers an empty\n"
                . 'string -- so this count is the only thing that says the generation point exists.',
                $theme, $withSource, $count
            ));
        }
    }
}
