<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductImage;
use App\Observers\ProductImageVariantObserver;
use App\Observers\StorefrontImageVariantObserver;
use App\Services\ImageVariants;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * `P03-MP-01` (b) / `GAP-274` -- THE RUNGS FOR PICTURES THAT WERE ALREADY UPLOADED.
 * =================================================================================================
 *
 * Both image observers generate on `created` and on a `saved` whose column `wasChanged()`. That
 * covers every picture uploaded since they were installed and NOT ONE that was already on disk:
 * a row nobody has edited since fires neither event, so its `<picture>` asks for rungs that were
 * never written and every viewport is served the original. From the storefront that is
 * indistinguishable from the feature not existing -- which is the failure mode
 * `StorefrontImageVariantObserverTest`'s own docblock names, arriving one table further along.
 *
 * WHY A COMMAND AND NOT A MIGRATION. Resizing is bounded work per row but unbounded in total, it
 * touches the filesystem rather than the schema, and it is re-runnable by construction: variant
 * names are hash-derived from the stored path and `ImageVariants::generate()` skips a rung that is
 * already on disk. A migration that cannot be re-run and whose `down()` would have to delete files
 * is the wrong instrument. **Nothing here writes a database row at all** -- a case asserts it,
 * because a backfill that restated `updated_at` would tell every merchant their catalogue had been
 * edited.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * TWO DECLARATIONS ARE READ RATHER THAN RESTATED, and each was a near-miss
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **WHICH COLUMN HOLDS A PICTURE** comes from the observers' own `COLUMNS` constants, so a model
 * added to either is picked up here with no edit, and a model added to `AppServiceProvider` with no
 * entry still fails loudly in the test that pins the map. `ProductImageVariantObserver::COLUMNS`
 * was added in this same change -- it had spelled its two columns in an inline ternary -- and that
 * observer now reads it too: one copy, two readers.
 *
 * **WHICH RUNGS A PICTURE SHOULD HAVE** comes from {@see ImageVariants::applicable()}, extracted
 * from `generate()` in this same change for the same reason. The first draft of this command used
 * `candidates()` as its denominator and was WRONG in the direction that wastes somebody's
 * afternoon: `candidates()` names all five widths, `generate()` writes only those BELOW the
 * source's displayed width, so every picture narrower than 1280 read as permanently incomplete and
 * a dry run promised rungs that no `--apply` would ever write. Caught by reading `generate()`
 * rather than by a red test, because no test could have had an opinion about a figure this command
 * had not printed yet.
 *
 * DRY RUN UNLESS `--apply`, for the reason the sibling command states: a flag whose ABSENCE is
 * destructive is the wrong way round. `--dry-run` is accepted so the intent can be stated out loud,
 * and the two together are refused rather than one winning.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THE COUNTS MEAN, and why four of them are NOT gaps
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 *     examined        rows walked
 *     no_path         the column is empty -- there is no picture, which is not a gap
 *     not_local       a path with no resizable local file. `relativePath()` refuses an absolute
 *                     http(s) URL (a cover kept on another host), a path `StoredPathPolicy` calls
 *                     unsafe, and a path whose store folder is not this row's. All three are
 *                     correct refusals and none is this command's to fix.
 *     no_store        a resizable path on a row whose owner cannot be determined.
 *                     `ImageVariants::generate()` refuses to write without a known store id -- by
 *                     design, so a row whose owner is unprovable cannot drop bytes into whichever
 *                     store folder its path happens to name -- so those rungs will not be written
 *                     by this command or by anything else, and a dry run must NOT count them among
 *                     the rungs it would fill. Counting them apart is the whole point: folded into
 *                     `incomplete` they would make every future run report work still outstanding.
 *     not_readable    the store is known and the source cannot be read: the file is gone, `gd` has
 *                     no decoder for it, it is over `MAX_SOURCE_PIXELS`, it would not fit in
 *                     `memory_limit`, or it is animated and gd decodes one frame. Each is logged
 *                     with its reason by `generate()` when it runs; re-running changes none of them.
 *     complete        every rung that APPLIES is already on disk. A picture narrower than 160px is
 *                     complete with no variants at all -- that is the no-upscale rule, not a gap.
 *     incomplete      at least one applicable rung missing, and the row can be written
 *     rungs_missing   applicable rungs missing across `incomplete` rows
 *     rungs_written   rungs actually written (always 0 in a dry run)
 *     still_missing   applicable rungs still absent after an `--apply` pass. NOT ZERO IS NOT AN
 *                     ERROR BY ITSELF: `generate()` never throws, by design, because a product save
 *                     must not fail because an image could not be resized, so a source that became
 *                     unreadable between the measurement and the write is skipped and logged.
 *
 * `withoutGlobalScopes()` on every query: these models are not all in `config/tenancy.php`'s
 * `scoped_models` and a console command has no principal at all, so a backfill that silently
 * covered one tenant because a scope happened to resolve would be the worst kind of partial
 * success. `--store`, when given, is the OPERATOR'S OWN argument -- the one context in which a
 * `store_id` predicate is not built from caller input.
 *
 * `chunkById`, not `chunk`: although this writes no row, `chunk()` paginates with OFFSET and a
 * concurrent insert would shift the window under it. The primary-key walk cannot skip.
 */
