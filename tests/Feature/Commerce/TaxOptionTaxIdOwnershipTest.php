<?php

namespace Tests\Feature\Commerce;

use App\Models\Store;
use App\Models\TaxOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F080` — `TaxOptionController::taxSettings()` STORED A CALLER-SUPPLIED `tax_id` WITH NO
 * OWNERSHIP PREDICATE, AND THE SAME FIVE LINES SILENTLY REPLACE THE MERCHANT'S STORED CHOICE.
 * =================================================================================================
 *
 * The finding reads: *"`taxSettings` persists an unvalidated caller-supplied `tax_id` — real and
 * uncovered, but zero impact; the same five lines hide a worse correctness bug."* Both halves are
 * confirmed here, and the "zero impact" is **asserted rather than assumed**, because that
 * assessment is the only reason this is a hardening fix instead of a money defect.
 *
 * The five lines:
 *
 *     if (!empty($request->tax_id)) {
 *         $post['tax_id'] = $request->tax_id;           // <- any id, from the request
 *     } else {
 *         $tax = Tax::where('store_id', getCurrentStore())->first();
 *         $post['tax_id'] = $tax->id ?? null;           // <- and this REPLACES a stored choice
 *     }
 *
 * **(1) THE OWNERSHIP HOLE — FIXED.** `Tax` is not in `config/tenancy.php`'s `scoped_models`, so
 * nothing supplies a predicate here; the posted value went into `tax_options` verbatim. A merchant
 * holding `Manage Tax-option` could store **another store's `taxes.id`**, or a number naming no row
 * at all, in their own store's settings. An id the store does not own is not a choice the merchant
 * can make, so it is now treated exactly as an omitted one — the branch that already existed.
 *
 * **(2) WHY IT IS ZERO-IMPACT TODAY, asserted so the claim cannot rot.** `tax_options.tax_id` is
 * read by exactly ONE thing: the `Form::select` on `setting/tax_opt_setting.blade.php`, to
 * repopulate itself. What actually charges tax is the tax on the PRODUCT — `Tax::TaxCount()` takes
 * `$data['product_tax_id']`, `Product::ProductPrice()` uses `Tax::find($product->tax_id)` —
 * already recorded as `GAP-060 WS5`. `test_a_foreign_tax_id_in_the_settings_moves_no_cart_total`
 * drives that, so if anything ever starts pricing from this column the severity assessment
 * **fails** rather than silently becoming wrong.
 *
 * **(3) THE WORSE CORRECTNESS BUG — PINNED, NOT FIXED.** The `else` arm fires whenever the form is
 * saved without `tax_id`, and it **overwrites whatever the merchant had chosen** with
 * `Tax::where('store_id', …)->first()` — a query with no `orderBy`, so which row wins is up to the
 * engine — or with NULL when the store has no taxes. So an unrelated save of the tax-settings form
 * silently resets this setting. It is pinned and not changed because making the save PRESERVE the
 * stored value is a change to what a save does, with no owner decision and no user-visible benefit
 * while nothing reads the column; the case message says to invert it if that decision is ever
 * taken.
 *
 * **WHAT IS DELIBERATELY NOT TOUCHED: THE MISSING OPERATOR LIMB.** `taxSettings()`'s only gate is
 * `isAbleTo('Manage Tax-option')`, and Laratrust has no super-admin bypass, so the platform
 * operator is refused unless the role editor ticks the permission. That is finding (b) of
 * `CommerceSettingsRefusalNamesEveryFieldTest`, which **asserts the absence** —
 * `substr_count($taxOption, 'isOperator') === 0` — so adding a limb here would red that file and
 * belongs to `P04-P7-01`'s family, not to this finding. Checked before writing this, not after.
 */
final class TaxOptionTaxIdOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store} */
    private function tenant(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Tax-option');

        return [User::find($merchant->id), $store];
    }

    private function taxIn(Store $store, string $name): int
    {
        return (int) \DB::table('taxes')->insertGetId([
            'name' => $name,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function save(User $merchant, array $extra = [])
    {
        return $this->actingAs($merchant)->from(route('setting.index'))
            ->post(route('tax-option.settings'), array_merge([
                'price_type' => 'inclusive',
                'shop_price' => 'including',
                'checkout_price' => 'including',
            ], $extra));
    }

    private static function stored(Store $store, string $name): ?string
    {
        (new TaxOption)->flushCache();

        $value = \DB::table('tax_options')
            ->where('store_id', $store->id)->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }

    // ───────────────────────────────────────────────────────────── (1) the ownership hole

    #[Test]
    public function test_a_merchant_cannot_store_another_stores_tax_id_in_their_settings(): void
    {
        [$merchantA, $storeA] = $this->tenant('a');
        [, $storeB] = $this->tenant('b');

        $mine = $this->taxIn($storeA, 'STORE-A-VAT');
        $theirs = $this->taxIn($storeB, 'STORE-B-VAT');

        $this->assertNotSame($mine, $theirs, 'premise: the two fixtures collided.');

        $this->save($merchantA, ['tax_id' => $theirs]);

        $stored = self::stored($storeA, 'tax_id');

        $this->assertNotSame((string) $theirs, (string) $stored, sprintf(
            "store A's tax settings now hold store B's taxes.id (%d). `Tax` is not in "
            . 'scoped_models, so nothing supplied a predicate and the posted value went in '
            . 'verbatim.', $theirs));
        $this->assertSame((string) $mine, (string) $stored,
            'an id the store does not own should be treated exactly as an omitted one, which '
            . "falls back to the store's own first tax");
    }

    #[Test]
    public function test_a_tax_id_naming_no_row_at_all_is_not_stored(): void
    {
        [$merchant, $store] = $this->tenant('a');
        $mine = $this->taxIn($store, 'ONLY-VAT');

        $absent = ((int) \DB::table('taxes')->max('id')) + 5000;

        $this->save($merchant, ['tax_id' => $absent]);

        $this->assertSame((string) $mine, (string) self::stored($store, 'tax_id'),
            'a tax_id naming no row was stored as the store\'s tax class');
    }

    /** And the merchant's OWN id is still accepted — the control that makes the fix a narrowing. */
    #[Test]
    public function test_a_merchant_can_still_choose_one_of_their_own_taxes(): void
    {
        [$merchant, $store] = $this->tenant('a');
        $first = $this->taxIn($store, 'FIRST-VAT');
        $second = $this->taxIn($store, 'SECOND-VAT');

        $this->save($merchant, ['tax_id' => $second]);

        $this->assertSame((string) $second, (string) self::stored($store, 'tax_id'),
            'the merchant can no longer choose their own second tax class, so the predicate is '
            . 'refusing owned rows: ' . var_export(self::stored($store, 'tax_id'), true));
        $this->assertNotSame((string) $first, (string) self::stored($store, 'tax_id'));
    }

    // ────────────────────────────────── (2) the severity assessment, asserted not assumed

    /**
     * THE "ZERO IMPACT" HALF, KEYED ON THE DATA'S PROVENANCE AND NOT ON A SPELLING.
     *
     * Nothing prices from `tax_options.tax_id`: the cart total is decided by the tax on the
     * PRODUCT. If that stops being true the finding is no longer a hardening fix and this case says
     * so.
     *
     * **THE FIRST VERSION OF THIS CASE WAS A CENSUS KEYED ON THE WRONG THING AND IT REPORTED SIX
     * FALSE POSITIVES**, which is worth recording because it is `CLAUDE.md` §3's trap in a shape
     * that document does not list. It searched for the literal `['tax_id']` anywhere under `app/`
     * and `packages/workdo/` — and `tax_id` is also an ordinary PRODUCT column carried through the
     * cart-line arrays, so it matched `$line['tax_id']` in `Cart`, `$order_array['tax_id']` in
     * `Order`, `$response['tax_id']` in `NMIPayController` and three more. Every one of those is a
     * product tax group and none is a tax-option setting. **A census keyed on a column NAME cannot
     * answer a question about one TABLE's column**, and it failed in the direction that looks like
     * a finding.
     *
     * Re-keyed on **where the array came from**: capture every variable assigned from a
     * `TaxOption::` query, then ask whether that variable is indexed by `'tax_id'`. Provenance is
     * the thing the question is actually about, and a variable named anything at all is covered.
     *
     * **AND THE BOUND IS STATED RATHER THAN HIDDEN.** Provenance can only be followed inside one
     * file, so a tax-option array built in a controller and read in a Blade is invisible to it —
     * which is exactly the one legitimate reader (`setting/tax_opt_setting.blade.php`'s
     * `Form::select` default). The second case below covers that shape by variable name across the
     * whole corpus, and finds that one site and nothing else. Neither half is complete alone and
     * both are needed; a reader should know that rather than believe one number.
     */
    #[Test]
    public function test_nothing_reads_a_tax_id_off_an_array_built_from_the_tax_options_table(): void
    {
        $variables = 0;
        $reads = [];

        foreach ($this->phpAndBladeFiles() as $relative => $source) {
            if (! str_contains($source, 'TaxOption')) {
                continue;
            }

            preg_match_all('#\$(\w+)\s*=\s*(?:\(array\)\s*)?TaxOption::#', $source, $matches);
            $names = array_unique($matches[1]);
            $variables += count($names);

            foreach ($names as $name) {
                $pattern = '#\$' . preg_quote($name, '#') . '\s*\[\s*[\'"]tax_id[\'"]\s*\]#';

                if (preg_match($pattern, $source) === 1) {
                    $reads[] = $relative . '  $' . $name . "['tax_id']";
                }
            }
        }

        $this->assertGreaterThan(5, $variables,
            'premise: only ' . $variables . ' variables were found to be assigned from a '
            . '`TaxOption::` query, so "nothing reads tax_id off one" would be a statement about '
            . 'the regex rather than about the code.');

        $this->assertSame([], $reads,
            'something now reads `tax_id` out of an array built from the tax_options table, so '
            . 'P4-F080 may no longer be zero-impact and its severity must be re-assessed: '
            . implode(', ', $reads));
    }

    /**
     * THE CROSS-FILE SHAPE the provenance census cannot see: a tax-option array built in one file
     * and indexed in another. Bounded by variable NAME, which is the one dimension available once
     * provenance is out of reach — so this half is a dangerous-spellings search and is only
     * trustworthy BESIDE the case above, not instead of it.
     *
     * The single expected site is the settings form's own `Form::select` default, which is the
     * reader `GAP-060 WS5` already identified. Anything else is a pricing path.
     */
    #[Test]
    public function test_the_only_cross_file_reader_is_the_settings_form_itself(): void
    {
        $reads = [];

        foreach ($this->phpAndBladeFiles() as $relative => $source) {
            if (preg_match_all(
                '#\$[A-Za-z_]*[Tt]ax_?[Oo]ption[A-Za-z_]*\s*\[\s*[\'"]tax_id[\'"]\s*\]#',
                $source, $matches) >= 1) {
                foreach ($matches[0] as $match) {
                    $reads[] = $relative . '  ' . $match;
                }
            }
        }

        $this->assertCount(1, $reads,
            'the set of tax-option arrays indexed by `tax_id` is no longer exactly the settings '
            . "form's own select: " . implode(', ', $reads));
        $this->assertStringStartsWith('resources/views/setting/tax_opt_setting.blade.php', $reads[0],
            'the one reader is no longer the settings form, so something else consumes the stored '
            . 'tax class: ' . $reads[0]);
    }

    /**
     * Every PHP and Blade source under the three trees, by relative path.
     *
     * @return array<string,string>
     */
    private function phpAndBladeFiles(): array
    {
        $files = [];

        foreach (['app', 'packages/workdo', 'resources/views'] as $tree) {
            $root = base_path($tree);

            if (! is_dir($root)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $relative = str_replace(base_path() . '/', '', $file->getPathname());
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }

    // ───────────────────────────────── (3) the worse bug — PINNED, with its reason

    /**
     * SAVING THE FORM WITHOUT `tax_id` REPLACES THE MERCHANT'S CHOICE. Pinned, not fixed: making
     * a save preserve it is a change to what a save does, with no owner decision behind it and no
     * user-visible effect while nothing reads the column.
     *
     * IF THIS GOES RED BECAUSE THE SAVE NOW PRESERVES THE CHOICE, invert it and say so in
     * `PHASE-04-FINDINGS-REGISTER`. Do not delete it.
     */
    #[Test]
    public function test_a_save_without_the_field_replaces_the_stored_choice(): void
    {
        [$merchant, $store] = $this->tenant('a');
        $first = $this->taxIn($store, 'FIRST-VAT');
        $second = $this->taxIn($store, 'SECOND-VAT');

        $this->save($merchant, ['tax_id' => $second]);
        $this->assertSame((string) $second, (string) self::stored($store, 'tax_id'),
            'premise: the deliberate choice was not stored, so nothing can be shown to replace it.');

        /* An ordinary save of the same form, with the select omitted. */
        $this->save($merchant);

        $this->assertSame((string) $first, (string) self::stored($store, 'tax_id'),
            "the merchant's stored tax class SURVIVED a save that omitted the field. That is the "
            . 'better behaviour and this case pins the worse one — invert it and record the '
            . 'decision in PHASE-04-FINDINGS-REGISTER rather than deleting it.');
    }

    /** CONTROL: the fields the form is actually about are still written. */
    #[Test]
    public function test_the_price_type_and_display_fields_are_still_written(): void
    {
        [$merchant, $store] = $this->tenant('a');
        $this->taxIn($store, 'ONLY-VAT');

        $response = $this->save($merchant, ['price_suffix' => 'inc. VAT']);

        $this->assertStringNotContainsStringIgnoringCase('permission den',
            (string) $response->getSession()->get('error'),
            'the save was refused outright, so nothing below is about what it wrote');

        $this->assertSame('inclusive', (string) self::stored($store, 'price_type'));
        $this->assertSame('including', (string) self::stored($store, 'shop_price'));
        $this->assertSame('including', (string) self::stored($store, 'checkout_price'));
        $this->assertSame('inc. VAT', (string) self::stored($store, 'price_suffix'));
    }
}
