<?php

namespace Tests\Feature\Commerce;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;

/**
 * A REAL PRODUCT UPLOAD, DRIVEN THROUGH A REAL ROUTE, WRITES NOTHING INTO THE CHECKOUT.
 * =================================================================================================
 *
 * The sibling `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest` asks the DISK-level question:
 * is the `theme` disk rooted outside the repository during tests, and does a write through it
 * really land. This file asks the one that was actually measured going wrong -- a product POST with
 * a cover image and a gallery image, through the shipped admin app's own endpoint, leaving real
 * JPEGs in `git status`.
 *
 * MEASURED ON THIS WORKTREE, 2026-12-01, with `Storage::fake()` removed from
 * `Tests\TestCase::setUp()` by a one-line mutation and 443 files tracked under `uploads/`:
 *
 *     php artisan test <5 upload-driving Feature files>
 *     -> 267 passed; `find uploads -type f` 443 -> 461
 *     ?? uploads/2/12_1796166786_cover.jpg          (9 of these)
 *     ?? uploads/uploads/2/19_1796166783_one.jpg    (9 of these)
 *
 * Eighteen files, and ALL 267 TESTS STILL PASSED -- which is the whole reason this file exists.
 * Nothing in the suite could see it.
 *
 * TWO SPELLINGS, AND THAT IS PRODUCT BEHAVIOUR, NOT A TEST ARTEFACT. The cover goes through
 * `Utility::upload_file()`, whose local branch writes to the `$path` it was given. The gallery goes
 * through `Utility::keyWiseUpload_file()`, whose local branch PREPENDS `uploads/` to the same
 * argument (`app/Models/Utility.php:1085`) -- and every caller already builds that argument as
 * `uploads/<store id>`. So one product stores its cover at `uploads/<id>/` and its gallery at
 * `uploads/uploads/<id>/`, from the SAME request. MEASURED rather than inferred:
 * `git ls-files uploads/ | grep -c '^uploads/uploads/'` is **122 of the 443**, across six store ids
 * (2, 3, 11, 15, 16, 19), so the doubled prefix IS WHAT PRODUCTION WRITES. `.gitignore`,
 * `App\Services\StoredUpload` and `App\Services\StoredPathPolicy` all already document it.
 *
 * NOTHING HERE CHANGES IT. This file PINS both spellings as they are, so the clean-tree assertion
 * cannot be satisfied by an upload that silently stopped happening, and so a future change to
 * either prefix is read rather than absorbed.
 *
 * WHAT MAKES THE CLEAN-TREE ASSERTION NON-VACUOUS. On its own, "no new file under
 * `base_path('uploads')`" is also what a 404, a failed validator, a refused request and a
 * `throw => false` disk that silently dropped the write all produce. So every one of those is
 * asserted against FIRST: the route exists, the validator passed, the product row was written, and
 * BOTH images are readable back off the faked disk at their two different prefixes. Only then is
 * the working tree compared, by a recursive snapshot taken before the request.
 */
