<?php

namespace Tests\Feature\Merchant;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P2.5-C-01` (D-41) — the glyph tiles are ON THE PAGE, in all four combinations.
 * =================================================================================================
 *
 * `OrderScreenIconBadgeTest` is a source census over `resources/views/order/view.blade.php`. It can
 * prove the markup is written; it cannot prove it is REACHED. `order/view.blade.php` is 1,900 lines
 * with `@permission`, `module_is_active()` and `@if` branches throughout, and `CLAUDE.md` §3 records
 * the failure that follows: a Blade whose content never renders while the chrome answers HTTP 200,
 * which a status-code assertion photographs as the screen. Both badges sit in the address row, which
 * is inside no gate — so this case is cheap, and the point is that nothing else says so.
 *
 * FOUR LEGS WITH A PREMISE EACH, which is the part most people omit. A leg that quietly collapses
 * into the default locale or the light layout reports a pass for a combination it never rendered,
 * so each asserts the direction it is in (`dir="rtl"` / `dir="ltr"`) and the presence or ABSENCE of
 * `data-ss-theme="dark"` before it looks at anything else. `app()->setLocale()` is set after the
 * request because `SetLocate` re-reads the session per request.
 *
 * WHAT THIS CASE DELIBERATELY DOES NOT CLAIM.
 *
 *   - IT MEASURES NO PIXEL AND NO CONTRAST. The tile's colour comes from `--ss-info-bg` /
 *     `--ss-danger-bg` through a stylesheet this harness does not execute; the arithmetic over the
 *     declared token values is in `OrderScreenIconBadgeTest`, and no capture was taken.
 *   - `resources/views/order/refund_details.blade.php` IS NOT DRIVEN HERE. Its four legs are in
 *     `RefundDetailsScreenRendersTest`, which also corrects what this paragraph first said. It
 *     claimed *"nothing in the suite renders it over HTTP — every reference to it in `tests/` is a
 *     source census"*, and that was wrong: `RefundSettlementCarriesTheTaxTest` drives the real
 *     route and asserts 200 on it, naming the view only in a comment. **I had grepped `tests/` for
 *     the VIEW NAME, and a census keyed on the name of the thing rendered cannot see a test that
 *     renders it by ROUTE.** The true version of the claim was "no test renders it in four
 *     combinations and none looks at the badges", which is now closed.
 */
class OrderScreenIconBadgeRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;
    private Store $store;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        /* LARATRUST, NOT SPATIE: `@can()` is permanently false here (`permissions_as_gates =>
           false`), so the permissions have to come from a real role or the page renders its
           chrome and none of its regions. */
        foreach (['Show Order', 'Manage Order'] as $permission) {
            $this->grantPermission(User::find($this->merchant->id), $permission);
        }

        $this->merchant = User::find($this->merchant->id);

        $this->orderId = $this->makeOrder($this->store, ['product_order_id' => 'BADGE-1'])->id;
    }

    #[Test]
    public function test_both_glyph_tiles_render_in_both_directions_and_both_schemes(): void
    {
        foreach ([['en', false], ['en', true], ['ar', false], ['ar', true]] as [$language, $dark]) {
            $leg = $language . '/' . ($dark ? 'dark' : 'light');

            /* BOTH, and the session alone is not enough. `SetLocate::handle()` reads
               `Session::get('LANGUAGE')` first, but only inside `if (file_exists(storage_path() .
               "/installed"))`; with no install marker the whole block is skipped and the request
               falls back to the user's own column. Setting `users.language` as well is what makes
               the Arabic leg Arabic in either case, and it is how
               `DashboardTablesCannotOverflowThePageTest` drives the same four legs. Measured here:
               the session-only version rendered `lang="en" dir="ltr"` on the `ar` leg, and the
               per-leg premise below is what caught it rather than two passing Arabic legs that
               were really English. */
            $this->merchant->language = $language;
            $this->merchant->save();

            $this->setDarkLayout($this->merchant, $dark);

            $response = $this->actingAs($this->merchant->fresh())
                ->withSession(['LANGUAGE' => $language])
                ->get('/order-view/' . Crypt::encrypt($this->orderId));

            $this->assertSame(200, $response->getStatusCode(), sprintf(
                'premise: the order detail page answered %d on the %s leg, so this combination '
                . 'measures an error page rather than the screen.',
                $response->getStatusCode(), $leg));

            $html = (string) preg_replace(
                '/<script\b[^>]*>.*?<\/script>/is', '', (string) $response->getContent());

            app()->setLocale($language);

            // PREMISE PER LEG, both halves. A leg that fell back to the default direction or the
            // light layout would otherwise pass for a combination it never rendered.
            $this->assertStringContainsString($language === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html,
                "premise: the {$leg} leg did not render in that direction");

            if ($dark) {
                $this->assertStringContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg carries no dark scope, so the tokens the tiles read "
                    . 'resolve to their light values and this leg is the light one twice.');
            } else {
                $this->assertStringNotContainsString('data-ss-theme="dark"', $html,
                    "premise: the {$leg} leg carries the dark scope, so it is not the light leg.");
            }

            $this->assertStringContainsString('store-syria-ds.css', $html,
                "premise: the design system stylesheet is not linked on the {$leg} leg, so "
                . '`.ss-iconbadge` resolves to nothing and the tile has no tint at all.');

            foreach (['ss-iconbadge--info', 'ss-iconbadge--danger'] as $variant) {
                $this->assertStringContainsString($variant, $html, sprintf(
                    '%s: the %s tile is not on the rendered page. The source census asserts the '
                    . 'markup is written; this case is the one that asserts it is reached.',
                    $leg, $variant));
            }

            /* The decorative tile must stay hidden, measured on the RENDERED element rather than
               in the file -- a Blade that emits the class through a variable could satisfy the
               census and lose the attribute here. */
            $this->assertSame(2, preg_match_all(
                '~<div class="ss-iconbadge ss-iconbadge--(?:info|danger)" aria-hidden="true">~', $html),
                $leg . ': the two glyph tiles did not both render hidden from assistive technology.');

            /* AND THE DEFECT ITSELF, on the rendered byte stream: no paint attribute anywhere on
               the page carries `!important`, which voids it. */
            $this->assertSame(0, preg_match_all('~\b(?:fill|stroke)\s*=\s*"[^"]*!important[^"]*"~i', $html),
                $leg . ': a rendered SVG paint attribute carries `!important`, so that element '
                . 'paints nothing -- it inherits `fill: none` from its `<svg>` root rather than '
                . 'falling back to black.');
        }
    }

    private function setDarkLayout(User $principal, bool $dark): void
    {
        Setting::query()
            ->where('name', 'cust_darklayout')
            ->where('created_by', $principal->creatorId())
            ->delete();

        if ($dark) {
            Setting::forceCreate([
                'name' => 'cust_darklayout',
                'value' => 'on',
                'created_by' => $principal->creatorId(),
                'store_id' => $principal->current_store,
            ]);
        }

        // `Setting` is Cachable and `getAdminAllSetting()` additionally caches the operator row
        // under `admin_details`; a fixture written after a warm read is invisible otherwise.
        Cache::forget('admin_details');
        (new Setting)->flushCache();
    }
}
