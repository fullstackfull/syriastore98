<?php

namespace Tests\Feature\Security;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * P1-INV-08 / S38-1 — the merchant category surface.
 * =============================================================================================
 *
 * `CategoryController::destroy` is the most destructive cross-tenant route found on this
 * milestone, and it is destructive in a way a database rollback cannot undo.
 *
 * `Category` DOES carry `BelongsToStore` (`app/Models/Category.php:14`) but is ABSENT from
 * `config/tenancy.php`'s `scoped_models`, and absence from the allowlist is the half that
 * decides: `StoreScope::isActiveFor()` short-circuits for an unlisted model, so the trait adds no
 * predicate for any principal and `Category::find($id)` reaches every tenant. CLAUDE.md insists
 * on both halves of that check for exactly this reason -- an earlier draft of this docblock said
 * the model carries no trait, which is false. The method's only
 * authorization was `isAbleTo('Delete Product Category')` — *may this user delete categories*,
 * never *may this user delete THIS category*. It then iterated `$mainCategory->product_details`
 * (a plain `hasMany(Product::class, 'category_id')` on the equally unscoped `Product`) and called
 * `Product::productImageDelete()` on each, which UNLINKS FROM DISK every product image, the cover
 * image, the downloadable product and the preview video, and deletes all `product_images` and all
 * `product_variants` rows — the stock with them.
 *
 * THE CHILD GUARD WAS PART OF THE DEFECT, NOT A MITIGATION. The only `getCurrentStore()` in the
 * method asked whether any child of the VICTIM's category belonged to the ATTACKER's store. For a
 * foreign category that is false even when the victim's category does have children, so the one
 * predicate present waved the deletion through and orphaned them. Both the ownership guard and
 * the child guard's store are therefore measured here, separately.
 *
 * WHAT THIS FILE ASSERTS ON, AND WHY IT IS THE FILESYSTEM. A test that only checked rows would
 * pass against a fix that refused the row deletes and still unlinked the files. These tests write
 * real files under `uploads/{store_id}` and assert `is_file()` after the request, because the file
 * is the part that cannot be recovered.
 *
 * ASSERTIONS GO THROUGH withoutGlobalScopes(). `Category`, `Product`, `ProductImage` and
 * `ProductVariant` add no predicate, but `Cart` DOES (it carries `BelongsToStore` and is
 * allowlisted at `config/tenancy.php:298`), so a plain `Cart::find()` in a test answers against
 * whichever tenant happens to be resolved rather than against the table — an "it survived"
 * assertion would pass whether or not the fix works. CLAUDE.md records that exact false reading
 * costing a real measurement on a cart test.
 *
 * WHAT THE CART ROWS ACTUALLY PROVE HERE. In an authenticated merchant request `StoreScope`
 * already narrows `Cart::where('product_id', …)->delete()` to the caller's own store, so the
 * victim's basket rows were never the exposure on this route — an earlier draft of S38-1 claimed
 * they were and was wrong. They are asserted anyway, through `withoutGlobalScopes()`, because
 * that protection is the scope's and `StoreScope` fails open when no tenant resolves; if a later
 * change moves this code anywhere a tenant does not resolve, this assertion is what notices. The
 * `productImageDelete()` hardening that would make it independent of the scope is P1-INV-09, not
 * this package — stated so the boundary is not mistaken for an oversight.
 */
class MerchantCategoryOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THIS FILE KEEPS THE REAL `theme` DISK, AND ONE ASSERTION IN IT IS THE WHOLE REASON.
     * =============================================================================================
     *
     * `Tests\TestCase::setUp()` fakes that disk for every test, because its production root is the
     * repository working tree (`config/filesystems.php`), so an upload driven by a test lands in
     * the checkout. That default is right and this class is the exception to it.
     *
     * WHICH ASSERTION, AND WHY THE FAKE MAKES IT VACUOUS. The last one in
     * `test_a_cross_store_update_with_an_image_unlinks_nothing_and_debits_nobody()` reads
     * `base_path('uploads/<store A id>')` through `snapshotOf()` to prove the REFUSED cross-store
     * update did not leave the attacker's image in their OWN media tree -- i.e. that
     * `Utility::upload_file()` never ran. With the disk faked, `CategoryController::update()`'s
     * upload goes to `storage/framework/testing/disks/theme...`, nothing EVER appears in that
     * directory, and the assertion holds whether or not the uploader ran.
     *
     * MEASURED 2026-12-01, not argued. One mutation in `CategoryController::update()` -- an
     * unconditional `Utility::upload_file(...)` inserted immediately ABOVE the ownership guard,
     * which is exactly the "guard placed too late" shape the assertion was written for -- driven
     * twice with nothing else changed:
     *
     *     fake disk (the harness default)   -> 1 passed, 6 assertions   <- THE DEFECT IS INVISIBLE
     *     real disk (this declaration)      -> 1 FAILED, 5 assertions
     *       "A cross-store update wrote 1 file(s) into the caller's own upload directory, so
     *        Utility::upload_file ran before the refusal. Paths: .../uploads/1/31_..._attacker.jpg"
     *
     * SO THE PREVIOUS NOTE ON `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest` WAS A FALSE
     * READING, and it is worth naming because the shape recurs. It declared the opt-out set
     * **empty** on the evidence that "623 tests passed and the working tree stayed clean", and that
     * is a different question from the one that matters: a suite still passing does not tell you
     * whether an assertion stopped being able to fail. `CLAUDE.md` §3 lists this as one of the four
     * ways a test passes for the wrong reason, and the only instrument that separates them is a
     * mutation, which is what the figures above are.
     *
     * WHY NO OTHER CLASS NEEDS IT. The READERS and DELETERS of a stored upload --
     * `App\Services\StoredUpload`, `App\Services\StoredPathPolicy` -- work on `base_path()` and
     * `File::` with the `Storage` facade nowhere in their path, so faking the disk cannot change
     * what they answer; only where a WRITE lands. This class is the one that asserts about where a
     * write landed, on the real tree, as the proxy for whether a guard ran.
     *
     * AND IT OWNS THE CONSEQUENCE, which is the condition of the opt-out. `$uploadBaselines` is
     * swept in `tearDown()` whatever the outcome -- see its own note, which records the leak that
     * taught it. Measured on the FAILING run above: `find uploads -type f` stayed at 443 and
     * `git status --short uploads/` was empty, so the mutation run left nothing behind.
     *
     * Declared in
     * `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest::DECLARED_REAL_DISK_USERS`, which
     * ratchets the set in both directions.
     */
    protected bool $usesTheRealThemeDisk = true;

    /** @var list<string> */
    private array $scratchFiles = [];

    /** @var list<string> */
    private array $scratchDirs = [];

    /**
     * `uploads/<store_id>` directories whose contents were snapshotted, keyed by absolute path.
     *
     * Swept in `tearDown()` rather than inline, because PHPUnit ABORTS A TEST METHOD AT THE FIRST
     * FAILED ASSERTION -- so inline cleanup placed after the assertions never runs on the one
     * occasion it is needed. The first version of this did exactly that: the removal check for
     * the upload-path guard failed on an earlier assertion and still leaked
     * `uploads/1/87_1792428601_attacker.jpg` into the tracked tree. Caught by re-running the
     * removal check and then reading `git status`, not by reading the code.
     *
     * @var array<string, list<string>>
     */
    private array $uploadBaselines = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        // Anything the HANDLER wrote into a snapshotted upload directory. Runs whatever the
        // outcome, which is the whole point -- see $uploadBaselines.
        foreach ($this->uploadBaselines as $dir => $before) {
            foreach (array_diff($this->snapshotOf($dir), $before) as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            if (is_dir($dir) && $this->snapshotOf($dir) === []) {
                @rmdir($dir);
            }
        }

        foreach ($this->scratchDirs as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }
        $this->scratchFiles = [];
        $this->scratchDirs = [];
        $this->uploadBaselines = [];

        parent::tearDown();
    }

    private function categoryIn($store, string $name, int $parentId = 0): Category
    {
        return Category::forceCreate([
            'name' => $name,
            'slug' => 'collections/' . $name . '-' . uniqid(),
            'parent_id' => $parentId,
            'trending' => 0,
            'status' => 1,
            'image_path' => null,
            'store_id' => $store->id,
        ]);
    }

    /**
     * A real file under `uploads/{store_id}`, and the relative path the row stores.
     *
     * `productImageDelete()` resolves `base_path($path)` and unlinks it, so a fixture under /tmp
     * would never be touched and the test would pass without the handler doing anything.
     *
     * @return array{0: string, 1: string} [relative path, absolute path]
     */
    private function fileFor($store, string $label): array
    {
        // A DIRECTORY NAME NO REAL STORE CAN OWN. `productImageDelete()` reads the path out of
        // the row, so it need not be the real `uploads/<store_id>`: using the real one meant a
        // crashed run left scratch files in `uploads/1/`, and `uploads/` is tracked. Raised by an
        // adversarial review of this file.
        $dir = base_path('uploads/p1inv08-' . $store->id . '-' . uniqid());
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
            $this->scratchDirs[] = $dir;
        }

        $relative = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $dir)
            . '/' . $label . '-' . uniqid() . '.jpg';
        $absolute = base_path($relative);
        file_put_contents($absolute, 'x');
        $this->scratchFiles[] = $absolute;

        return [$relative, $absolute];
    }

    /**
     * Absolute paths currently inside `uploads/<store_id>` — the directory `update()` uploads to.
     *
     * This exists because MY OWN REMOVAL CHECK LEAKED A FILE INTO THE TRACKED TREE. With the
     * update guard disabled, `update()` wrote `uploads/1/71_1792427832_attacker.jpg` and the
     * test's cleanup never saw it, because `$scratchFiles` only tracks files the TEST created,
     * not files the HANDLER created. `uploads/` is tracked and holds 407 real files, so that is a
     * working-tree leak, not just untidiness.
     *
     * Snapshotting turns the hygiene problem into a better assertion: "no file appeared in the
     * caller's upload directory" is a stronger claim than "the victim's file still exists", and
     * it is the claim that actually distinguishes a refusal from an upload that happened to
     * target a different path.
     *
     * @return list<string>
     */
    private function uploadDirSnapshot($store): array
    {
        $dir = base_path('uploads/' . $store->id);
        $before = $this->snapshotOf($dir);

        // Register it so tearDown can sweep whatever the handler adds, even when an assertion
        // placed before the comparison aborts the method.
        $this->uploadBaselines[$dir] = $before;

        return $before;
    }

    /** The absolute paths directly inside $dir, or [] if it does not exist. @return list<string> */
    private function snapshotOf(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $entries = scandir($dir);

        return $entries === false
            ? []
            : array_values(array_map(
                static fn (string $name): string => $dir . DIRECTORY_SEPARATOR . $name,
                array_filter($entries, static fn (string $n): bool => $n !== '.' && $n !== '..')
            ));
    }

    /**
     * A product in $category carrying every artefact `productImageDelete()` destroys.
     *
     * @return array{product: Product, image_id: int, variant_id: int, cart_id: int, files: list<string>}
     */
    private function productWithEverything($store, Category $category, string $name): array
    {
        [$coverRel, $coverAbs] = $this->fileFor($store, $name . '-cover');
        [$imageRel, $imageAbs] = $this->fileFor($store, $name . '-image');

        // withoutEvents: the cover path names a scratch directory no real store owns (see fileFor()), which StoredPathPolicy refuses on a
        // WRITE. This fixture stands for a row that already exists -- the policy judges new values, never rows written before it.
        $product = Product::withoutEvents(fn () => Product::forceCreate([
            'name' => $name, 'slug' => 'p-' . uniqid(),
            'category_id' => $category->id,
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100.00, 'sale_price' => 90.00, 'status' => 1, 'trending' => 0,
            'stock_status' => 'in_stock',
            'cover_image_path' => $coverRel,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]));

        $imageId = DB::table('product_images')->insertGetId([
            'product_id' => $product->id, 'image_path' => $imageRel,
            'image_url' => '/' . $imageRel, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $variantId = DB::table('product_variants')->insertGetId([
            'product_id' => $product->id, 'variant' => 'red', 'sku' => 'v-' . uniqid(),
            'price' => 10, 'stock' => 50, 'store_id' => $store->id,
            'variation_option' => 'enabled,manage_stock', 'stock_status' => 'in_stock',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $cartId = DB::table('carts')->insertGetId([
            'customer_id' => 777, 'product_id' => $product->id, 'variant_id' => $variantId,
            'qty' => 2, 'price' => 100, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            'product' => $product,
            'image_id' => $imageId,
            'variant_id' => $variantId,
            'cart_id' => $cartId,
            'files' => [$coverAbs, $imageAbs],
        ];
    }

    /** Everything the victim had, still there. Scopes off, deliberately — see the class docblock. */
    private function assertVictimIntact(array $fixture, Category $category, string $why): void
    {
        // D13's actual subject, asserted by name. Raised by review: this helper proved the
        // CATEGORY row survived and inferred the rest, so a failure read "the category went"
        // when what the reader needs to know is "the cascade fired and a product is gone".
        // Raw, not Eloquent: `Product` is Cachable and a model read can serve a cached instance
        // of a row the cascade has already removed.
        $this->assertNotNull(
            DB::table('products')->where('id', $fixture['product']->id)->first(),
            $why . ': the product row itself is gone, so the FK cascade fired'
        );

        foreach ($fixture['files'] as $path) {
            $this->assertFileExists($path, $why . ' — a file was unlinked from disk: ' . $path);
        }

        $this->assertNotNull(
            DB::table('product_images')->where('id', $fixture['image_id'])->first(),
            $why . ' — the product_images row is gone.');
        $this->assertNotNull(
            DB::table('product_variants')->where('id', $fixture['variant_id'])->first(),
            $why . ' — the product_variants row (and its stock) is gone.');
        $this->assertNotNull(
            DB::table('carts')->where('id', $fixture['cart_id'])->first(),
            $why . ' — a shopper\'s cart row is gone.');
        $this->assertNotNull(
            Category::withoutGlobalScopes()->find($category->id),
            $why . ' — the category row itself is gone.');
    }

    /**
     * A MERCHANT CANNOT DELETE ANOTHER STORE'S CATEGORY, ITS PRODUCTS' MEDIA OR THEIR VARIANTS.
     *
     * The principal is entirely legitimate: merchant A, signed in, holding
     * `Delete Product Category` on their own store. Only the posted id belongs to someone else.
     */
    public function test_a_merchant_cannot_delete_another_stores_category(): void
    {
        [$merchantA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $victimCategory = $this->categoryIn($storeB, 'victim-category');
        $fixture = $this->productWithEverything($storeB, $victimCategory, 'victimprod');

        $response = $this->actingAs($merchantA)->delete('/category/' . $victimCategory->id);

        $this->assertVictimIntact($fixture, $victimCategory,
            'A cross-store category delete was carried out');
        $this->assertSame(302, $response->status(),
            'The refusal must be the controller\'s own redirect, not a 500. Body: '
            . substr((string) $response->getContent(), 0, 200));
    }

    /**
     * THE CHILD GUARD IS NOT A BYPASS.
     *
     * The guard originally asked `store_id = getCurrentStore()`, so for a foreign category it
     * found no children and fell through to the deletion. This drives the case that guard was
     * supposed to stop, from the wrong store: a victim category that DOES have a child.
     */
    public function test_a_victim_category_with_children_is_still_refused(): void
    {
        [$merchantA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $victimParent = $this->categoryIn($storeB, 'victim-parent');
        $victimChild = $this->categoryIn($storeB, 'victim-child', $victimParent->id);
        $fixture = $this->productWithEverything($storeB, $victimParent, 'victimchildprod');

        $response = $this->actingAs($merchantA)->delete('/category/' . $victimParent->id);

        $this->assertVictimIntact($fixture, $victimParent,
            'A cross-store delete of a category WITH children was carried out');
        $this->assertNotNull(Category::withoutGlobalScopes()->find($victimChild->id),
            'The victim\'s child category was orphaned or removed.');
        $this->assertSame(302, $response->status());
    }

    /**
     * THE POSITIVE CONTROL: the owner can still delete their own category, its media and its
     * integration mappings.
     *
     * RE-POINTED BY OWNER DECISION D13, and the re-pointing is the whole note. This control used
     * to delete a category WITH a product in it and assert the product's variant rows and media
     * were cleaned up — i.e. it asserted the cascade as correct behaviour. D13 forbids exactly
     * that, so the fixture is now an empty category and the liveness evidence moved to the parts
     * of the handler that are still supposed to run below the guard: `categoryImageDelete()`
     * (which debits the quota for the icon and cover), the Woo/Shopify mapping deletes, and the
     * row delete itself.
     *
     * Without those three, "an empty category deletes" is satisfied by a handler that returns 302
     * and does nothing, and the product-refusal tests below would prove nothing.
     */
    public function test_a_merchant_can_still_delete_their_own_category(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        [$iconRel, $iconAbs] = $this->fileFor($storeA, 'own-category-icon');
        [$coverRel, $coverAbs] = $this->fileFor($storeA, 'own-category-cover');

        $own = $this->categoryIn($storeA, 'own-category');
        $own->icon_path = $iconRel;
        $own->image_path = $coverRel;
        $own->save();

        // The integration mappings `destroy()` clears, one per connector, keyed the way the
        // handler keys them (`module` = 'category', `original_id` = the category id).
        $wooId = DB::table('woocommerce_conections')->insertGetId([
            'module' => 'category',
            'original_id' => $own->id,
            'woocomerce_id' => 9001,
            'store_id' => $storeA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shopifyId = DB::table('shopify_conections')->insertGetId([
            'module' => 'category',
            'original_id' => $own->id,
            'shopify_id' => 9002,
            'store_id' => $storeA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            0,
            \App\Models\Product::withoutGlobalScopes()->where('category_id', $own->id)->count(),
            'premise: the category is empty, so the D13 guard is not what answers this request'
        );
        $this->assertFileExists($iconAbs, 'premise: the icon is on disk before the delete');

        $response = $this->actingAs($merchantA)->delete('/category/' . $own->id);

        $this->assertSame(302, $response->status(),
            'Body: ' . substr((string) $response->getContent(), 0, 200));
        $this->assertNull(Category::withoutGlobalScopes()->find($own->id),
            'The owner can no longer delete their own category, so the refusal tests above prove '
            . 'nothing. Session error: ' . json_encode(session('error')));

        // The destructive path below the guard really ran: the mappings are gone.
        $this->assertNull(
            DB::table('woocommerce_conections')->where('id', $wooId)->first(),
            'The WooCommerce category mapping survived, so the handler returned before its own '
            . 'cleanup and this control does not show the destructive path running.');
        $this->assertNull(
            DB::table('shopify_conections')->where('id', $shopifyId)->first(),
            'The Shopify category mapping survived, so the handler returned before its own '
            . 'cleanup and this control does not show the destructive path running.');
    }

    /**
     * OWNER DECISION D13, 2026-10-22: "Do not cascade-delete products when a merchant deletes a
     * category. Refuse category deletion while associated products remain."
     *
     * WHY THIS NEEDS AN APPLICATION GUARD AND CANNOT BE LEFT TO THE SCHEMA. `products.category_id`
     * carries `onDelete('cascade')` to `categories`
     * (database/migrations/2023_12_26_092822_create_products_table.php:55), so the products are
     * removed by the DATABASE, below anything the application does. `testimonials.category_id` has
     * the same cascade. Changing those constraints is a migration that needs the real schema (D15),
     * so until then the only thing standing between a merchant and the loss of every product in a
     * category is this refusal.
     *
     * AND THE LOSS IS WORSE THAN THE ROW DELETION. Before the cascade even fires, `destroy()` loops
     * the category's products through `Product::productImageDelete()`, which UNLINKS FROM DISK every
     * product image, the cover image, the downloadable file and the preview video. Disk unlinking is
     * not recoverable from the application and no database rollback undoes it — which is why the
     * guard must sit ABOVE that loop, not merely above `$category->delete()`.
     */
    public function test_a_category_with_products_is_refused_and_nothing_is_destroyed(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $own = $this->categoryIn($storeA, 'own-with-products');
        $fixture = $this->productWithEverything($storeA, $own, 'keptprod');

        $response = $this->actingAs($merchantA)->delete('/category/' . $own->id);

        $this->assertSame(302, $response->status());

        // the category survives
        $this->assertNotNull(
            Category::withoutGlobalScopes()->find($own->id),
            'the category was deleted while it still had products (owner decision D13)'
        );

        // and so does everything the destructive path would have taken with it
        $this->assertVictimIntact($fixture, $own, 'a category with products was deleted');
    }

    /**
     * The positive control, now with an EMPTY category, because the one above re-points what
     * "deleting your own category" means. An empty category must still delete, or the refusal above
     * is indistinguishable from a broken endpoint.
     */
    public function test_a_merchant_can_still_delete_their_own_empty_category(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $own = $this->categoryIn($storeA, 'own-empty-category');

        $this->assertSame(
            0,
            \App\Models\Product::withoutGlobalScopes()->where('category_id', $own->id)->count(),
            'premise: the category really is empty'
        );

        $response = $this->actingAs($merchantA)->delete('/category/' . $own->id);

        $this->assertSame(302, $response->status(), 'Body: ' . substr((string) $response->getContent(), 0, 200));
        $this->assertNull(
            Category::withoutGlobalScopes()->find($own->id),
            'an EMPTY category can no longer be deleted either, so the refusal above proves nothing. '
                . 'Session error: ' . json_encode(session('error'))
        );
    }

    /**
     * The refusal applies to the PLATFORM OPERATOR too. D13 is a data-integrity rule, not a
     * permission one: the operator has no more ability to un-delete a cascade than a merchant does,
     * and the operator exemption exists for the ownership and child guards rather than for this.
     */
    public function test_the_operator_is_also_refused_on_a_category_with_products(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($operator, 'Delete Product Category');

        $leaf = $this->categoryIn($storeB, 'operator-leaf-with-products');
        $fixture = $this->productWithEverything($storeB, $leaf, 'operatorkeptprod');

        $response = $this->actingAs($operator)->delete('/category/' . $leaf->id);

        $this->assertSame(302, $response->status());
        $this->assertNotNull(
            Category::withoutGlobalScopes()->find($leaf->id),
            'the operator deleted a category that still had products'
        );
        $this->assertVictimIntact($fixture, $leaf, 'the operator destroyed a populated category');
    }

    /**
     * THE CHILD GUARD STILL WORKS FOR THE OWNER'S OWN CATEGORIES.
     *
     * Re-pointing the guard at `$category->store_id` must not have disabled it. For an own-store
     * category the two values are the same, so this must still refuse.
     */
    public function test_the_owner_still_cannot_delete_their_own_category_with_children(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $parent = $this->categoryIn($storeA, 'own-parent');
        $child = $this->categoryIn($storeA, 'own-child', $parent->id);
        $fixture = $this->productWithEverything($storeA, $parent, 'ownparentprod');

        $this->actingAs($merchantA)->delete('/category/' . $parent->id);

        $this->assertVictimIntact($fixture, $parent,
            'The child-category guard stopped protecting the owner\'s own categories');
        $this->assertNotNull(Category::withoutGlobalScopes()->find($child->id));
    }

    /**
     * A MERCHANT CANNOT REWRITE ANOTHER STORE'S CATEGORY.
     *
     * `update()` is route-model-bound, so this is the same shape P1-INV-01 closed on
     * `ProductController::update`. `parent_id` is in the payload because reparenting a foreign
     * category under one of the caller's own ids is part of what the defect allowed.
     */
    public function test_a_merchant_cannot_update_another_stores_category(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Edit Product Category');

        $ownParent = $this->categoryIn($storeA, 'attacker-parent');
        $victim = $this->categoryIn($storeB, 'victim-untouched');

        $response = $this->actingAs($merchantA)->put('/category/' . $victim->id, [
            'name' => 'HIJACKED',
            'parent_id' => $ownParent->id,
            'trending' => 1,
            'status' => 0,
        ]);

        $fresh = Category::withoutGlobalScopes()->findOrFail($victim->id);
        $this->assertSame('victim-untouched', $fresh->name,
            'Another store\'s category was renamed.');
        $this->assertSame(0, (int) $fresh->parent_id,
            'Another store\'s category was reparented under the caller\'s own tree.');
        $this->assertSame(1, (int) $fresh->status,
            'Another store\'s category had its status rewritten.');
        $this->assertSame(302, $response->status(),
            'Body: ' . substr((string) $response->getContent(), 0, 200));
    }

    /** THE POSITIVE CONTROL: the owner can still rename their own category. */
    public function test_a_merchant_can_still_update_their_own_category(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Edit Product Category');

        $own = $this->categoryIn($storeA, 'own-renameable');

        $response = $this->actingAs($merchantA)->put('/category/' . $own->id, [
            'name' => 'RENAMED',
            'parent_id' => 0,
            'trending' => 1,
            'status' => 1,
        ]);

        $this->assertSame(302, $response->status());
        $this->assertSame('RENAMED',
            Category::withoutGlobalScopes()->findOrFail($own->id)->name,
            'The owner can no longer rename their own category, so the refusal test above proves '
            . 'nothing. Session error: ' . json_encode(session('error')));
    }

    /**
     * THE PLATFORM OPERATOR IS THE ONLY PRINCIPAL FOR WHOM THE CHILD GUARD'S STORE IS LIVE.
     * ==========================================================================================
     *
     * Named by an adversarial review of this file, and it is the finding that mattered most about
     * the tests: `test_a_victim_category_with_children_is_still_refused` CANNOT bite the
     * child-guard change as shipped, because the ownership guard returns first and `:376` is
     * never reached. Reverting the child guard alone leaves all six tests above green. The
     * removal check that found it needed TWO mutations — ownership off AND the guard reverted —
     * which proves defence in depth but does NOT prove the child guard's store value is covered.
     *
     * The operator is the gap. `categoryIsOutsideCurrentStore()` exempts them, so they are the
     * one principal who reaches `:376` with `$category->store_id != getCurrentStore()`. And the
     * values really do differ for them: `getCurrentStore()` returns a HARDCODED 1 for a
     * `super admin` with no `current_store` (`app/Helper/helper.php:403-404`), whichever store
     * they are administering.
     *
     * So this test measures the change's only live behavioural effect. OLD code: children were
     * sought in the operator's store, none were found, the deletion proceeded and store B's
     * children were orphaned. NEW code: children are sought in store B, found, and the delete is
     * refused with the child-category message. A NARROWING for the operator — recorded in the
     * ledger and the issue as a deliberate behaviour change, with "delete the leaves first" as
     * the workaround.
     *
     * `grantPermission` IS load-bearing here, unlike on the P1-INV-07 routes: `Utility::addNewData`
     * grants the seeded `super admin` role a list that does NOT include the category permissions
     * (they go to `admin`), so without the grant the outer check refuses and this measures
     * nothing. `SecurityTestCase::setUp` already calls `satisfyUpdaterGate()`, which is what
     * stops XSS::handle redirecting a super admin before the controller runs.
     */
    public function test_the_operator_is_refused_on_a_foreign_category_with_children(): void
    {
        $operator = $this->makePlatformAdmin();
        // STORE 1 MUST NOT BE THE VICTIM. getCurrentStore() returns a hardcoded 1 for a super
        // admin with no current_store, and under RefreshDatabase the first store created IS id 1
        // -- so without this throwaway tenant the victim store and the operator's resolved store
        // are the same row and the test measures nothing. The premise assertion below caught
        // exactly that on the first run of this test.
        $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($operator, 'Delete Product Category');

        $victimParent = $this->categoryIn($storeB, 'operator-victim-parent');
        $victimChild = $this->categoryIn($storeB, 'operator-victim-child', $victimParent->id);
        $fixture = $this->productWithEverything($storeB, $victimParent, 'operatorprod');

        // The premise this test rests on: the two store values genuinely differ for the operator,
        // so `:376` is being asked a different question than it was before the change. Asserted
        // rather than assumed -- if a future change made getCurrentStore() resolve to store B for
        // this principal, every assertion below would pass while measuring nothing.
        $this->assertNotSame((int) $storeB->id, (int) getCurrentStore($operator->id),
            'getCurrentStore() already resolves to the victim store for this operator, so the '
            . 'child guard is being asked the same question either way and this test is vacuous.');

        $response = $this->actingAs($operator)->delete('/category/' . $victimParent->id);

        $this->assertVictimIntact($fixture, $victimParent,
            'The operator destroyed a foreign category that HAS children');
        $this->assertNotNull(Category::withoutGlobalScopes()->find($victimChild->id),
            'The operator orphaned the victim\'s child category -- which is exactly what the old '
            . 'child guard allowed, because it looked for children in the operator\'s own store.');
        $this->assertSame(302, $response->status());
    }

    /**
     * THE OPERATOR'S POSITIVE CONTROL: the exemption still works.
     *
     * Without this, the test above is satisfied by an operator who is refused for the WRONG
     * reason -- by the ownership guard rather than the child guard. A leaf category in the same
     * foreign store must still delete.
     */
    public function test_the_operator_can_still_delete_a_foreign_leaf_category(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->makeTenant(); // see the test above: store 1 must not be the victim
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($operator, 'Delete Product Category');

        $leaf = $this->categoryIn($storeB, 'operator-leaf');

        // RE-POINTED BY D13: this fixture used to be `productWithEverything()` and the control
        // asserted the operator's delete cleaned the product's variant rows up. D13 refuses a
        // populated category for the operator too (see the test above), so the control now uses an
        // empty leaf and takes its liveness evidence from the mapping delete instead.
        $wooId = DB::table('woocommerce_conections')->insertGetId([
            'module' => 'category',
            'original_id' => $leaf->id,
            'woocomerce_id' => 9101,
            'store_id' => $storeB->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            0,
            \App\Models\Product::withoutGlobalScopes()->where('category_id', $leaf->id)->count(),
            'premise: the leaf is empty, so it is the exemption and not the D13 guard being measured'
        );
        $this->assertNotSame((int) $storeB->id, (int) getCurrentStore($operator->id),
            'The victim store is the operator\'s resolved store, so this control would pass even '
            . 'without the exemption.');

        $response = $this->actingAs($operator)->delete('/category/' . $leaf->id);

        $this->assertSame(302, $response->status());
        $this->assertNull(Category::withoutGlobalScopes()->find($leaf->id),
            'The operator exemption is not working, so the refusal test above proves only that '
            . 'the OWNERSHIP guard refused -- not that the child guard did. Session error: '
            . json_encode(session('error')));
        $this->assertNull(
            DB::table('woocommerce_conections')->where('id', $wooId)->first(),
            'The destructive path did not run for the operator.');
    }

    /**
     * THE UPLOAD PATH IS GATED TOO, AND MEASURED RATHER THAN READ.
     *
     * Raised by review: the cross-store update test sends no file, so
     * `Utility::updateStorageLimit` (which writes `users.storage_limit`),
     * `Utility::changeStorageLimit` (which File::globs and File::deletes the victim's EXISTING
     * image) and `Utility::upload_file` never executed — moving the guard below them would have
     * failed nothing. This drives the same request WITH a file.
     */
    public function test_a_cross_store_update_with_an_image_unlinks_nothing_and_debits_nobody(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Edit Product Category');

        [$victimRel, $victimAbs] = $this->fileFor($storeB, 'victim-category-art');
        $victim = $this->categoryIn($storeB, 'victim-with-art');
        $victim->image_path = $victimRel;
        $victim->save();

        $quotaBefore = \App\Models\User::withoutGlobalScopes()
            ->findOrFail($merchantA->id)->storage_limit;
        $callerUploadsBefore = $this->uploadDirSnapshot($storeA);

        $response = $this->actingAs($merchantA)->put('/category/' . $victim->id, [
            'name' => 'HIJACKED-WITH-ART',
            'parent_id' => 0,
            'trending' => 1,
            'status' => 1,
            'image' => \Illuminate\Http\UploadedFile::fake()->image('attacker.jpg'),
        ]);

        $this->assertFileExists($victimAbs,
            'Another store\'s category artwork was unlinked from disk by a cross-store update.');
        $this->assertSame('victim-with-art',
            Category::withoutGlobalScopes()->findOrFail($victim->id)->name,
            'Another store\'s category was renamed on the upload path.');
        $this->assertSame($victimRel,
            Category::withoutGlobalScopes()->findOrFail($victim->id)->image_path,
            'Another store\'s category image_path was repointed into the caller\'s media tree.');
        $this->assertSame($quotaBefore,
            \App\Models\User::withoutGlobalScopes()->findOrFail($merchantA->id)->storage_limit,
            'The caller\'s storage quota moved, so Utility::updateStorageLimit ran before the '
            . 'refusal -- the guard is placed too late.');

        /*
         * NO FILE REACHED THE CALLER'S OWN UPLOAD DIRECTORY EITHER.
         *
         * `update()` uploads into `uploads/' . getCurrentStore()`, so a refusal that arrived
         * after `Utility::upload_file` would leave the attacker's image sitting in their own
         * media tree even though the victim's row was untouched. Asserted on the directory rather
         * than on a filename, because the handler names the file
         * `rand(10,100).'_'.time().'_'.$originalName` and the test cannot predict it.
         *
         * Cleanup is in tearDown, NOT here: an assertion above this one aborts the method, and
         * the first version of this test cleaned up inline and leaked on exactly that path.
         */
        $appeared = array_values(array_diff(
            $this->snapshotOf(base_path('uploads/' . $storeA->id)),
            $callerUploadsBefore
        ));
        $this->assertSame([], $appeared,
            'A cross-store update wrote ' . count($appeared) . ' file(s) into the caller\'s own '
            . 'upload directory, so Utility::upload_file ran before the refusal. Paths: '
            . implode(', ', $appeared));

        $this->assertSame(302, $response->status());
    }

    /**
     * THE D13 GUARD COUNTS THE TABLE, NOT THE CALLER'S SLICE OF IT.
     * ==========================================================================================
     *
     * RE-POINTED BY OWNER DECISION D13, and what it used to measure is worth recording because it
     * is the reason the guard is written the way it is.
     *
     * BEFORE D13 this test drove a LEGITIMATE own-category delete with two products in the
     * category -- the caller's own, and a store-B row whose `category_id` had been pointed at the
     * caller's category. It asserted that the caller's product was swept up (the loop ran) while
     * the foreign product's FILES stayed on disk (the loop's `store_id` predicate held). It also
     * pinned, as a labelled known-bad, that the foreign product's ROW and its variants went
     * anyway: `products.category_id` is `ON DELETE CASCADE` against `categories.id`
     * (database/migrations/2023_12_26_092822_create_products_table.php:55) and
     * `product_variants.product_id` cascades again off `products`, so `$category->delete()`
     * removed them below the application, where no predicate in this controller can reach.
     *
     * Verified on the real engine rather than inferred from SQLite:
     * tests/Support/Security/bin/verify-category-product-cascade-on-mysql.php -- 3 checks, 0
     * failures on MySQL 8.0.46, including `information_schema.REFERENTIAL_CONSTRAINTS` reporting
     * DELETE_RULE = CASCADE. That is the measurement D13 asks for ("Verify actual MySQL
     * foreign-key behavior"), and it is what makes an application refusal the only control
     * available until the constraint itself is changed by an approved migration (D15).
     *
     * SO THE PREDICATE MOVED, AND THIS TEST FOLLOWS IT. The guard counts `products` rows carrying
     * the `category_id` with NO store predicate, deliberately wider than the loop below it: the
     * foreign key does not read `store_id`, so a store-B row pointed at store A's category is
     * cascade-deleted just the same. Narrowing the guard to the caller's store would let exactly
     * the row this test plants be destroyed by a delete the guard waved through.
     *
     * The fixture is still written directly, which is still the honest way to test a latent
     * exposure: no shipped write path plants such a row today (the one that could re-tenant a
     * product, `WoocomProductController::edit`, is open as #30), so this measures the predicate
     * rather than a reachable attack.
     */
    public function test_a_foreign_product_in_the_callers_category_blocks_the_delete(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantA, 'Delete Product Category');

        $own = $this->categoryIn($storeA, 'shared-category');

        // ONLY a store-B product sits in the caller's category. The caller's own slice is EMPTY,
        // which is the whole point: a guard scoped to `$category->store_id` would count zero here
        // and proceed, and the cascade would take the foreign row and its variants with it.
        $foreign = $this->productWithEverything($storeB, $own, 'foreigninshared');
        \Illuminate\Support\Facades\DB::table('products')
            ->where('id', $foreign['product']->id)
            ->update(['category_id' => $own->id, 'store_id' => $storeB->id]);

        $this->assertSame(
            0,
            \App\Models\Product::withoutGlobalScopes()
                ->where('category_id', $own->id)
                ->where('store_id', $storeA->id)
                ->count(),
            'premise: the CALLER has no product in this category, so a store-scoped guard would '
                . 'read zero and this test measures the widened predicate rather than the narrow one'
        );
        $this->assertSame(
            1,
            \App\Models\Product::withoutGlobalScopes()->where('category_id', $own->id)->count(),
            'premise: the foreign row really does carry the caller\'s category_id'
        );

        $response = $this->actingAs($merchantA)->delete('/category/' . $own->id);

        $this->assertSame(302, $response->status());

        $this->assertNotNull(
            Category::withoutGlobalScopes()->find($own->id),
            'The delete was carried out although a product -- another store\'s -- still pointed at '
                . 'this category, so the FK cascade destroyed it. Session error: '
                . json_encode(session('error')));

        // Nothing was destroyed on either side: not the row, not the variants, not the files.
        $this->assertVictimIntact($foreign, $own,
            'A foreign product sharing the caller\'s category was swept up by the delete');
    }
}
