<?php

namespace Tests\Feature\Merchant;

use App\Models\Store;
use App\Models\TaxOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-983 / J183 — THE TAX PANEL KEEPS ITS WORKING BEHAVIOUR WHILE ONE DEAD CONTROL LEAVES IT.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (`J183`): "Remove the redundant nonfunctional tax display control
 * while preserving the working `price_type`/`shop_price` behaviour. Implement the declared
 * time-format preference correctly."
 *
 * WHAT WAS REMOVED. The `display_tax_option` select ("As a single total" / "Itemized") on
 * `setting/tax_opt_setting.blade.php`, and the single `$post['display_tax_option'] = ...` line in
 * `TaxOptionController::taxSettings()` that stored it. MEASURED before the removal: that assignment
 * was the ONLY occurrence of `['display_tax_option']` anywhere under `app/`, so the value was
 * written, re-rendered into its own select, and read by nothing that affects a price, a document or
 * a page. A merchant could choose Itemized, save, and get a single total for ever.
 *
 * WHY THIS FILE EXISTS RATHER THAN A ONE-LINE DIFF REVIEW. The `display_tax_option` assignment sat
 * INSIDE `taxSettings()`, three lines above the branch that rewrites `shop_price` and
 * `checkout_price` to agree with `price_type` — and ten call sites in `app/` read
 * `price_type == 'inclusive' && shop_price == 'including'` or its negation. So the risk of this
 * removal is not that something still reads the dead name; it is that a handler edit three lines
 * from a pricing branch disturbs the branch. The existing control
 * (`Tests\Feature\Commerce\TaxOptionTaxIdOwnershipTest::test_the_price_type_and_display_fields_are_still_written`)
 * drives ONE combination — inclusive/including/including, which is also the combination the rewrite
 * leaves alone, so it cannot see the rewrite happen at all. This file drives all four.
 *
 * THE FOUR COMBINATIONS AND WHAT EACH ONE PROVES. `taxSettings()` has three limbs:
 *
 *   price_type   posted shop/checkout     the handler stores        which limb
 *   ----------   --------------------     ------------------        ----------
 *   inclusive    including/including      as posted                 the `else` (agreement)
 *   inclusive    exclusive/exclusive      including/including       limb 1 (the REWRITE)
 *   exclusive    exclusive/exclusive      as posted                 the `else` (agreement)
 *   exclusive    including/including      exclusive/exclusive       limb 2 (the REWRITE)
 *
 * Only the two rewriting rows can tell a live rewrite from a handler that merely echoes the post,
 * which is why a single-combination control is not evidence. The success MESSAGE is asserted too:
 * the rewrite replaces it with a note about uniform prices rather than a confirmation, and that
 * substitution is what the `checkout_price` instruction on the panel promises a merchant — so a
 * removal that broke it would make a shipped instruction false.
 */
