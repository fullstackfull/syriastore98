<?php

namespace Tests\Unit\Ui;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-408` — THE STOREFRONT CHECKOUT SCRIPT MUST READ ITS SETTINGS FOR THE STORE THE ROUTE NAMES.
 * =================================================================================================
 *
 * `front_end/common/checkout/checkout_js.blade.php` chose the PayFast host (sandbox vs live) from
 *
 *     $payfast_mode = \App\Models\Utility::GetValueByName('payfast_mode');   // NO store argument
 *
 * `GetValueByName($name, $store_id = '')` falls back, when the store id is empty, to
 * `getCurrentStore() ?: getRouteStoreId()`. CLAUDE.md §1 records that `getCurrentStore()` reads the
 * DEFAULT `web` guard — which for a visitor who ALSO holds a merchant panel login answers for *that
 * merchant's* store, not the storefront the slug addresses. So a merchant browsing another store's
 * checkout would have the PayFast mode resolved from THEIR OWN store's setting, choosing the wrong
 * gateway host for the shopper in front of them. Every sibling reads it store-scoped already —
 * `front_end/pages/checkout.blade.php` passes `$store->id`, as do `Setting.php` and `Utility.php`.
 *
 * `$store` is in this partial's scope (it already renders `$store->slug`), so the fix is to pass it,
 * exactly as the sibling does. This census is the guard: the storefront checkout render needs a
 * store fixture the suite does not stand up here, so the honest cover is a source assertion that the
 * partial makes NO store-unscoped `GetValueByName(...)` call. Comments are stripped first — a census
 * that reads comments can be satisfied by prose about the thing it measures (CLAUDE.md §3).
 */
class CheckoutJsReadsSettingsStoreScopedTest extends TestCase
{
    use StripsSourceComments;

    private const PARTIAL = 'resources/views/front_end/common/checkout/checkout_js.blade.php';

    public function test_checkout_js_makes_no_store_unscoped_getvaluebyname_call(): void
    {
        // `sourceWithoutComments` takes a repo-relative path, reads it, asserts it exists, and
        // strips comments by the file's type (Blade `{{-- --}}` here) — so prose about the call
        // cannot satisfy or break the census (CLAUDE.md's census-reads-comments trap).
        $source = $this->sourceWithoutComments(self::PARTIAL);

        // A store-UNSCOPED call is `GetValueByName( 'name' )` with no second argument — i.e. no
        // comma before the closing paren. The store-scoped form carries `, $store->id`.
        $unscoped = preg_match_all(
            "/GetValueByName\\(\\s*'[^']*'\\s*\\)/",
            $source,
            $m
        );

        $this->assertSame(
            0,
            $unscoped,
            "checkout_js.blade.php calls GetValueByName without a store id — the GAP-408 cross-store "
            . "settings read. Pass the route-resolved store (\$store->id), as "
            . "front_end/pages/checkout.blade.php already does. Offending call(s): "
            . implode(' | ', $m[0] ?? [])
        );

        // Positive premise: the file really does read a setting store-scoped now, so the census is
        // not vacuously green against a file that stopped reading settings at all.
        $this->assertMatchesRegularExpression(
            "/GetValueByName\\(\\s*'payfast_mode'\\s*,/",
            $source,
            'checkout_js.blade.php should still read payfast_mode, now store-scoped'
        );
    }
}
