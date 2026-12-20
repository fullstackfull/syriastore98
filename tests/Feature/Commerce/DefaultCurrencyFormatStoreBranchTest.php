<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-529.  `default_currency_format_with_sym($price, $store_id)` DISCARDED THE STORE.
 * =================================================================================================
 *
 * The helper branches on its second parameter and asked `getSuperAdminAllSetting(null, $store_id)`
 * for the named store's bag.  That function DECLARES NO PARAMETERS.  PHP drops extra arguments to a
 * user-defined function silently -- no warning at any error_reporting level -- so the branch ran,
 * the store id went nowhere, and the figure was formatted with the PLATFORM OPERATOR's symbol,
 * symbol position, separators and decimal count.  `HelperCallArityTest` pins the class; this file
 * pins the behaviour.
 *
 * WHAT THIS DEFECT WAS AND WAS NOT, measured before it was fixed rather than asserted after.
 * Zero call sites pass a store id: the three live callers are two platform plan-price views and
 * `LandingPage`'s, all `($plan->price)` only.  So the branch was UNREACHABLE and nothing shipped
 * wrong -- it is a LATENT defect, and the register row that called it live was corrected, not
 * promoted.  The cost of leaving it would have been paid by the first caller to use the parameter,
 * who would have been answered by the operator's bag with nothing to say so.
 *
 * WHY THE `else` LIMB IS DELIBERATELY UNCHANGED, and why that is asserted here too.  With no store
 * named, this is the platform's *default* format, which is exactly what the three live callers want
 * for a platform plan price.  "Fixing" that limb to `getAdminAllSetting()` would have moved a figure
 * on three live surfaces to settle a defect that is not on them.  The second case below fails if
 * someone does.
 *
 * BOTH PRINCIPAL STATES ARE DRIVEN, because `getAdminAllSetting()` resolves its subject from
 * `auth()->user()` and answers through two different limbs: a signed-in merchant reads
 * `created_by = <merchant> AND store_id = <named>`, while an anonymous visitor -- the storefront
 * case, where a per-store format is the whole point -- falls to `store_id = <named>` alone.  A test
 * driving only the merchant would leave the storefront half unmeasured.
 *
 * SCOPE.  Display only, under owner decision D-42.3: no stored amount, calculation, balance,
 * settlement, payment or conversion rate is touched.  The amount is the caller's `$price` either
 * way; only the characters around it change.
 */
class DefaultCurrencyFormatStoreBranchTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();
        [$this->merchant, $this->store] = $this->makeTenant();

        // `getSuperAdminAllSetting()` memoises the operator row under this key for an hour.
        Cache::forget('super_admin_details');

        // The operator's bag: symbol BEFORE the number, dot thousands, comma decimal.
        $this->seedSettings($this->operator->id, $this->operator->current_store, [
            'site_currency_symbol_position' => 'pre',
            'defult_currancy_symbol' => '$',
            'decimal_separator' => 'comma',
            'thousand_separator' => 'dot',
            // `currency_format` IS the decimals key -- `CurrencyDecimals::SETTING`. An earlier
            // draft of this file seeded `currency_decimal_place`, which NOTHING in the repository
            // reads, so both bags silently took the default 2 and this axis was uncovered while
            // the fixture told a reader otherwise.
            'currency_format' => '2',
        ]);

        // The store's bag: every axis the OPPOSITE WAY ROUND, so neither can be mistaken for the other.
        $this->seedSettings($this->merchant->id, $this->store->id, [
            'site_currency_symbol_position' => 'post',
            'defult_currancy_symbol' => '$',
            'decimal_separator' => 'dot',
            'thousand_separator' => 'comma',
            // THREE, not two, so the digit count is an axis this test actually measures: the
            // platform bag says 2 and a formatter reading the wrong bag gets the wrong WIDTH as
            // well as the wrong separators.
            'currency_format' => '3',
        ]);
    }

    private function seedSettings(int $createdBy, $storeId, array $pairs): void
    {
        foreach ($pairs as $name => $value) {
            Setting::withoutGlobalScopes()->create([
                'name' => $name,
                'value' => $value,
                'created_by' => $createdBy,
                'store_id' => $storeId,
            ]);
        }
    }

    public function test_the_two_bags_really_differ_so_neither_case_can_pass_by_coincidence(): void
    {
        $platform = getSuperAdminAllSetting();

        $this->assertSame('pre', $platform['site_currency_symbol_position'] ?? null, 'the operator fixture did not land; every case below would be meaningless');
        $this->assertSame('comma', $platform['decimal_separator'] ?? null);

        $storeBag = getAdminAllSetting(null, $this->store->id);

        $this->assertSame('post', $storeBag['site_currency_symbol_position'] ?? null, 'the store fixture did not land');
        $this->assertSame('dot', $storeBag['decimal_separator'] ?? null);

        $this->assertNotSame(
            $platform['site_currency_symbol_position'],
            $storeBag['site_currency_symbol_position'],
            'the two bags agree, so a formatter reading the wrong one would be invisible'
        );

        /* THE OTHER THREE AXES, asserted rather than assumed. The case above named only the symbol
           position, so a fixture row that failed to land on any of these would leave the
           expectations below passing off the formatter's own defaults. All four differ. */
        $this->assertSame('dot', $platform['thousand_separator'] ?? null);
        $this->assertSame('comma', $storeBag['thousand_separator'] ?? null);
        $this->assertSame('2', (string) ($platform['currency_format'] ?? ''));
        $this->assertSame('3', (string) ($storeBag['currency_format'] ?? ''));

        /* THE BAGS CANNOT MERGE. `getAdminAllSetting()`'s anonymous limb is
           `Setting::where('store_id', $store_id)` with no principal predicate, so if the operator's
           rows ever landed at the SAME store id they would be read together and `pluck()` would
           resolve by insertion order -- the store cases below would then pass for the wrong reason.
           `makePlatformAdmin()` leaves `current_store` null today; this asserts it rather than
           relying on it. */
        $this->assertNotSame(
            (string) $this->operator->current_store,
            (string) $this->store->id,
            'the operator and the tenant share a store id, so the anonymous limb reads a MERGED bag '
            . 'and every store expectation below could pass without the fix'
        );
    }

    public function test_a_named_store_is_formatted_with_that_stores_settings_for_a_signed_in_merchant(): void
    {
        $this->actingAs($this->merchant);

        $formatted = default_currency_format_with_sym(1234.5, $this->store->id);

        // post-position, comma thousands, dot decimal, THREE decimals -> `1,234.500$`
        $this->assertSame('1,234.500$', $formatted);
        $this->assertStringEndsWith('$', $formatted, 'the symbol is after the number, which only the STORE bag asks for');
    }

    public function test_a_named_store_is_formatted_with_that_stores_settings_for_an_anonymous_visitor(): void
    {
        // Nobody signed in: the storefront case, which reaches getAdminAllSetting()'s store-only limb.
        $this->assertNull(auth()->user());

        $formatted = default_currency_format_with_sym(1234.5, $this->store->id);

        $this->assertSame('1,234.500$', $formatted);
    }

    public function test_with_no_store_named_the_platform_default_is_still_used(): void
    {
        $this->actingAs($this->merchant);

        // pre-position, dot thousands, comma decimal -> `$1.234,50`
        $formatted = default_currency_format_with_sym(1234.5);

        $this->assertSame('$1.234,50', $formatted);
        $this->assertStringStartsWith('$', $formatted, 'the else limb must keep answering from the platform bag; three live plan-price callers depend on it');
    }

    public function test_the_sibling_formatter_already_agreed_and_still_does(): void
    {
        $this->actingAs($this->merchant);

        // currency_format_with_sym() has resolved its store branch through getAdminAllSetting() all
        // along; after the fix the two formatters answer the same way for the same store, which is
        // the property that was missing and is the reason the fix is this one line.
        $this->assertSame(
            currency_format_with_sym(1234.5, $this->store->id),
            default_currency_format_with_sym(1234.5, $this->store->id),
            'the two formatters disagree about one store, which is the defect GAP-529 recorded'
        );
    }
}