class TaxOptionSaveKeepsPriceBehaviourTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /* ======================================================= the removal ===================== */

    /**
     * THE CONTROL IS GONE FROM THE PANEL.
     *
     * Asserted on the rendered panel rather than on the view's source, because a source assertion
     * would be satisfied by a control moved into a component or an `@include`.
     */
    #[Test]
    public function test_the_dead_tax_display_select_is_no_longer_on_the_panel(): void
    {
        $html = $this->panel();

        $this->assertStringContainsString('id="checkout_price"', $html,
            'the tax panel did not render its own controls, so a "the select is absent" assertion '
            . 'here is satisfied by an empty page (CLAUDE.md §6 trap 1).');

        $this->assertDoesNotMatchRegularExpression('/<select[^>]*(id|name)="display_tax_option"/', $html,
            'the `display_tax_option` select is still on the tax panel. It stored a value nothing '
            . 'read, which is the misleading control J183 removed.');
        $this->assertStringNotContainsString('As a single total', $html,
            'the removed select\'s option text is still on the panel.');
    }

    /** And the write is gone: posting the name stores nothing. */
    #[Test]
    public function test_posting_the_removed_name_stores_nothing(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->save($merchant, ['display_tax_option' => 'itemized']);

        $this->assertNull(self::stored($store, 'display_tax_option'),
            'the handler still writes `display_tax_option`. Nothing under app/ reads it, so the '
            . 'row is a stored lie — and a value a merchant can still post is a control that was '
            . 'hidden rather than removed.');
    }

    /**
     * THE NAME IS READ BY NOTHING UNDER `app/`, AND IT IS NOW WRITTEN BY NOTHING EITHER.
     *
     * Asserted by shape over `app/`, with comments stripped via `token_get_all()`, because this
     * change added a comment to `TaxOptionController` that NAMES the removed key — the
     * census-reads-comments trap arriving in the diff that creates it (`CLAUDE.md` §3).
     */
    #[Test]
    public function test_no_file_under_app_reads_or_writes_the_removed_name(): void
    {
        $root = dirname(__DIR__, 3);
        $hits = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $relative = str_replace($root . '/', '', $file->getPathname());
            $source = $this->sourceWithoutComments($relative);

            if (str_contains($source, 'display_tax_option')) {
                $hits[] = $relative;
            }
        }

        sort($hits);

        $this->assertSame([], $hits, sprintf(
            "`display_tax_option` is back in %d file(s) under app/ outside a comment. J183 removed "
            . "the control; if something now READS the name, the control has to come back with it "
            . "rather than the name reappearing on its own:\n  %s",
            count($hits), implode("\n  ", $hits)
        ));
    }

    /* ============================================ the behaviour that is preserved ============= */

    /**
     * ALL FOUR `price_type` COMBINATIONS, so the rewrite is measured happening and not happening.
     *
     * @param  string  $priceType      what the form posts for price_type
     * @param  string  $postedPrices   what it posts for BOTH shop_price and checkout_price
     * @param  string  $expected       what must be stored for both
     * @param  bool    $rewritten      whether this combination is one the handler rewrites
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('priceCombinations')]
    public function test_the_price_type_rewrite_is_intact(
        string $priceType,
        string $postedPrices,
        string $expected,
        bool $rewritten
    ): void {
        [$merchant, $store] = $this->tenant();

        $response = $this->save($merchant, [
            'price_type' => $priceType,
            'shop_price' => $postedPrices,
            'checkout_price' => $postedPrices,
            'price_suffix' => 'suffix-' . $priceType,
        ]);

        $this->assertStringNotContainsStringIgnoringCase('permission den',
            (string) $response->getSession()->get('error'),
            'the save was refused outright, so nothing below is about what it wrote.');

        $this->assertSame($priceType, self::stored($store, 'price_type'),
            'price_type itself was not stored as posted.');
        $this->assertSame($expected, self::stored($store, 'shop_price'), sprintf(
            'posting price_type=%s with shop_price=%s stored %s, not %s. Ten call sites in app/ '
            . 'read these two together, so this is the behaviour J183 said to preserve.',
            $priceType, $postedPrices, var_export(self::stored($store, 'shop_price'), true), $expected
        ));
        $this->assertSame($expected, self::stored($store, 'checkout_price'));
        $this->assertSame('suffix-' . $priceType, self::stored($store, 'price_suffix'),
            'the field that sat NEXT TO the removed select is no longer written, so the removal '
            . 'took a live control with it.');

        /* THE MESSAGE IS PART OF THE BEHAVIOUR. The rewrite replaces the confirmation with a note
           about uniform prices, which is exactly what the panel's `checkout_price` instruction
           tells the merchant will happen. */
        $flash = (string) $response->getSession()->get('success');

        if ($rewritten) {
            $this->assertStringContainsString('uniform', $flash, sprintf(
                'price_type=%s with %s prices is a combination the handler REWRITES, and the '
                . 'message is still the plain confirmation. The panel\'s own instruction promises '
                . 'the merchant a note about keeping prices uniform instead.',
                $priceType, $postedPrices
            ));
        } else {
            $this->assertStringNotContainsString('uniform', $flash, sprintf(
                'price_type=%s with %s prices already agrees, so nothing is rewritten and the '
                . 'message must be the ordinary confirmation. A handler that always says "uniform" '
                . 'would pass the rewritten rows above while rewriting nothing.',
                $priceType, $postedPrices
            ));
        }
    }

    /** @return array<string, array{0:string,1:string,2:string,3:bool}> */
    public static function priceCombinations(): array
    {
        return [
            'inclusive, already agreeing' => ['inclusive', 'including', 'including', false],
            'inclusive, disagreeing — REWRITTEN' => ['inclusive', 'exclusive', 'including', true],
            'exclusive, already agreeing' => ['exclusive', 'exclusive', 'exclusive', false],
            'exclusive, disagreeing — REWRITTEN' => ['exclusive', 'including', 'exclusive', true],
        ];
    }

    /* ================================================================= helpers ================= */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission(User::find($merchant->id), 'Manage Tax-option');

        return [User::find($merchant->id), $store];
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

        $value = DB::table('tax_options')
            ->where('store_id', $store->id)->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }

    /** The rendered tax panel, out of the AJAX envelope the browser receives. */
    private function panel(): string
    {
        [$merchant] = $this->tenant();
        $this->grantPermission(User::find($merchant->id), \App\Services\StoreSettingsAccess::PERMISSION);

        $response = $this->actingAs(User::find($merchant->id))
            ->post('/setting-form', ['tab_type' => 'tax_opt_setting']);

        $this->assertSame(200, $response->getStatusCode(),
            'the tax panel did not render, so every assertion about it would be vacuous.');

        $json = json_decode($response->getContent(), true);

        $this->assertTrue((bool) ($json['is_success'] ?? false),
            'the tax panel came back as a refusal: ' . ($json['msg'] ?? ''));

        return (string) ($json['data']['content'] ?? '');
    }
}
