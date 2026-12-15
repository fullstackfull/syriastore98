<?php

namespace Tests\Feature\Commerce;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use App\Support\Shipping\ShippingMethodKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-262` — THE MERCHANT'S SIDE: THE KIND IS RECORDED WHEN A METHOD IS CREATED, AND THE
 * CONFIGURATION FORM FOLLOWS THE KIND RATHER THAN THE NAME.
 * =================================================================================================
 *
 * `ShippingMethodKindIdentityTest` pins the storefront half — a DECLARED method is priced correctly
 * under any name. This file pins the two things that make that reachable through the product:
 *
 *   1. **The identity is written.** `ShippingZoneController::store()`/`update()` are the only
 *      merchant-facing writers of `shipping_methods`, and they record the kind when the posted value
 *      is one of `ShippingZone::modules()`'s own options. A value the merchant typed themselves
 *      records NO identity — on purpose. The system does not know what a merchant's own words mean,
 *      and guessing from the words is the defect, not a smaller version of it.
 *
 *   2. **The method stays configurable.** The method list's edit button used to be chosen by the
 *      same English-literal comparison, so a method named in Arabic got **no button at all**: the
 *      merchant could not set its cost while the storefront quoted it free and they absorbed the
 *      carrier's charge. Fixing only the pricing doors would have been a fix nobody could use.
 *
 * Nothing here moves a price. The identity is recorded for NEW methods only; no existing row is read
 * or written, and owner decision **I13** — what an unrecognised method costs — is untouched.
 */
final class ShippingMethodKindIsRecordedOnCreateTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The Arabic for "collect from the shop" — what a Syrian merchant would actually type. */
    private const ARABIC_PICKUP = 'استلام من المتجر';

    private User $merchant;

    private Store $store;

    private int $countryId;

    private int $stateId;

    protected function setUp(): void
    {
        parent::setUp();

        ShippingMethodKind::forget();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission($this->merchant, 'Create Shipping Zone');
        $this->grantPermission($this->merchant, 'Edit Shipping Zone');
        $this->merchant = User::find($this->merchant->id);

        /* `shipping_zones` carries real foreign keys to `countries` and `states`, neither seeded in
           this suite, so the fixture creates the rows it depends on. */
        $this->countryId = (int) DB::table('countries')->insertGetId(['name' => 'G262-' . uniqid()]);
        $this->stateId = (int) DB::table('states')->insertGetId([
            'name' => 'G262-ST-' . uniqid(),
            'country_id' => $this->countryId,
        ]);
    }

    /**
     * EVERY OPTION THE PLATFORM OFFERS IS RECORDED AS ITS OWN KIND.
     *
     * Driven through the real route in ONE request selecting all four, which is also what the form
     * does — the control is a `multiple` select.
     */
    public function test_creating_a_zone_records_the_kind_of_every_offered_method(): void
    {
        $offered = array_keys(ShippingZone::modules());

        $this->assertCount(4, $offered,
            'premise: the zone form still offers exactly the four options this case maps. A fifth '
            . 'option needs a kind of its own, and silently falling to UNKNOWN would ship it free.');

        $response = $this->actingAs($this->merchant)->post(route('shipping-zone.store'), [
            'zone_name' => 'G262 zone',
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => $offered,
        ]);

        $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');
        $this->assertNull(session('error'), sprintf(
            'premise: the zone was accepted. The refusal was %s, so nothing below was written.',
            var_export(session('error'), true)
        ));

        $rows = DB::table('shipping_methods')->where('store_id', $this->store->id)
            ->pluck(ShippingMethodKind::COLUMN, 'method_name')->all();

        $this->assertSame([
            'Delivery Syria' => ShippingMethodKind::DELIVERY_SYRIA,
            'Flat Rate' => ShippingMethodKind::FLAT_RATE,
            'Free shipping' => ShippingMethodKind::FREE_SHIPPING,
            'Local pickup' => ShippingMethodKind::LOCAL_PICKUP,
        ], $rows, 'each offered option must be stored with its own stable identity, so that the '
            . 'storefront never has to read the name again');
    }

    /**
     * A NAME THE MERCHANT TYPED RECORDS NO IDENTITY — and the method is still created.
     *
     * The direction that matters: the writer must not GUESS. Recording `local_pickup` because the
     * words look like a pickup would be the same inference GAP-262 is about, moved one layer down,
     * and it would change what a shopper is charged.
     */
    public function test_a_merchant_typed_name_records_no_identity_and_is_still_created(): void
    {
        $response = $this->actingAs($this->merchant)->post(route('shipping-zone.store'), [
            'zone_name' => 'G262 zone',
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => [self::ARABIC_PICKUP],
        ]);

        $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');
        $this->assertNull(session('error'), 'premise: the zone was accepted');

        $row = DB::table('shipping_methods')->where('store_id', $this->store->id)->first();

        $this->assertNotNull($row,
            'premise: the method really was created. The tags input accepts free text and the '
            . 'validator has no `in:` rule, deliberately — see ShippingZoneController::store().');
        $this->assertSame(self::ARABIC_PICKUP, (string) $row->method_name,
            'the merchant\'s own name is stored verbatim');
        $this->assertNull($row->{ShippingMethodKind::COLUMN},
            'the writer GUESSED a kind from the words the merchant typed. That is the inference '
            . 'GAP-262 is about and it would change what a shopper is charged.');
        $this->assertSame(ShippingMethodKind::UNKNOWN,
            ShippingMethodKind::of(ShippingMethod::find($row->id)),
            'and the resolver reports it as UNKNOWN rather than inferring from the name');
    }

    /**
     * THE CONFIGURATION BUTTON FOLLOWS THE KIND. **Red before the fix**: an Arabic-named method got
     * no button at all, whatever it was declared to be.
     *
     * The blade is rendered directly rather than through the DataTable's ajax endpoint because the
     * decision under test is this view's own, and the view is what the merchant is served. The
     * negative leg below proves the assertion can see a difference at all.
     */
    public function test_a_declared_method_keeps_its_configuration_button_under_an_arabic_name(): void
    {
        $method = $this->methodNamed(self::ARABIC_PICKUP, ShippingMethodKind::LOCAL_PICKUP);

        $html = view('shipping_method.action', ['shippingMethod' => $method])->render();

        $this->assertStringContainsString(
            route('local-shipping.edit', $method->id),
            $html,
            'GAP-262, the merchant side: a method DECLARED a local pickup must keep its cost form '
            . 'whatever it is called. With no button the merchant cannot set a cost at all, while '
            . 'the storefront quotes the method and they absorb the carrier\'s charge.'
        );
    }

    /** The flat-rate and free-shipping forms, same shape — each kind reaches its OWN form. */
    public function test_each_declared_kind_reaches_its_own_configuration_form_under_an_arabic_name(): void
    {
        $expected = [
            ShippingMethodKind::FLAT_RATE => 'shipping-method.edit',
            ShippingMethodKind::FREE_SHIPPING => 'free-shipping.edit',
            ShippingMethodKind::LOCAL_PICKUP => 'local-shipping.edit',
        ];

        foreach ($expected as $kind => $routeName) {
            $method = $this->methodNamed('طريقة ' . $kind, $kind);

            $html = view('shipping_method.action', ['shippingMethod' => $method])->render();

            $this->assertStringContainsString(route($routeName, $method->id), $html, sprintf(
                'a method declared %s must reach %s, not another kind\'s form', $kind, $routeName
            ));
        }
    }

    /**
     * THE NEGATIVE LEG, so the two cases above cannot pass by the view printing every button.
     *
     * An UNKNOWN kind still gets no button — exactly as today. There is no form for a kind the
     * application does not understand, and inventing one is a product decision rather than this
     * repair.
     */
    public function test_an_unknown_kind_still_gets_no_configuration_button(): void
    {
        $method = $this->methodNamed(self::ARABIC_PICKUP, null);

        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of($method),
            'premise: this row really is of an unknown kind');

        $html = view('shipping_method.action', ['shippingMethod' => $method])->render();

        $this->assertStringNotContainsString('data-ajax-popup', $html,
            'an undeclared method with a name the platform never wrote must still offer no form, '
            . 'which is what makes the positive cases above a measurement rather than a tautology');
    }

    /**
     * AND THE LEGACY ENGLISH NAMES STILL GET THEIR BUTTONS WITH NO IDENTITY DECLARED.
     *
     * Every row in production is in exactly this shape, so this is the no-regression half.
     */
    public function test_the_legacy_names_still_get_their_buttons_with_no_identity_declared(): void
    {
        $expected = [
            'Flat Rate' => 'shipping-method.edit',
            'Free shipping' => 'free-shipping.edit',
            'Local pickup' => 'local-shipping.edit',
        ];

        foreach ($expected as $name => $routeName) {
            $method = $this->methodNamed($name, null);

            $html = view('shipping_method.action', ['shippingMethod' => $method])->render();

            $this->assertStringContainsString(route($routeName, $method->id), $html, sprintf(
                'the legacy name %s lost its configuration button. Every row that already exists '
                . 'is in this shape, so this is a regression in the merchant screens.',
                var_export($name, true)
            ));
        }
    }

    /** A method on its own zone, named `$name`, declaring `$kind` (or nothing). */
    private function methodNamed(string $name, ?string $kind): ShippingMethod
    {
        $zone = ShippingZone::create([
            'zone_name' => 'G262-' . uniqid(),
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => $name,
            'store_id' => $this->store->id,
        ]);

        $method = ShippingMethod::create([
            'zone_id' => $zone->id,
            'method_name' => $name,
            'cost' => '25',
            'store_id' => $this->store->id,
        ]);

        /* Raw, then flush: `ShippingMethod` is `Cachable` and under `CACHE_STORE=array` a builder
           write leaves every Eloquent read serving the pre-write row (CLAUDE.md §1). */
        DB::table('shipping_methods')->where('id', $method->id)
            ->update([ShippingMethodKind::COLUMN => $kind]);
        (new ShippingMethod)->flushCache();

        return ShippingMethod::find($method->id);
    }
}