final class BackfillImageVariants extends Command
{
    protected $signature = 'images:backfill-variants
                            {--apply : actually resize. Without it this command only reports counts}
                            {--dry-run : state the default explicitly; refused together with --apply}
                            {--store= : limit to one store_id}
                            {--model= : limit to one model, by class basename, e.g. Category}
                            {--chunk=200 : rows per batch}';

    protected $description = 'Write the responsive rungs for pictures uploaded before the image observers existed (P03-MP-01 (b) / GAP-274). Dry run unless --apply.';

    public function handle(): int
    {
        if ($this->option('apply') && $this->option('dry-run')) {
            $this->error('--apply and --dry-run contradict each other. Pass one or neither.');

            return self::INVALID;
        }

        $store = $this->option('store');

        if ($store !== null && filter_var($store, FILTER_VALIDATE_INT) === false) {
            /* `is_numeric` accepts '5.9' and MySQL coerces '5abc' to 5; the skill's rule. */
            $this->error('--store must be an integer store id.');

            return self::INVALID;
        }

        $map = self::columnMap();
        $only = $this->option('model');

        if ($only !== null) {
            $map = array_filter(
                $map,
                static fn (string $class): bool => strcasecmp(class_basename($class), (string) $only) === 0,
                ARRAY_FILTER_USE_KEY
            );

            if ($map === []) {
                $this->error(sprintf(
                    '--model=%s names no model that holds a picture. The models that do are: %s.',
                    $only,
                    implode(', ', array_map(
                        static fn (string $c): string => class_basename($c),
                        array_keys(self::columnMap())
                    ))
                ));

                return self::INVALID;
            }
        }

        $apply = (bool) $this->option('apply');
        $chunk = max(1, (int) $this->option('chunk'));
        $storeId = $store === null ? null : (int) $store;

        $rows = [];
        $totals = self::zeroCounts();

        foreach ($map as $class => $columns) {
            $counts = $this->walk($class, $columns, $storeId, $chunk, $apply);
            $rows[] = array_merge(['model' => class_basename($class)], $counts);

            foreach ($counts as $key => $value) {
                $totals[$key] += $value;
            }
        }

        $rows[] = array_merge(['model' => 'TOTAL'], $totals);

        $this->table(array_merge(['model'], array_keys($totals)), $rows);

        if (! $apply) {
            $this->line(sprintf(
                'DRY RUN — nothing was written. %d rung(s) across %d row(s) would be written. '
                . 'Re-run with --apply to write.',
                $totals['rungs_missing'], $totals['incomplete']
            ));
        }

        if ($totals['no_store'] > 0) {
            $this->warn(sprintf(
                '%d row(s) hold a resizable picture and no determinable store. ImageVariants::'
                . 'generate() refuses to write without a known store id, so those rungs are NOT in '
                . 'the figures above and no run of this command will fill them. That refusal is '
                . 'deliberate: a row whose owner cannot be proved must not have bytes written into '
                . 'whichever store folder its path happens to name. Give those rows a store_id if '
                . 'they should have one.',
                $totals['no_store']
            ));
        }

        if ($totals['not_readable'] > 0) {
            $this->warn(sprintf(
                '%d picture(s) name a store and cannot be read: the file is gone, gd has no decoder '
                . 'for it, it is over MAX_SOURCE_PIXELS, it would not fit in memory_limit, or it is '
                . 'animated. Re-running will not change this figure.',
                $totals['not_readable']
            ));
        }

        if ($apply && $totals['still_missing'] > 0) {
            $this->warn(sprintf(
                '%d rung(s) are still absent after writing. generate() never throws — a save must '
                . 'not fail because an image could not be resized — so each refusal is in the log '
                . 'with its reason. Read the log rather than re-running.',
                $totals['still_missing']
            ));
        }

        return self::SUCCESS;
    }