class ProductUploadStaysOutOfTheWorkingTreeTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Paths this test found in the working tree that were not there before, relative to
     * `base_path('uploads')`.
     *
     * Recorded BEFORE the assertion and removed in `tearDown()`, so that a FAILING run -- which is
     * what a mutation run and a real regression both look like -- does not itself leave files under
     * the one path `.github/scripts/guard-no-new-root-uploads.sh` refuses. A guard that soils the
     * checkout when it fires hands the next `git add -A` exactly what this change exists to stop,
     * and the sibling Unit file did precisely that until 2026-12-01: its mutation run left
     * `?? uploads/__ratchet__/af9c28157fcb.txt` behind, measured.
     *
     * @var list<string>
     */
    private array $addedToTheWorkingTree = [];

    protected function tearDown(): void
    {
        foreach ($this->addedToTheWorkingTree as $relative) {
            @unlink(base_path('uploads/' . $relative));
        }

        // and the directories they were written into, only while they are empty. `@rmdir` refuses
        // a non-empty directory, so a tracked `uploads/2/` with 188 real files in it is safe.
        foreach ($this->addedToTheWorkingTree as $relative) {
            $directory = base_path('uploads/' . $relative);

            while (($directory = dirname($directory)) !== base_path('uploads')) {
                @rmdir($directory);
            }
        }

        $this->addedToTheWorkingTree = [];

        parent::tearDown();
    }

    /**
     * A merchant with a store, a category and a plan.
     *
     * The plan is not optional: `Api\DashboardController::AddProduct()` reads `max_products` off it
     * and answers HTTP 500 for a principal with none, which would make a "nothing was written to
     * the tree" assertion hold against a request that never reached an uploader. Store 1 is burned
     * first because `getCurrentStore()` answers the literal 1 for a principal with an empty
     * `current_store`, which would collapse the store under test with the fallback -- the same
     * reason `BackorderChoiceIsExplicitTest::tenant()` gives, and this fixture is that one.
     *
     * @return array{merchant: User, store: \App\Models\Store, category: int}
     */
    private function tenant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::find($merchant->id), 'Create Product');

        $merchant = User::find($merchant->id);
        $merchant->plan_id = \DB::table('plans')->insertGetId([
            'name' => 'upload-tree-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->save();

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'category' => (int) \DB::table('categories')->insertGetId([
                'name' => 'Textiles',
                'slug' => 'textiles-' . uniqid(),
                'trending' => 0,
                'status' => 1,
                'store_id' => $store->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]),
        ];
    }

    public function test_a_product_created_with_images_leaves_the_working_tree_untouched(): void
    {
        $f = $this->tenant();
        $storeId = (int) $f['store']->id;

        $before = $this->snapshotOfTheUploadsTree();
        $this->assertNotSame(
            [],
            $before,
            'premise: the repository-root uploads/ tree reads as EMPTY, so a "nothing was added" '
            . 'comparison is measuring a directory this test cannot see. 443 files are tracked there.'
        );

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $f['merchant']->createToken('flutter')->plainTextToken
        )->post('/api/admin/addproduct', [
            'store_id' => $storeId,
            'name' => 'TreeScarf',
            'category_id' => $f['category'],
            'description' => 'a description',
            'price' => 10,
            'product_stock' => 7,
            'trending' => 0,
            'variant_product' => 0,
            'status' => 1,
            'track_stock' => 1,
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ]);

        // ─────────────────────────────────────────────── the premises, before the absence assertion
        $body = (string) $response->getContent();
        $this->assertNotSame(404, $response->status(),
            'premise: api/admin/addproduct is not routed, so no uploader ran.');
        $this->assertStringNotContainsString('field is required', $body,
            'premise: the VALIDATOR refused the request, so no uploader ran. Body: '
            . substr($body, 0, 300));

        $created = \DB::table('products')->where('name', 'TreeScarf')->first();
        $this->assertNotNull($created,
            'premise: no product row was written, so nothing was uploaded. Body: '
            . substr($body, 0, 300));

        $cover = (string) ($created->cover_image_path ?? '');
        $this->assertStringStartsWith('uploads/' . $storeId . '/', $cover,
            'premise: the cover image was not stored at `uploads/<store id>/` -- '
            . '`Utility::upload_file()` is no longer the writer this case measures. Stored: ' . $cover);
        $this->assertTrue(
            Storage::disk('theme')->exists($cover),
            'premise/liveness: the cover image is not on the `theme` disk at ' . $cover . ', so the '
            . 'upload did not happen and the clean-tree assertion below would hold for the wrong '
            . 'reason. The disk carries `throw => false`, so a dropped write is silent.'
        );

        $gallery = (string) \DB::table('product_images')
            ->where('product_id', $created->id)
            ->value('image_path');
        $this->assertStringStartsWith('uploads/uploads/' . $storeId . '/', $gallery,
            'premise: the gallery image was not stored at the DOUBLED prefix '
            . '`uploads/uploads/<store id>/`. `Utility::keyWiseUpload_file()` prepends `uploads/` to '
            . 'a `$dir` its callers already build as `uploads/<store id>` '
            . '(app/Models/Utility.php:1085), and 122 of the 443 tracked files sit at that prefix. '
            . 'This file PINS that behaviour rather than changing it. Stored: ' . $gallery);
        $this->assertTrue(
            Storage::disk('theme')->exists($gallery),
            'premise/liveness: the gallery image is not on the `theme` disk at ' . $gallery . '.'
        );

        // ───────────────────────────────────────────────────────────────────── and now the defect
        $after = $this->snapshotOfTheUploadsTree();
        $added = array_values(array_diff($after, $before));
        $this->addedToTheWorkingTree = $added;              // removed in tearDown, pass or fail

        $this->assertSame(
            [],
            $added,
            'A PRODUCT UPLOAD DEPOSITED REAL FILES IN THE REPOSITORY WORKING TREE. These show up in '
            . '`git status` as untracked, a `git add -A` commits them -- which has happened once '
            . 'already, 443 tracked files became 455 -- and '
            . '.github/scripts/guard-no-new-root-uploads.sh then fails a required CI job, because a '
            . 'file that exists under the repository-root uploads/ is served directly by the '
            . 'webserver with no application and no authorisation (P1-OWN-10, owner decision 11). '
            . 'The `theme` disk root is base_path(\'\'); Tests\\TestCase::setUp() fakes it so this '
            . 'cannot happen. Added: ' . implode(', ', $added)
        );
    }

    /**
     * Every path under the repository-root `uploads/`, relative and sorted.
     *
     * Taken before AND after the request rather than asserting a list of expected names: the
     * handler names each file `rand(10, 100) . '_' . time() . '_' . <original>`, so they cannot be
     * predicted, and a diff of the whole tree catches a write at a prefix nobody thought to look
     * under -- which is the shape of the doubled `uploads/uploads/` path, found by accident.
     *
     * @return list<string>
     */
    private function snapshotOfTheUploadsTree(): array
    {
        $root = base_path('uploads');

        if (! is_dir($root)) {
            return [];
        }

        $paths = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        ) as $entry) {
            if ($entry->isFile()) {
                $paths[] = str_replace($root . DIRECTORY_SEPARATOR, '', $entry->getPathname());
            }
        }

        sort($paths);

        return $paths;
    }
}
