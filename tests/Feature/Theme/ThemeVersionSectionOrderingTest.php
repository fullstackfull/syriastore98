<?php

namespace Tests\Feature\Theme;

use App\Models\Category;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\ThemeCustomize;
use App\Models\ThemeCustomizeOrder;
use App\Models\ThemeVersion;
use App\Models\User;
use App\Services\Theme\ThemeConfigurationService;
use App\Services\Theme\ThemePublishingService;
use App\Support\Theme\ThemeFieldCatalog;
use App\Support\Theme\ThemePayload;
use App\Support\Theme\ThemeSectionOrderSnapshot;
use App\Support\Theme\ThemeSettingValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-B-06` — A PUBLISHED THEME VERSION NOW REPRODUCES ITS SECTION ORDERING.
 * =================================================================================================
 *
 * WHAT WAS MISSING. `P03-B-06`'s own next action has two halves: *"make the three
 * `main_file.blade.php` templates consume `ThemeCustomizeOrder` **(and add ordering to the version
 * snapshot)**"*. The first shipped on 2026-11-26 and is proved by
 * `StorefrontSectionOrderRendersTest`. The second did not, and `P03-M3-01`'s own next action says
 * so in as many words: *"fold ordering into the snapshot if and when `P03-B-06` is closed."*
 *
 * MEASURED BEFORE THIS CHANGE: `ThemeCustomizeOrder`, `theme_customize_orders` and `sectionOrders`
 * appeared ZERO times anywhere under `app/Services/Theme/`. A theme version — the thing the product
 * calls a published snapshot, carries a `payload_hash` as immutability evidence, and offers a
 * ROLLBACK to — recorded `theme_customizes` and nothing else. So:
 *
 *     publish version 3  ->  reorder the home page  ->  roll back to version 3
 *     the settings came back; THE ORDER DID NOT.
 *
 * The shop then rendered a layout no version described. `test_a_rollback_restores_the_layout_a_
 * shopper_saw` is that sequence, driven end to end against the rendered page rather than against
 * the table, because the table is not what a merchant is promised.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SECURITY HALF, and it is the reason the capture reads the TABLE and not the request.
 *
 * `ThemeCustomizeController::updateOrder()` is the only writer that validates an ordering against
 * the theme: the page must be one the theme declares AND marks `is_order`, and every token must be
 * in *"what the theme declares in `orders`"* UNION *"the sections that really exist"*. If a
 * reserved ordering key posted into the SETTINGS bag were honoured, a merchant could write an
 * arbitrary ordering for an arbitrary page and publish it, around that validation entirely.
 * `test_a_reserved_key_posted_through_the_settings_form_is_not_honoured` drives exactly that
 * request.
 *
 * TENANCY. A publish can be driven by a merchant, by their staff, or by an operator who has named
 * a store, and the three resolve different tenants — so `theme_customize_orders` being in
 * `scoped_models` is not the control here; the explicit `store_id` predicate is.
 * `test_publishing_one_stores_version_never_writes_another_stores_ordering` drives two stores whose
 * rows differ, in both directions, because a one-directional case over a shared key is satisfied by
 * row order rather than by a predicate — a false reading this project has measured.
 */
class ThemeVersionSectionOrderingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * stylique's top-level blocks, in the order `themes/stylique/views/main_file.blade.php` renders
     * them, each with a string that appears ONLY inside that block. Taken from
     * `StorefrontSectionOrderRendersTest`, which is the file that measured them.
     */
    private const MARKERS = [
        'product' => 'SSMARK-PRODUCT',
        'category' => 'SSMARK-CATEGORY',
        'bestseller' => 'SSMARK-BESTSELLER',
        'testimonial' => 'SSMARK-TESTIMONIAL',
        'blog' => 'SSMARK-BLOG',
    ];

    private User $merchantA;

    private Store $storeA;

    private User $merchantB;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        [$this->merchantA, $this->storeA] = $this->makeTenant('vo-a');
        [$this->merchantB, $this->storeB] = $this->makeTenant('vo-b');
    }

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
            'language' => 'en',
        ]);

        $store = Store::create([
            'name' => 'Shop ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug . '-shop',
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        // `Manage Themes` is a LIVE permission in production (`Utility::addNewData()` grants it to
        // the global `admin` role on login); the fixture has to grant it or every service call
        // refuses at the gate and every assertion below would hold vacuously.
        $permission = Permission::firstOrCreate(
            ['name' => 'Manage Themes'],
            ['display_name' => 'Manage Themes']
        );
        $role = Role::forceCreate([
            'name' => 'vo-role-' . $slug,
            'display_name' => 'VO',
            'guard_name' => 'web',
            'created_by' => $merchant->creatorId(),
            'store_id' => $store->id,
        ]);
        $role->givePermission($permission);
        $merchant->addRole($role);
        $merchant->flushCache();

        $this->markSections($store);

        return [$merchant->fresh(), $store];
    }

    /** Unique titles for the sections stylique drives from a theme setting, plus the catalogue
     *  `collection` and `category` build their grids from. */
    private function markSections(Store $store): void
    {
        foreach ([
            'product_title' => 'SSMARK-PRODUCT',
            'category_title' => 'SSMARK-CATEGORY',
            'bestseller_title' => 'SSMARK-BESTSELLER',
            'testimonial_title' => 'SSMARK-TESTIMONIAL',
            'blog_title' => 'SSMARK-BLOG',
        ] as $name => $value) {
            ThemeCustomize::create([
                'store_id' => $store->id,
                'theme_id' => 'stylique',
                'name' => $name,
                'value' => $value,
            ]);
        }

        foreach (['Dresses', 'Shoes', 'Bags', 'Coats'] as $name) {
            Category::forceCreate([
                'name' => $name,
                'slug' => $store->id . '-' . strtolower($name),
                'status' => 1,
                'store_id' => $store->id,
            ]);
        }
    }

    private function configuration(): ThemeConfigurationService
    {
        return new ThemeConfigurationService();
    }

    private function publishing(): ThemePublishingService
    {
        return new ThemePublishingService();
    }

    /** Save an ordering through the REAL validated writer, as a merchant does. */
    private function saveOrderThroughTheForm(string $orders, ?User $merchant = null)
    {
        $merchant ??= $this->merchantA;

        return $this->actingAs($merchant)
            ->post('/theme-customize/stylique/order/update', [
                'page_slug' => 'home',
                'orders' => $orders,
            ]);
    }

    private function storedOrdering(Store $store): ?string
    {
        return ThemeCustomizeOrder::withoutGlobalScopes()
            ->where('store_id', $store->id)
            ->where('theme_id', 'stylique')
            ->where('page_slug', 'home')
            ->value('orders');
    }

    /** The blocks of MARKERS in the order their marker appears on the rendered home page. */
    private function orderingRowCount(Store $store): int
    {
        return ThemeCustomizeOrder::withoutGlobalScopes()
            ->where('store_id', $store->id)
            ->where('theme_id', 'stylique')
            ->where('page_slug', 'home')
            ->count();
    }

    /** The blocks of MARKERS in the order their marker appears on the rendered home page. */
    private function renderedOrder(Store $store): array
    {
        $response = $this->get('/' . $store->slug . '/home');
        $this->assertSame(200, $response->getStatusCode(),
            'the shop did not render, so nothing read from it is an order measurement');

        $html = $response->getContent();
        $positions = [];

        foreach (self::MARKERS as $block => $marker) {
            $at = strpos($html, $marker);
            $this->assertNotFalse($at,
                "stylique's `{$block}` section did not render at all (marker `{$marker}` absent), "
                . 'so an order assertion here would be about a subset of the page.');
            $this->assertSame(1, substr_count($html, $marker),
                "the marker for `{$block}` is not unique on the page.");
            $positions[$block] = $at;
        }

        asort($positions);

        return array_keys($positions);
    }

    /* ======================================================================= premises */

    /**
     * PREMISE. Without this, every assertion below could hold because the ordering feature does
     * nothing at all rather than because the snapshot carries it.
     */
    #[Test]
    public function the_reorder_form_really_stores_an_ordering_and_the_shop_really_renders_it(): void
    {
        $before = $this->renderedOrder($this->storeA);

        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $this->assertNotNull($this->storedOrdering($this->storeA),
            'the validated writer stored nothing, so this file is testing an inert feature');
        $this->assertNotSame($before, $this->renderedOrder($this->storeA),
            'a saved ordering must change what a shopper sees -- that is P03-B-06\'s first half, '
            . 'and the snapshot half below is meaningless without it');
    }

    /** The reserved prefix must not be able to shadow a real theme field. Both directions. */
    #[Test]
    public function the_reserved_prefix_is_not_a_field_any_theme_declares(): void
    {
        $themes = ThemeFieldCatalog::themes();
        $this->assertNotEmpty($themes, 'no themes are declared, so this census measures nothing');

        $fieldsSeen = 0;

        foreach ($themes as $theme) {
            foreach (array_keys(ThemeFieldCatalog::editableFields($theme)) as $name) {
                $fieldsSeen++;
                $this->assertStringStartsNotWith(ThemeSectionOrderSnapshot::KEY_PREFIX, (string) $name,
                    "theme '{$theme}' declares a field named like the reserved ordering prefix, so "
                    . 'a snapshot would silently overwrite that setting with an ordering string.');
            }
        }

        $this->assertGreaterThan(0, $fieldsSeen, 'no editable fields were read at all');

        // And the other direction: the validator refuses a reserved key, which is WHY the snapshot
        // has to keep the two halves apart rather than handing the whole payload to it.
        $validator = new ThemeSettingValidator();
        $validator->validate('stylique', [ThemeSectionOrderSnapshot::KEY_PREFIX . 'home' => 'a,b']);

        $this->assertArrayHasKey(ThemeSectionOrderSnapshot::KEY_PREFIX . 'home', $validator->errors(),
            'the validator accepts a reserved key, so the split in ThemeVersion::settings() would '
            . 'be unnecessary -- and this test would be asserting the wrong architecture');
    }

    /* ============================================================ the snapshot carries it */

    #[Test]
    public function a_baseline_snapshot_records_the_ordering_that_is_already_live(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $baseline = $this->configuration()
            ->ensureBaseline($this->storeA->id, 'stylique', $this->merchantA);

        $this->assertNotNull($baseline, 'the baseline was refused: ' . (string) $this->configuration()->refusal());
        $this->assertSame(
            ['home' => 'testimonial,bestseller,category,product,slider'],
            $baseline->sectionOrders(),
            'a baseline calls itself "configuration already live" and must therefore record the '
            . 'ordering the storefront is rendering, not only theme_customizes'
        );
        $this->assertTrue($baseline->hashIsIntact(),
            'the ordering must be inside the payload the hash vouches for, which is the whole '
            . 'reason it is not a second column');
    }

    #[Test]
    public function a_draft_records_the_ordering_and_still_round_trips_its_settings(): void
    {
        $this->saveOrderThroughTheForm('blog,testimonial,bestseller,category,product');

        $settings = [
            'footer_description' => 'Fresh produce — سوق دمشق',
            'footer_status' => '1',
        ];

        $draft = $this->configuration()
            ->saveDraft($this->storeA->id, 'stylique', $settings, 'with order', $this->merchantA);

        $this->assertNotNull($draft);
        $this->assertTrue($draft->hashIsIntact());
        $this->assertSame(['home' => 'blog,testimonial,bestseller,category,product'], $draft->sectionOrders());
        $this->assertSame(ThemePayload::canonicalise($settings), $draft->settings(),
            'the settings half must round trip byte-exactly; the ordering must not leak into it, '
            . 'or every publish would refuse it as a field the theme does not declare');
    }

    #[Test]
    public function revising_a_draft_does_not_silently_drop_the_ordering_it_recorded(): void
    {
        $this->saveOrderThroughTheForm('blog,testimonial,bestseller,category,product');

        $draft = $this->configuration()
            ->saveDraft($this->storeA->id, 'stylique', ['footer_status' => '1'], null, $this->merchantA);
        $this->assertNotNull($draft);

        $revised = $this->configuration()->updateDraft(
            $this->storeA->id, 'stylique', (int) $draft->id,
            ['footer_status' => '0'], 'revised', $this->merchantA
        );

        $this->assertNotNull($revised, 'the revision was refused: ' . (string) $this->configuration()->refusal());
        $this->assertSame(['home' => 'blog,testimonial,bestseller,category,product'], $revised->sectionOrders(),
            'updateDraft() re-encodes the payload from the posted settings, so without the capture '
            . 'it drops the ordering and the draft quietly stops describing the layout');
    }

    /* ============================================================ publish and rollback */

    /**
     * THE HEADLINE, driven against the RENDERED PAGE rather than the table: what a merchant is
     * promised is that rolling back restores the shop, not that a row reappears.
     */
    #[Test]
    public function a_rollback_restores_the_layout_a_shopper_saw(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');
        $published = $this->renderedOrder($this->storeA);

        $version = $this->configuration()
            ->ensureBaseline($this->storeA->id, 'stylique', $this->merchantA);
        $this->assertNotNull($version);

        // The merchant now reorders again, so the live layout differs from the published snapshot.
        $this->saveOrderThroughTheForm('product,category,bestseller,testimonial,blog');
        $drifted = $this->renderedOrder($this->storeA);
        $this->assertNotSame($published, $drifted, 'the premise: the layout really moved');

        $rolled = $this->publishing()
            ->rollback($this->storeA->id, 'stylique', (int) $version->id, $this->merchantA);

        $this->assertNotNull($rolled, 'the rollback was refused: ' . (string) $this->publishing()->refusal());
        $this->assertSame($published, $this->renderedOrder($this->storeA),
            'rolling back to a published version must restore the layout that version recorded. '
            . 'Before P03-B-06\'s snapshot half the settings came back and the ORDER did not, so '
            . 'the shop rendered a layout no version described.');
    }

    #[Test]
    public function publishing_a_version_writes_back_the_ordering_it_recorded(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $draft = $this->configuration()
            ->saveDraft($this->storeA->id, 'stylique', ['footer_status' => '1'], null, $this->merchantA);
        $this->assertNotNull($draft);

        // Drift the live ordering away from the draft's snapshot.
        $this->saveOrderThroughTheForm('product,category,bestseller,testimonial,blog');
        $this->assertSame('product,category,bestseller,testimonial,blog', $this->storedOrdering($this->storeA));

        $published = $this->publishing()
            ->publish($this->storeA->id, 'stylique', (int) $draft->id, $this->merchantA);

        $this->assertNotNull($published, 'the publish was refused: ' . (string) $this->publishing()->refusal());
        $this->assertSame('testimonial,bestseller,category,product,slider', $this->storedOrdering($this->storeA),
            'publishing a snapshot must put back the ordering that snapshot recorded');
    }

    /**
     * BACKWARD COMPATIBILITY. Every version already in the table was written without reserved keys.
     * Publishing one must behave exactly as it did and must not touch the ordering at all --
     * otherwise this change would blank the layout of every store with a pre-existing draft.
     */
    #[Test]
    public function a_version_written_before_this_change_publishes_without_touching_the_ordering(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $legacyPayload = ThemePayload::encode(['footer_status' => '1']);

        $legacy = ThemeVersion::create([
            'store_id' => $this->storeA->id,
            'theme_id' => 'stylique',
            'version_no' => 1,
            'status' => ThemeVersion::STATUS_DRAFT,
            'label' => 'written before P03-B-06',
            'payload' => $legacyPayload,
            'payload_hash' => hash('sha256', $legacyPayload),
            'created_by' => $this->merchantA->id,
        ]);

        $this->assertSame([], $legacy->sectionOrders(),
            'a payload with no reserved keys must read as no ordering, not as an empty ordering');
        $this->assertTrue($legacy->hashIsIntact(),
            'the hash of an existing row must still be intact -- widening the hash to a second '
            . 'column would have made every stored version unpublishable');

        $published = $this->publishing()
            ->publish($this->storeA->id, 'stylique', (int) $legacy->id, $this->merchantA);

        $this->assertNotNull($published, 'the publish was refused: ' . (string) $this->publishing()->refusal());
        $this->assertSame('testimonial,bestseller,category,product,slider', $this->storedOrdering($this->storeA),
            'a snapshot that records no ordering must leave the live ordering exactly as it is');
    }

    /* ============================================================ the security half */

    /**
     * THE PROPERTY THAT MATTERS: a posted ordering never reaches a snapshot.
     *
     * `ThemeCustomizeController::updateOrder()` is the only writer that validates an ordering
     * against the theme, so an ordering that arrived through the SETTINGS form would be one
     * written around that validation.
     *
     * TWO THINGS STAND IN ITS WAY AND THE FIRST DRAFT OF THIS FILE NAMED THE WRONG ONE. The
     * `withoutReservedKeys()` strip in `saveDraft()` was described as the control; deleting it left
     * this case GREEN, because `ThemeSettingValidator::validate()` already refuses any name the
     * theme does not declare and drops it. The validator is the control. The strip's real job is
     * the case below.
     */
    #[Test]
    public function a_reserved_key_posted_through_the_settings_form_never_reaches_the_snapshot(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $draft = $this->configuration()->saveDraft(
            $this->storeA->id,
            'stylique',
            [
                'footer_status' => '1',
                ThemeSectionOrderSnapshot::KEY_PREFIX . 'home' => 'blog,blog,blog',
                ThemeSectionOrderSnapshot::KEY_PREFIX . 'checkout' => 'anything',
            ],
            null,
            $this->merchantA
        );

        $this->assertNotNull($draft);
        $this->assertSame(['home' => 'testimonial,bestseller,category,product,slider'], $draft->sectionOrders(),
            'the posted ordering must be ignored and the TABLE\'s ordering captured instead');

        $this->assertArrayNotHasKey(ThemeSectionOrderSnapshot::KEY_PREFIX . 'checkout', $draft->settings(),
            'and it must not survive as a setting either');
    }

    /**
     * WHAT THE STRIP IS ACTUALLY FOR, and the case that kills the mutant deleting it.
     *
     * A caller that round-trips a version's own payload back through the editor -- which is what a
     * "revise this draft" screen does -- posts the reserved keys that payload carries. Without the
     * strip the validator refuses each of them and `rejected()` names them, so the merchant is told
     * their own saved ordering is *"not a field this theme declares"*: a spurious error on a
     * perfectly ordinary save. With the strip those keys are removed before validation and the
     * ordering is re-captured from the table, so the save is clean.
     *
     * This is the honest reason, replacing a claim that the strip was the security boundary.
     */
    #[Test]
    public function round_tripping_a_versions_own_payload_is_not_reported_as_a_rejected_field(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider');

        $service = $this->configuration();

        $first = $service->saveDraft(
            $this->storeA->id, 'stylique', ['footer_status' => '1'], null, $this->merchantA
        );
        $this->assertNotNull($first);
        $this->assertNotSame([], $first->sectionOrders(),
            'the premise: the first draft really recorded an ordering, so the round trip below '
            . 'really does post reserved keys');

        // Exactly what a revise screen hands back: the version's whole decoded payload.
        $service = $this->configuration();
        $second = $service->saveDraft(
            $this->storeA->id, 'stylique', $first->decodedPayload(), null, $this->merchantA
        );

        $this->assertNotNull($second);
        $this->assertSame([], $service->rejected(),
            'a round trip of a version\'s own payload reported rejected fields: '
            . implode(', ', array_keys($service->rejected())) . '. The reserved ordering keys must '
            . 'be stripped BEFORE validation, or the merchant is told their own saved ordering is '
            . 'not a field this theme declares.');
        $this->assertSame($first->sectionOrders(), $second->sectionOrders(),
            'and the ordering must survive the round trip');
    }

    /* ============================================================ tenancy */

    #[Test]
    public function publishing_one_stores_version_never_writes_another_stores_ordering(): void
    {
        $this->saveOrderThroughTheForm('testimonial,bestseller,category,product,slider', $this->merchantA);
        $this->saveOrderThroughTheForm('blog,testimonial,bestseller,category,product', $this->merchantB);

        $aVersion = $this->configuration()
            ->ensureBaseline($this->storeA->id, 'stylique', $this->merchantA);
        $bVersion = $this->configuration()
            ->ensureBaseline($this->storeB->id, 'stylique', $this->merchantB);

        $this->assertNotNull($aVersion);
        $this->assertNotNull($bVersion);

        // Drift BOTH, then roll each back, and assert each store got its OWN ordering. Driving one
        // direction over a shared key is satisfied by row order rather than by a predicate.
        $this->saveOrderThroughTheForm('product,category,bestseller,testimonial,blog', $this->merchantA);
        $this->saveOrderThroughTheForm('product,category,bestseller,testimonial,blog', $this->merchantB);

        $this->assertNotNull($this->publishing()
            ->rollback($this->storeA->id, 'stylique', (int) $aVersion->id, $this->merchantA));

        $this->assertSame(1, $this->orderingRowCount($this->storeA),
            'the restore INSERTED a second row for this store, page and theme instead of updating '
            . 'the one that exists. StoreScope admits the CALLER\'s tenant, so an updateOrCreate() '
            . 'run through the scope matches nothing when the publish is for a store the current '
            . 'session is not in -- an operator, staff, or a merchant publishing their second '
            . 'store. getThemeSetting()-style readers take the LAST row and updateOrCreate the '
            . 'FIRST, so a duplicate is a published ordering that does not paint.');
        $this->assertSame('testimonial,bestseller,category,product,slider', $this->storedOrdering($this->storeA));
        $this->assertSame('product,category,bestseller,testimonial,blog', $this->storedOrdering($this->storeB),
            'store A\'s rollback must not have touched store B\'s ordering row');

        $this->assertNotNull($this->publishing()
            ->rollback($this->storeB->id, 'stylique', (int) $bVersion->id, $this->merchantB));

        $this->assertSame('blog,testimonial,bestseller,category,product', $this->storedOrdering($this->storeB));
        $this->assertSame('testimonial,bestseller,category,product,slider', $this->storedOrdering($this->storeA),
            'and the mirror case, which is the one an insertion-order accident fails');
    }
}
