<?php

namespace Tests\Feature\Storefront;

use App\Console\Commands\BackfillImageVariants;
use App\Models\Category;
use App\Models\Store;
use App\Models\User;
use App\Observers\ProductImageVariantObserver;
use App\Observers\StorefrontImageVariantObserver;
use App\Services\ImageVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P03-MP-01` (b) -- THE BACKFILL FOR PICTURES UPLOADED BEFORE THE OBSERVERS EXISTED.
 * =================================================================================================
 *
 * The observers fire on `created` and on a `saved` whose column changed. A row nobody has touched
 * since they were installed fires neither, so its rungs were never written and the storefront is
 * served the original at every viewport -- which looks exactly like the feature being switched off.
 * `images:backfill-variants` is the only thing that reaches those rows.
 *
 * **THE FIXTURE HAS TO FIGHT THE OBSERVER TO EXIST.** Creating a row here GENERATES its rungs, so
 * "a picture uploaded before the observers" is built by creating the row and then deleting the
 * files -- {@see stripVariants()}. That is the honest simulation and it is also what the real
 * situation is: an original on disk with no variants beside it.
 *
 * REAL FILES ON THE REAL DISK, not `Storage::fake()`: `ImageVariants` reads through
 * `base_path()` with ordinary file functions, so a faked disk would put the fixture where nothing
 * under test can see it and every assertion here would be satisfied for the wrong reason -- the
 * sibling observer test records the same decision for the same reason.
 *
 * **WHAT THESE CASES ASSERT ON, DELIBERATELY: the filesystem and the command's own sentences, never
 * its table.** Parsing a Symfony table out of captured output is a second implementation of the
 * renderer and goes stale on a column change; the DRY RUN line and the two warnings are composed
 * with `sprintf()` from the figures themselves, so asserting their numbers asserts the figures.
 */
class ImageVariantBackfillTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** Far out of the way of any factory sequence, so `uploads/<id>` cannot collide. */
    private const STORE_ID = 987422;

    private const OTHER_STORE_ID = 987423;

    private User $merchant;

    /** @var list<string> */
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

            $this->folders[] = base_path('uploads/' . $id);
            mkdir(base_path('uploads/' . $id), 0o755, true);
        }

        $this->merchant = User::forceCreate([
            'name' => 'Backfill Merchant', 'email' => 'variant-backfill@example.test',
            'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        foreach ([self::STORE_ID => 'backfill-one', self::OTHER_STORE_ID => 'backfill-two'] as $id => $slug) {
            Store::forceCreate([
                'id' => $id, 'name' => 'Backfill ' . $id, 'email' => $slug . '@example.test',
                'slug' => $slug, 'theme_id' => 'greentic', 'created_by' => $this->merchant->id,
                'is_active' => 1, 'default_language' => 'en',
            ]);
        }

        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');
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

    /** Delete every rung that exists for this original — "uploaded before the observers". */
    private function stripVariants(string $path, int $storeId): void
    {
        foreach (ImageVariants::existing($path, $storeId) as $rung) {
            unlink(base_path($rung));
        }

        $this->assertSame([], ImageVariants::existing($path, $storeId),
            'premise: the fixture must start with no rungs, or the backfill has nothing to prove');
    }

    /** A category with one real picture in `image_path` and nothing in `icon_path`. */
    private function categoryWithPicture(string $name, int $storeId = self::STORE_ID, int $width = 900): array
    {
        $path = $this->writeOriginal($name, $storeId, $width, $width);

        $category = Category::forceCreate([
            'name' => ucfirst($name), 'slug' => $name . '-' . $storeId, 'status' => 1,
            'store_id' => $storeId, 'image_path' => $path,
        ]);

        return [$category, $path];
    }

    /**
     * `callCommand()` AND NOT `run()`: `PHPUnit\Framework\TestCase::run()` is `final`, and naming
     * a helper that reaches the renderer rather than the assertion -- *"Cannot override final
     * method"*, a FATAL at parse time, so the whole file including every unrelated case never runs.
     */
    private function callCommand(array $options = []): string
    {
        Artisan::call('images:backfill-variants', $options);

        return Artisan::output();
    }

    // =============================================================================================
    // 1. the two declarations this command reads rather than restates
    // =============================================================================================

    #[Test]
    public function test_the_column_map_is_the_union_of_both_observers_and_the_two_are_disjoint(): void
    {
        $product = ProductImageVariantObserver::COLUMNS;
        $storefront = StorefrontImageVariantObserver::COLUMNS;

        $this->assertSame([], array_intersect_key($product, $storefront),
            'the two observers both claim a model, so one map silently wins and the other model\'s '
            . 'columns are never walked. Decide which observer owns it.');

        $this->assertEqualsCanonicalizing(
            array_merge(array_keys($product), array_keys($storefront)),
            array_keys(BackfillImageVariants::columnMap()),
            'the backfill walks a different set of models than the observers generate for, so a '
            . 'model is either backfilled and not maintained or maintained and never backfilled'
        );

        foreach (BackfillImageVariants::columnMap() as $class => $columns) {
            $this->assertNotSame([], $columns, $class . ' is in the map with no column to read');
        }
    }

    #[Test]
    public function test_the_command_restates_no_column_name_of_its_own(): void
    {
        /*
         * COMMENT-STRIPPED. `CLAUDE.md` §3 gives eight measured instances of a census satisfied —
         * or broken — by prose about the thing it measures, and this file's own docblock names
         * `image_path` while explaining the fixture. The command's docblock names columns too.
         */
        /* A RELATIVE path: the trait computes the root itself, so that a plain TestCase can use it. */
        $source = $this->sourceWithoutComments('app/Console/Commands/BackfillImageVariants.php');

        $columns = array_unique(array_merge(...array_values(BackfillImageVariants::columnMap())));

        foreach ($columns as $column) {
            $this->assertStringNotContainsString(
                "'" . $column . "'",
                $source,
                'BackfillImageVariants spells `' . $column . '` itself. That is a second copy of a '
                . 'map the observers already declare, so a column renamed in one place keeps '
                . 'working in the other and the backfill quietly walks the wrong column. Read '
                . 'COLUMNS instead.'
            );
        }
    }

    // =============================================================================================
    // 2. the thing the command exists for
    // =============================================================================================

    #[Test]
    public function test_a_picture_uploaded_before_the_observers_is_found_and_the_dry_run_writes_nothing(): void
    {
        [, $path] = $this->categoryWithPicture('dry-run-cat');
        $this->stripVariants($path, self::STORE_ID);

        $applicable = ImageVariants::applicable($path, self::STORE_ID);
        $this->assertNotNull($applicable, 'premise: the fixture must be readable');
        $this->assertNotSame([], $applicable, 'premise: a 900px source must want at least one rung');

        $output = $this->callCommand(['--store' => (string) self::STORE_ID]);

        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString(
            count($applicable) . ' rung(s) across 1 row(s) would be written',
            $output,
            'the dry run must promise exactly the applicable rungs — no more (it would promise work '
            . 'no --apply can do) and no fewer (it would hide the gap it exists to report)'
        );

        $this->assertSame([], ImageVariants::existing($path, self::STORE_ID),
            'a run without --apply wrote files. The default must be the safe one.');
    }

    #[Test]
    public function test_apply_writes_the_applicable_rungs_and_a_second_run_finds_nothing_left(): void
    {
        [, $path] = $this->categoryWithPicture('apply-cat');
        $this->stripVariants($path, self::STORE_ID);

        $applicable = ImageVariants::applicable($path, self::STORE_ID);

        $this->callCommand(['--store' => (string) self::STORE_ID, '--apply' => true]);

        $this->assertSame(
            array_keys($applicable),
            array_keys(ImageVariants::existing($path, self::STORE_ID)),
            'the rungs on disk after --apply are not the rungs that apply'
        );

        foreach ($applicable as $rung) {
            $this->assertFileExists(base_path($rung));
        }

        /* Idempotent: the second pass has nothing to do and says so with a zero. */
        $second = $this->callCommand(['--store' => (string) self::STORE_ID]);

        $this->assertStringContainsString('0 rung(s) across 0 row(s) would be written', $second,
            'a second dry run still reports work outstanding, so either the write did not land or '
            . 'the denominator is wrong — which is exactly the candidates()-versus-applicable() '
            . 'mistake this command was built with and corrected');
    }

    #[Test]
    public function test_the_denominator_is_the_no_upscale_rule_and_not_the_candidate_list(): void
    {
        /*
         * THE CASE THE FIRST DRAFT FAILED. `candidates()` names all five widths; `generate()` writes
         * only those below the source's displayed width. A 900px original therefore has FIVE
         * candidates and FOUR applicable rungs, and a command keyed on the former reports one rung
         * missing for ever and promises it on every dry run.
         */
        [, $path] = $this->categoryWithPicture('upscale-cat', self::STORE_ID, 900);

        $candidates = ImageVariants::candidates($path, self::STORE_ID);
        $applicable = ImageVariants::applicable($path, self::STORE_ID);

        $this->assertCount(5, $candidates, 'premise: five rungs are nameable for any safe path');
        $this->assertNotNull($applicable);
        $this->assertSame([160, 320, 480, 768], array_keys($applicable),
            'the rung at or above the source width must not be wanted — widening adds no detail');

        $this->stripVariants($path, self::STORE_ID);
        $this->callCommand(['--store' => (string) self::STORE_ID, '--apply' => true]);

        $after = $this->callCommand(['--store' => (string) self::STORE_ID]);

        $this->assertStringContainsString('0 rung(s) across 0 row(s) would be written', $after);
        $this->assertStringNotContainsString('still absent after writing', $after);
    }

    #[Test]
    public function test_a_picture_narrower_than_every_rung_is_complete_with_no_variants_at_all(): void
    {
        [, $path] = $this->categoryWithPicture('tiny-cat', self::STORE_ID, 120);

        $applicable = ImageVariants::applicable($path, self::STORE_ID);

        $this->assertSame([], $applicable,
            'a 120px source is below the smallest rung, so no rung applies');

        $output = $this->callCommand(['--store' => (string) self::STORE_ID]);

        $this->assertStringContainsString('0 rung(s) across 0 row(s) would be written', $output,
            'a picture smaller than every rung was reported as a gap. It is complete.');
    }

    // =============================================================================================
    // 3. the branches that are NOT gaps, each counted apart
    // =============================================================================================

    #[Test]
    public function test_an_empty_column_and_a_remote_url_are_not_reported_as_work(): void
    {
        Category::forceCreate([
            'name' => 'No Picture', 'slug' => 'no-picture-' . self::STORE_ID, 'status' => 1,
            'store_id' => self::STORE_ID, 'image_path' => null, 'icon_path' => '',
        ]);

        Category::forceCreate([
            'name' => 'Remote Cover', 'slug' => 'remote-cover-' . self::STORE_ID, 'status' => 1,
            'store_id' => self::STORE_ID,
            'image_path' => 'https://cdn.example.test/elsewhere/tile.png',
        ]);

        $output = $this->callCommand(['--store' => (string) self::STORE_ID]);

        $this->assertStringContainsString('0 rung(s) across 0 row(s) would be written', $output,
            'a row with no picture, or one kept on another host, was counted as a missing rung. '
            . 'There is no local file to resize in either case and neither is this command\'s to fix.'
        );
        $this->assertStringNotContainsString('no determinable store', $output);
    }

    #[Test]
    public function test_a_resizable_path_with_no_determinable_store_is_counted_apart_and_never_promised(): void
    {
        /*
         * `categories.store_id` is `nullable()` with no foreign key, so this row is reachable. Its
         * path names a store folder, so `candidates()` with a null store id answers five rungs —
         * and `generate()` still refuses to write, because it will not drop bytes into a folder
         * nobody proved belongs to the saver. The figures must say so rather than promise the work.
         */
        $path = $this->writeOriginal('ownerless', self::STORE_ID);

        Category::forceCreate([
            'name' => 'Ownerless', 'slug' => 'ownerless-cat', 'status' => 1,
            'store_id' => null, 'image_path' => $path,
        ]);

        foreach (ImageVariants::existing($path, self::STORE_ID) as $rung) {
            unlink(base_path($rung));
        }

        $output = $this->callCommand();

        $this->assertStringContainsString('no determinable store', $output,
            'the ownerless row must be named, not silently dropped');
        $this->assertStringContainsString('0 rung(s) across 0 row(s) would be written', $output,
            'the ownerless row\'s rungs were promised. No run of this command will write them, so '
            . 'counting them makes every future run report outstanding work for ever.');

        /* And --apply really writes nothing for it, which is the claim the warning makes. */
        $this->callCommand(['--apply' => true]);

        $this->assertSame([], ImageVariants::existing($path, self::STORE_ID),
            'generate() wrote for a row whose owner cannot be proved');
    }

    // =============================================================================================
    // 4. the operator's arguments
    // =============================================================================================

    #[Test]
    public function test_dry_run_and_apply_together_are_refused_rather_than_one_winning(): void
    {
        $this->artisan('images:backfill-variants', ['--apply' => true, '--dry-run' => true])
            ->assertExitCode(2);
    }

    #[Test]
    public function test_a_store_id_that_is_not_an_integer_is_refused(): void
    {
        foreach (['5.9', '5abc', 'abc', ''] as $bad) {
            $this->artisan('images:backfill-variants', ['--store' => $bad])
                ->assertExitCode(2);
        }

        $this->artisan('images:backfill-variants', ['--store' => (string) self::STORE_ID])
            ->assertExitCode(0);
    }

    #[Test]
    public function test_an_unknown_model_is_refused_and_the_message_names_the_real_ones(): void
    {
        $this->artisan('images:backfill-variants', ['--model' => 'Invoice'])
            ->assertExitCode(2);

        Artisan::call('images:backfill-variants', ['--model' => 'Invoice']);
        $output = Artisan::output();

        foreach (array_keys(BackfillImageVariants::columnMap()) as $class) {
            $this->assertStringContainsString(class_basename($class), $output,
                'the refusal must name the models that do hold a picture, or the operator has to '
                . 'read the source to find out what to pass');
        }

        /* And a known one, spelled in any case, is accepted. */
        $this->artisan('images:backfill-variants', ['--model' => 'category'])
            ->assertExitCode(0);
    }

    #[Test]
    public function test_the_store_option_confines_the_write_to_one_tenant(): void
    {
        [, $mine] = $this->categoryWithPicture('mine', self::STORE_ID);
        [, $theirs] = $this->categoryWithPicture('theirs', self::OTHER_STORE_ID);

        $this->stripVariants($mine, self::STORE_ID);
        $this->stripVariants($theirs, self::OTHER_STORE_ID);

        $this->callCommand(['--store' => (string) self::STORE_ID, '--apply' => true]);

        $this->assertNotSame([], ImageVariants::existing($mine, self::STORE_ID),
            'the named store was not written');
        $this->assertSame([], ImageVariants::existing($theirs, self::OTHER_STORE_ID),
            '--store did not confine the work; another tenant\'s files were written');
    }

    #[Test]
    public function test_a_chunk_size_of_one_still_reaches_every_row(): void
    {
        [, $first] = $this->categoryWithPicture('chunk-one');
        [, $second] = $this->categoryWithPicture('chunk-two');

        $this->stripVariants($first, self::STORE_ID);
        $this->stripVariants($second, self::STORE_ID);

        $this->callCommand(['--store' => (string) self::STORE_ID, '--apply' => true, '--chunk' => '1']);

        foreach ([$first, $second] as $path) {
            $this->assertNotSame([], ImageVariants::existing($path, self::STORE_ID),
                'a chunk size of one skipped a row — chunkById must walk the key, not an offset');
        }
    }

    // =============================================================================================
    // 5. it is a filesystem backfill and not a database one
    // =============================================================================================

    #[Test]
    public function test_the_command_writes_no_database_row(): void
    {
        [$category, $path] = $this->categoryWithPicture('untouched-cat');
        $this->stripVariants($path, self::STORE_ID);

        $before = Category::withoutGlobalScopes()->whereKey($category->getKey())->first();
        $stamp = (string) $before->updated_at;

        $this->callCommand(['--store' => (string) self::STORE_ID, '--apply' => true]);

        $after = Category::withoutGlobalScopes()->whereKey($category->getKey())->first();

        $this->assertSame($stamp, (string) $after->updated_at,
            'the backfill restated updated_at, so every merchant is told their catalogue was '
            . 'edited by a job that only wrote image files');
        $this->assertNotSame([], ImageVariants::existing($path, self::STORE_ID),
            'premise: the run must actually have done its work for the assertion above to mean anything');
    }
}
