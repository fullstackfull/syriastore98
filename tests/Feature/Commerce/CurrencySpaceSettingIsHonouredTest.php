<?php

namespace Tests\Feature\Commerce;

use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-528` — "WITHOUT SPACE" DID NOTHING, AND THE REASON IS OPERATOR PRECEDENCE IN A MONEY
 * FORMATTER.
 * =================================================================================================
 *
 * Two of the three sibling formatters in `app/Helper/helper.php` decided the currency space with
 *
 *     ((isset($currency_space) && $currency_space) == 'withspace' ? ' ' : '')
 *
 * The parentheses make the left operand a **boolean**, so the comparison is `true == 'withspace'`,
 * which PHP settles by casting the STRING to bool — and every non-empty string is true. MEASURED,
 * by evaluating the shipped expression against the real stored values:
 *
 *     value          shipped expression    correct (=== 'withspace')
 *     null           none                  none
 *     ''             none                  none
 *     'withspace'    SPACE                 SPACE
 *     'withoutspace' SPACE                 none        <-- the defect, and the only row that moves
 *
 * So **"Without space" printed a space**, and only a store that had NEVER saved the panel got none.
 * `currency_setting.blade.php` offers exactly those two values, so the setting was inert in the one
 * direction a merchant would ever change it for.
 *
 * ------------------------------------------------------------------------------------------------
 * **THE CORRECT FORM IS NOT THIS FILE'S OPINION — THE CODEBASE ALREADY HAS IT.**
 * `order_currency_format_with_sym` initialises `$currency_space = ''` and then reads
 * `($currency_space === 'withspace')`. The other two did not. That is the same asymmetry
 * `CLAUDE.md` records for the coupon writers — *the caps were scoped and the writers were not*.
 *
 * **BUT THE THREE DO NOT HAVE THE SAME JOB, AND THIS FILE'S FIRST DRAFT ASSERTED THAT THEY DID.**
 * It drove all three with a store id and required identical output. Measured instead of assumed,
 * and both halves of the assumption were wrong:
 *
 *   | formatter | its second argument | settings it reads | `withoutspace` before the fix |
 *   |---|---|---|---|
 *   | `currency_format_with_sym` | `$store_id` | **the STORE's** (`getAdminAllSetting`) | `'$ 1,234.50 '` — **the live merchant defect** |
 *   | `default_currency_format_with_sym` | `$store_id`, **ignored until GAP-529 closed, honoured now** | **the OPERATOR's** with no store id; **the NAMED STORE's** with one (`getAdminAllSetting`) | `'$1,234.50'` — correct only because the operator has no row; the expression was **latent** |
 *   | `order_currency_format_with_sym` | `$order_id`, **not a store** | the ORDER's store | `'1234.5'` for a store id — it found no order and returned the price unformatted |
 *
 * So the "three must agree" assertion was comparing a function called wrongly against two with
 * different sources, and would have been satisfied or broken for reasons that are not this defect.
 * Each is now driven THROUGH ITS OWN DOOR: the store formatter with a store, the operator formatter
 * with an operator-level row, and the order formatter with a real order. **That `default_currency_
 * format_with_sym` took a `$store_id` it never used was a second finding, raised as `GAP-529`
 * rather than fixed here** — changing which settings a money formatter reads is not a precedence
 * repair.
 *
 * **GAP-529 IS NOW CLOSED, AND THE ROW ABOVE IS CORRECTED RATHER THAN DELETED.** The store limb
 * calls `getAdminAllSetting(null, $store_id)`, so a named store really is formatted with its own
 * settings and the two store-capable formatters agree. The `withoutspace` column is a reading of
 * the pre-fix tree and is kept as the record of what the defect looked like; the second column is
 * a reading of the code and had to move with it. Nothing in THIS file's assertions changed: it
 * drives the operator formatter with no store id, which is the limb GAP-529 left alone.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY THIS IS A DEFECT FIX AND NOT A CHANGE TO WHAT A STORE RENDERS.** Every row of the table
 * above is unchanged except `'withoutspace'`, which moves to what the merchant chose. An unset
 * store renders exactly as before — asserted below, because that is the claim that makes this safe
 * to ship, and it is also the claim a careless "tidy-up" of this expression would break.
 *
 * Nothing parses these formatters' output back into a number (checked: the only `(float)` near a
 * call site is on the INPUT), so a space is presentation and not an arithmetic input.
 *
 * ------------------------------------------------------------------------------------------------
 * **WHY IT WAS REPORTED AND NOT FIXED BEFORE, and why that is not a decision being overridden.**
 * `currency_setting.blade.php`'s own comment records the measurement and says: *"`app/Helper/
 * helper.php` is not this workstream's file and this is a money formatter, so the defect is
 * REPORTED rather than patched here."* That was a FILE-OWNERSHIP scope limit taken by a guidance
 * slice, not an owner decision and not a finding that the fix is wrong. The settings remainder is
 * this slice, the item is open BECAUSE the control does not work, and `SettingsChoiceGroupGuidance
 * Test` names what to do when the formatter is fixed. This does that.
 */
final class CurrencySpaceSettingIsHonouredTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private function setting(Store $store, string $name, string $value): void
    {
        DB::table('settings')->insert([
            'store_id' => $store->id, 'name' => $name, 'value' => $value,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new \App\Models\Setting)->flushCache();
        Cache::flush();
    }

    /**
     * A store with a known symbol and separators, so the only thing that varies between cases is
     * the space. Without pinning the separators the assertions would also be about
     * `CurrencySeparators`' defaults, which are another row's subject.
     */
    private function storeWithSpace(?string $space): Store
    {
        [, $store] = $this->makeTenant();

        $this->setting($store, 'defult_currancy_symbol', '$');
        $this->setting($store, 'site_currency_symbol_position', 'pre');
        /* `defult_currancy` IS REQUIRED ALONGSIDE `site_currency_symbol_name`, and omitting it is
           not a cosmetic fixture gap: `currency_format_with_sym` reads
           `$company_settings['defult_currancy']` UNGUARDED inside `if (isset($company_settings
           ['site_currency_symbol_name']))`, so a store with the one and not the other is
           "Undefined array key" -- an ErrorException on every priced surface. Measured while
           writing this file. The panel saves the pair together, so it is latent in production
           rather than live; recorded here because the next fixture will meet it too. */
        $this->setting($store, 'site_currency_symbol_name', 'symbol');
        $this->setting($store, 'defult_currancy', 'USD');
        $this->setting($store, 'decimal_separator', 'dot');
        $this->setting($store, 'thousand_separator', 'comma');

        if ($space !== null) {
            $this->setting($store, 'currency_space', $space);
        }

        return $store;
    }

    /**
     * The STORE formatter only, which is the one a merchant's own `currency_space` reaches.
     *
     * The first draft looped all three here with `$store->id`, which drove one of them through the
     * wrong door entirely — see the table in this class's docblock. The other two have their own
     * cases.
     *
     * @return array<string,string> formatter name => what it rendered
     */
    private function renderAll(Store $store, float $price = 1234.5): array
    {
        return ['currency_format_with_sym' => (string) currency_format_with_sym($price, $store->id)];
    }

    // =============================================================================================
    //  1. THE PREMISE — the expression really does behave as this file's table says
    // =============================================================================================

    /**
     * Evaluated here rather than described, because the whole defect is a precedence claim and a
     * reader should not have to take it on trust. This is the SHIPPED expression, copied.
     */
    public function test_the_shipped_expression_cannot_tell_the_two_values_apart(): void
    {
        $shipped = static function (?string $value): bool {
            if ($value !== null) {
                $currency_space = $value;
            }

            return ((isset($currency_space) && $currency_space) == 'withspace');
        };

        $this->assertTrue($shipped('withspace'),
            'premise: the shipped expression does not add a space for `withspace`');
        $this->assertTrue($shipped('withoutspace'),
            'premise: the shipped expression no longer adds a space for `withoutspace`, so the '
            . 'defect this file is about is not the defect the code has. Re-measure before fixing.');
        $this->assertFalse($shipped(null),
            'premise: an unset value adds a space, so the "unset is unaffected" claim below is '
            . 'false and the change is NOT safe to ship as described');
        $this->assertFalse($shipped(''),
            'premise: an empty value adds a space');
    }

    // =============================================================================================
    //  2. THE DEFECT, THROUGH THE REAL FORMATTERS
    // =============================================================================================

    public function test_without_space_really_prints_no_space(): void
    {
        $store = $this->storeWithSpace('withoutspace');

        foreach ($this->renderAll($store) as $fn => $rendered) {
            /* THE PREMISE OF EACH ROW: the formatter produced a priced string at all, so a case
               cannot pass because the function returned '' or threw. */
            $this->assertStringContainsString('1,234', $rendered,
                "{$fn} did not format the number, so what follows measures nothing: " . $rendered);

            $this->assertStringNotContainsString('$ ', $rendered, sprintf(
                '%s printed a space after the symbol although the store chose `withoutspace`. '
                . "Rendered: %s", $fn, var_export($rendered, true)));
        }
    }

    public function test_with_space_still_prints_one(): void
    {
        /* THE OTHER DIRECTION. A formatter that never printed a space would satisfy the case above
           and would break the merchants who DID choose `withspace`. */
        $store = $this->storeWithSpace('withspace');

        foreach ($this->renderAll($store) as $fn => $rendered) {
            $this->assertStringContainsString('$ ', $rendered, sprintf(
                '%s printed no space although the store chose `withspace`. Rendered: %s',
                $fn, var_export($rendered, true)));
        }
    }

    /**
     * AN UNSET STORE RENDERS EXACTLY AS IT DID. This is the claim that makes the change safe to
     * ship: no store gets a behaviour it did not ask for, because the only value whose rendering
     * moves is the one a merchant explicitly chose.
     */
    public function test_a_store_that_never_saved_the_panel_is_unaffected(): void
    {
        $store = $this->storeWithSpace(null);

        foreach ($this->renderAll($store) as $fn => $rendered) {
            $this->assertStringContainsString('1,234', $rendered,
                "{$fn} did not format the number: " . $rendered);
            $this->assertStringNotContainsString('$ ', $rendered, sprintf(
                '%s now prints a space for a store that never saved this panel, so the change is '
                . 'NOT confined to stores that chose. Rendered: %s', $fn, var_export($rendered, true)));
        }
    }

    // =============================================================================================
    //  3. EACH FORMATTER THROUGH ITS OWN DOOR
    // =============================================================================================

    /**
     * THE OPERATOR FORMATTER'S HALF, which is LATENT rather than live and is driven anyway.
     *
     * `default_currency_format_with_sym` reads `getSuperAdminAllSetting()` — which takes no
     * arguments, so the `$store_id` it is handed is ignored entirely. A merchant's `currency_space`
     * therefore never reaches it, which is why it rendered correctly in the probe while carrying the
     * same defective expression. Set the row the operator actually reads and the defect appears.
     *
     * Without this case the fix to that function would be unverified, and an unverified half of a
     * two-function change is how one gets reverted later as "unused".
     */
    public function test_the_operator_formatter_honours_the_operators_own_choice(): void
    {
        $operator = $this->makePlatformAdmin();

        [, $store] = $this->makeTenant();
        $operator->current_store = $store->id;
        $operator->save();

        foreach ([
            'defult_currancy_symbol' => '$',
            'site_currency_symbol_position' => 'pre',
            'decimal_separator' => 'dot',
            'thousand_separator' => 'comma',
            'currency_space' => 'withoutspace',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'store_id' => $store->id, 'name' => $name, 'value' => $value,
                'created_by' => $operator->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (new \App\Models\Setting)->flushCache();
        /* `super_admin_details` is a 3600s `Cache::remember`, so without this the formatter reads
           the pre-fixture operator — CLAUDE.md records the same trap for `admin_details`. */
        Cache::forget('super_admin_details');
        Cache::flush();

        $rendered = (string) default_currency_format_with_sym(1234.5);

        $this->assertStringContainsString('1,234', $rendered,
            'premise: the operator formatter did not format the number, so the fixture is not '
            . 'reaching `getSuperAdminAllSetting()` and this case measures nothing: ' . $rendered);

        $this->assertStringNotContainsString('$ ', $rendered, sprintf(
            'default_currency_format_with_sym printed a space although the operator chose '
            . '`withoutspace`. Rendered: %s', var_export($rendered, true)));
    }

    /**
     * THE ORDER FORMATTER IS THE REFERENCE, AND IT IS DRIVEN WITH AN ORDER.
     *
     * Its second argument is an `$order_id`; handed a store id it finds no order and returns the
     * price unformatted (`'1234.5'`, measured). So this case exists to pin that the reference really
     * is correct — if it ever regresses, the argument that the strict form is the intended one goes
     * with it.
     */
    public function test_the_order_formatter_is_already_correct(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach ([
            'defult_currancy_symbol' => '$',
            'site_currency_symbol_position' => 'pre',
            'site_currency_symbol_name' => 'symbol',
            'defult_currancy' => 'USD',
            'decimal_separator' => 'dot',
            'thousand_separator' => 'comma',
            'currency_space' => 'withoutspace',
        ] as $name => $value) {
            $this->setting($store, $name, $value);
        }

        /* `orders` has no `order_id` or `price` column -- measured against
           `Schema::getColumnListing('orders')`, because the first draft guessed both and the insert
           failed. The formatter only needs the row's `store_id`, which is what it resolves its
           settings from, so the fixture is deliberately minimal rather than a plausible order. */
        $orderId = (int) DB::table('orders')->insertGetId([
            'product_order_id' => 'ORD-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'final_price' => 1234.5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $rendered = (string) order_currency_format_with_sym(1234.5, $orderId);

        $this->assertStringContainsString('1,234', $rendered,
            'premise: the order formatter returned the price unformatted, which is what it does '
            . 'when it finds no order — so the fixture, not the formatter, is what this measured: '
            . $rendered);

        $this->assertStringNotContainsString('$ ', $rendered, sprintf(
            'order_currency_format_with_sym printed a space for `withoutspace`, so the one '
            . 'formatter that was already correct has regressed. Rendered: %s',
            var_export($rendered, true)));
    }

    /**
     * AND NO FORMATTER STILL CARRIES THE BOOLEAN COMPARISON.
     *
     * A source assertion beside the behavioural ones, for one reason: the two buggy sites are two
     * lines apart in each function (symbol before the number, and after it), so a fix applied to
     * one and not its twin renders correctly for a `pre` symbol position and wrongly for `post` —
     * and the behavioural cases above pin `pre`. This catches the half they cannot see without a
     * second position fixture per case.
     */
    public function test_no_formatter_compares_a_boolean_against_the_setting(): void
    {
        $source = $this->sourceWithoutComments('app/Helper/helper.php');

        $this->assertSame(0, preg_match_all(
            '/\(\s*isset\(\$currency_space\)\s*&&\s*\$currency_space\s*\)\s*==/', $source),
            'a formatter still compares `(isset($x) && $x)` against the setting, which is a '
            . 'BOOLEAN against a string: every non-empty value matches and "Without space" prints '
            . 'a space. Use `$currency_space === \'withspace\'` as '
            . '`order_currency_format_with_sym` does.');

        /* AND THE COMPARISON IS STRICT, so a future `0`/`'0'` cannot match by coercion. */
        $this->assertSame(6, preg_match_all(
            "/\\\$currency_space === 'withspace'/", $source), sprintf(
            'there should be exactly six strict comparisons — two per formatter, for the symbol '
            . 'before the number and after it — and there are %d. A function fixed on one line and '
            . 'not its twin renders correctly for a `pre` symbol and wrongly for `post`.',
            preg_match_all("/\\\$currency_space === 'withspace'/", $source)));
    }
}
