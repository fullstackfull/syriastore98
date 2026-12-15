<?php

/**
 * THE FIXTURE BEHIND `GAP-274`'s VIEWPORT-FRACTION `sizes` FIGURES.
 * =================================================================================================
 *
 *   php tests/Support/bin/seed-gap274-viewport-boxes.php
 *   php artisan serve --port=8321 &
 *   node tests/Support/bin/measure-gap274-viewport-boxes.cjs
 *
 * COMMITTED, AND THAT IS THE POINT. `StorefrontImageSizes` says its three original constants were
 * "captured through the real storefront routes", and the script that captured them was never
 * committed -- so the figures could be read and not re-derived. CLAUDE.md records the same thing
 * happening to the architecture graph, whose report told a reader to "regenerate with the scratchpad
 * build scripts" that do not exist. A measurement nobody can repeat decays into a quoted number.
 *
 * WHAT IT SEEDS, AND WHY EACH PIECE IS NEEDED:
 *
 *  - ONE STORE PER THEME. The collection page's grid is declared in the one fallback view, but the
 *    CONTAINER it sits in comes from the theme's layout and stylesheet, and each theme loads its own
 *    runtime Tailwind JIT build. A figure measured under one theme is a claim about that theme only.
 *  - CATEGORIES WITH A REAL `image_path`, so the collection tiles render an image rather than the
 *    empty-string branch -- `storefront_webp_source()` answers '' when a path has no variants, which
 *    would make a measurement of the box vacuous rather than wrong.
 *  - BLOGS WITH A REAL `cover_image_path`, same reason, for the blog cards.
 *  - ENOUGH ROWS TO FILL THE WIDEST GRID. The blog grid reaches three columns at `lg`; with two rows
 *    the third column is empty and the measured width of the FIRST card is still correct, but a
 *    reader checking the capture by eye would see a half-empty grid and doubt it. Six of each.
 *
 * The images are written to `uploads/<store id>/` because `ImageVariants` confines a variant to its
 * owning store's folder -- a path outside it is offered no source at all, which again reads as "no
 * variants" rather than as a failure.
 *
 * Idempotent: it deletes its own rows and files first, so a second run measures the same tree.
 */

require __DIR__ . '/../../../vendor/autoload.php';

$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Blog;
use App\Models\Category;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** The three themes, each with its own store id so its uploads folder is its own. */
const THEMES = ['greentic' => 9741, 'techzonix' => 9742, 'stylique' => 9743];

function writeOriginal(string $folder, string $name, int $width, int $height): string
{
    if (! is_dir($folder)) {
        mkdir($folder, 0o755, true);
    }

    $image = imagecreatetruecolor($width, $height);
    // A gradient rather than a flat fill: a flat image can be mistaken for a failed render.
    for ($x = 0; $x < $width; $x += 1) {
        $colour = imagecolorallocate($image, (int) (255 * $x / $width), 120, 180);
        imageline($image, $x, 0, $x, $height, $colour);
    }

    $relative = 'uploads/' . basename($folder) . '/' . $name . '.jpg';
    imagejpeg($image, base_path($relative), 85);
    imagedestroy($image);

    return $relative;
}

foreach (THEMES as $theme => $storeId) {
    $slug = 'gap274-' . $theme;
    $folder = base_path('uploads/' . $storeId);

    // ---- clear this run's own rows and files, so the measurement is of one tree ----
    DB::table('blogs')->where('store_id', $storeId)->delete();
    DB::table('categories')->where('store_id', $storeId)->delete();
    DB::table('blog_categories')->where('store_id', $storeId)->delete();
    DB::table('stores')->where('id', $storeId)->delete();
    DB::table('users')->where('email', $slug . '@example.test')->delete();

    foreach ((array) glob($folder . '/variants/*') as $f) {
        if (is_file($f)) { unlink($f); }
    }
    foreach ((array) glob($folder . '/*') as $f) {
        if (is_file($f)) { unlink($f); }
    }

    $merchant = User::forceCreate([
        'name' => 'GAP-274 ' . $theme,
        'email' => $slug . '@example.test',
        'password' => bcrypt('x'),
        'type' => 'admin',
        'created_by' => 1,
        'email_verified_at' => now(),
    ]);

    $store = Store::forceCreate([
        'id' => $storeId,
        'name' => 'GAP-274 ' . ucfirst($theme),
        'email' => $slug . '-store@example.test',
        'slug' => $slug,
        'theme_id' => $theme,
        'created_by' => $merchant->id,
        'is_active' => 1,
        'default_language' => 'en',
    ]);

    $merchant->current_store = $store->id;
    $merchant->save();

    $blogCategoryId = DB::table('blog_categories')->insertGetId([
        'name' => 'Guides', 'status' => 1, 'store_id' => $storeId,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    for ($i = 1; $i <= 6; $i += 1) {
        Category::forceCreate([
            'name' => 'Collection ' . $i,
            'slug' => 'collection-' . $i,
            'image_url' => '',
            'image_path' => writeOriginal($folder, 'category-' . $i, 1200, 900),
            'icon_path' => writeOriginal($folder, 'icon-' . $i, 240, 240),
            'parent_id' => 0,
            'trending' => 1,
            'status' => 1,
            'store_id' => $storeId,
        ]);

        Blog::forceCreate([
            'title' => 'Article ' . $i,
            'slug' => 'article-' . $i,
            'short_description' => 'A seeded article, for measuring the card it renders in.',
            'content' => '<p>Seeded.</p>',
            'category_id' => $blogCategoryId,
            'cover_image_url' => '',
            'cover_image_path' => writeOriginal($folder, 'blog-' . $i, 1200, 900),
            'store_id' => $storeId,
        ]);
    }

    $variants = count((array) glob($folder . '/variants/*'));

    echo str_pad($theme, 12) . ' store ' . $storeId
        . '  /' . $slug . '/collections  /' . $slug . '/blog'
        . '  variants on disk: ' . $variants . PHP_EOL;

    if ($variants === 0) {
        fwrite(STDERR, "PREMISE FAILED: no variants were generated for {$theme}; every box measured "
            . "below would be a box with no source, and the figures would be vacuous.\n");
        exit(1);
    }
}

echo PHP_EOL . 'Seeded. Now: php artisan serve --port=8321' . PHP_EOL;