    /**
     * WHICH COLUMN HOLDS A PICTURE, read from the two observers that declare it.
     *
     * `+` and not `array_merge`: these are class-string keys and `array_merge` would renumber
     * nothing here, but `+` states the intent that neither side may silently win a collision --
     * a model in both maps would keep the product observer's columns, and the test asserts the two
     * key sets are disjoint so that case cannot arise unnoticed.
     *
     * @return array<class-string, list<string>>
     */
    public static function columnMap(): array
    {
        return ProductImageVariantObserver::COLUMNS + StorefrontImageVariantObserver::COLUMNS;
    }

    /** @return array<string,int> */
    private static function zeroCounts(): array
    {
        return [
            'examined' => 0,
            'no_path' => 0,
            'not_local' => 0,
            'no_store' => 0,
            'not_readable' => 0,
            'complete' => 0,
            'incomplete' => 0,
            'rungs_missing' => 0,
            'rungs_written' => 0,
            'still_missing' => 0,
        ];
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<string>  $columns
     * @return array<string,int>
     */
    private function walk(string $class, array $columns, ?int $storeId, int $chunk, bool $apply): array
    {
        $counts = self::zeroCounts();

        $query = $class::query()->withoutGlobalScopes()->orderBy('id');

        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        $query->chunkById($chunk, function ($models) use ($columns, $apply, &$counts): void {
            foreach ($models as $model) {
                $counts['examined']++;

                foreach ($columns as $column) {
                    $this->measureOne($model, $column, $apply, $counts);
                }
            }
        });

        return $counts;
    }

    /**
     * One column of one row. Every branch is counted, including the four that are not gaps.
     *
     * @param  array<string,int>  $counts
     */
    private function measureOne(Model $model, string $column, bool $apply, array &$counts): void
    {
        $path = $model->getAttribute($column);
        $path = is_string($path) ? trim($path) : '';

        if ($path === '') {
            $counts['no_path']++;

            return;
        }

        $store = self::storeFor($model);

        /*
         * Asked WITH the store id, so a path naming another tenant's folder is `not_local` rather
         * than silently resizable: `relativePath()` compares the folder against the id it is given
         * and returns null on a disagreement. With a null store it asks only "is this A store
         * folder", which is why the `no_store` branch is asked separately and second.
         */
        if (ImageVariants::candidates($path, $store) === []) {
            $counts['not_local']++;

            return;
        }

        if ($store === null) {
            /* A resizable path whose owner is unprovable: generate() will write nothing. */
            $counts['no_store']++;

            return;
        }

        $should = ImageVariants::applicable($path, $store);

        if ($should === null) {
            $counts['not_readable']++;

            return;
        }

        $have = ImageVariants::existing($path, $store);
        $missing = array_diff_key($should, $have);

        if ($missing === []) {
            /* Includes a picture narrower than every rung: complete with no variants at all. */
            $counts['complete']++;

            return;
        }

        $counts['incomplete']++;
        $counts['rungs_missing'] += count($missing);

        if (! $apply) {
            return;
        }

        $after = ImageVariants::generate($path, $store);
        $stillMissing = array_diff_key($should, $after);

        $counts['rungs_written'] += count($missing) - count($stillMissing);
        $counts['still_missing'] += count($stillMissing);
    }

    /**
     * The row's own store, read the way its observer reads it.
     *
     * A `ProductImage` created by the admin API's update path carries only `product_id`,
     * `image_path` and `image_url`, so the product's own store is the fallback -- read
     * `withoutGlobalScopes()`, because `Product` is absent from `scoped_models` and a scope that
     * filters nothing must not be mistaken for one that does.
     */
    private static function storeFor(Model $model): ?int
    {
        $own = self::storeOf($model->getAttribute('store_id'));

        if ($own !== null) {
            return $own;
        }

        if ($model instanceof ProductImage) {
            return self::storeOf(
                Product::withoutGlobalScopes()->whereKey($model->getAttribute('product_id'))->value('store_id')
            );
        }

        return null;
    }

    /** A store id that is actually a store id, or null. */
    private static function storeOf($value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($id) && $id > 0 ? $id : null;
    }
}
