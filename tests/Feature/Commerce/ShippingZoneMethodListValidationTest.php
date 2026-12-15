<?php

namespace Tests\Feature\Commerce;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F076 — SAVING A SHIPPING ZONE WITH EVERY METHOD DESELECTED IS A 500.
 * =================================================================================================
 *
 * One of the four shipping/tax rows `GAP-144` left open after its two ownership halves were found
 * already closed. No test named `P4-F076` existed anywhere under `tests/` before this file.
 *
 * THE MECHANISM, read in `ShippingZoneController::update()` rather than inferred. That handler has
 * **no validator at all** — unlike its own `store()` sibling, which validates `shipping_method` as
 * `required` — and reaches `implode(',', $request->shipping_method)` directly. PHP 8's `implode()`
 * is typed `?array` for its second argument, so:
 *
 *   - every method deselected  → the key is absent → `null` → **TypeError** → HTTP 500;
 *   - the key posted as a scalar → `'Flat Rate'` → **TypeError** → HTTP 500.
 *
 * The merchant's own zone form is `Form::select('shipping_method[]', …, ['data-role' => 'tagsinput',
 * 'multiple'])` (`resources/views/shippingzone/create.blade.php`, named by `GAP-262`), and an HTML
 * multi-select posts **nothing at all** when the merchant clears it. So "deselect every method and
 * press Save" is a plain product action, not a crafted request.
 *
 * `store()` is covered here too, in both directions, because the two handlers disagreed: its
 * `required` rule refuses an absent key but **passes a scalar**, which is the same TypeError one
 * line later. A test that drove only the absent key would have called `store()` safe.
 *
 * WHY THE ASSERTION IS NOT `assertStatus(500)`-SHAPED. A merchant who clears the list must be told
 * so; the fix is a validation refusal, which on this controller is `redirect()->back()` carrying a
 * `session('error')`. So each case asserts **the reason** — the error key is populated — and not
 * merely a non-500, because a 302 from a missing row and a 302 from a validator are the same status
 * and opposite facts (`CLAUDE.md` §1). The premise half of each case asserts the zone's **stored**
 * row is untouched, read through `withoutGlobalScopes()` after `flushCache()`: `ShippingZone` and
 * `ShippingMethod` are both `Cachable`, and a plain Eloquent read in a test can serve the pre-write
 * row for the rest of the process.
 *
 * AND ONE CONTROL PER REFUSAL. A legitimate save is driven in the same file, so "the row did not
 * change" cannot pass because the fixture was unusable or the permission was missing — the failure
 * mode this project has paid for repeatedly.
 */
class ShippingZoneMethodListValidationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private ShippingZone $zone;

    private int $countryId;

    private int $stateId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->merchant = User::find($this->merchant->id);

        $this->grantPermission($this->merchant, 'Create Shipping Zone');
        $this->grantPermission($this->merchant, 'Edit Shipping Zone');
        $this->merchant = User::find($this->merchant->id);

        // `shipping_zones` carries real foreign keys to `countries` and `states`, and neither is
        // seeded in this suite, so the fixture creates the rows it depends on.
        $this->countryId = (int) \DB::table('countries')->insertGetId([
            'name' => 'Testland ' . uniqid(),
        ]);
        $this->stateId = (int) \DB::table('states')->insertGetId([
            'name' => 'Teststate ' . uniqid(),
            'country_id' => $this->countryId,
        ]);

        $this->zone = ShippingZone::create([
            'zone_name' => 'Original zone',
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => 'Flat Rate,Local pickup',
            'store_id' => $this->store->id,
        ]);
        (new ShippingZone)->flushCache();
    }

    /** The zone as the DATABASE holds it, with no scope and no cache in the way. */
    private function stored(): ShippingZone
    {
        (new ShippingZone)->flushCache();

        return ShippingZone::withoutGlobalScopes()->findOrFail($this->zone->id);
    }

    private function assertNotAServerError(\Illuminate\Testing\TestResponse $response, string $what): void
    {
        $this->assertNotSame(500, $response->getStatusCode(),
            "{$what}: the handler raised a 500 instead of answering the merchant");
        $this->assertNotSame(405, $response->getStatusCode(),
            "{$what}: the router rejected the verb, so the handler never ran and every assertion "
            . 'after this is vacuous');
        $this->assertNotSame(404, $response->getStatusCode(),
            "{$what}: no route matched, so nothing under test executed");
    }

    // ---------------------------------------------------------------------------------------
    //  update() — the handler with no validator
    // ---------------------------------------------------------------------------------------

    public function test_clearing_every_method_on_an_existing_zone_is_refused_and_not_a_server_error(): void
    {
        $response = $this->actingAs($this->merchant)
            ->put(route('shipping-zone.update', $this->zone->id), [
                'zone_name' => 'Renamed zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
                // `shipping_method` deliberately absent: an emptied multi-select posts no key.
            ]);

        $this->assertNotAServerError($response, 'update with every method deselected');

        $this->assertNotNull(session('error'),
            'the merchant was given no reason: clearing the method list must answer with a '
            . 'validation error, not a blank redirect');
    }

    /**
     * THE PREMISE HALF OF THIS CASE IS LOAD-BEARING AND WAS ADDED BY A SURVIVING MUTANT.
     *
     * Without it the case asserted only "the zone is unchanged" — which is **also** what the
     * TypeError produces, because the 500 fires before `save()`. A mutant that ran the validator
     * and threw its refusal away therefore passed: the two readings, "refused cleanly" and
     * "crashed before writing", could not disagree on the row alone. Asserting the refusal's own
     * reason beside it separates them, and the mutant is now caught.
     */
    public function test_clearing_every_method_leaves_the_stored_zone_untouched(): void
    {
        $response = $this->actingAs($this->merchant)
            ->put(route('shipping-zone.update', $this->zone->id), [
                'zone_name' => 'Renamed zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
            ]);

        $this->assertNotAServerError($response, 'update with every method deselected');
        $this->assertNotNull(session('error'),
            'the zone is unchanged, but so it would be after a 500: without the refusal\'s own '
            . 'reason this case cannot tell a validator from a crash');

        $stored = $this->stored();

        $this->assertSame('Original zone', (string) $stored->zone_name,
            'the refused save still renamed the zone, so the write is partial');
        $this->assertSame('Flat Rate,Local pickup', (string) $stored->shipping_method,
            "the refused save still rewrote the zone's method list");
    }

    public function test_a_scalar_method_on_an_existing_zone_is_refused_and_not_a_server_error(): void
    {
        $response = $this->actingAs($this->merchant)
            ->put(route('shipping-zone.update', $this->zone->id), [
                'zone_name' => 'Renamed zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
                'shipping_method' => 'Flat Rate',   // a string, not the form's array
            ]);

        $this->assertNotAServerError($response, 'update with a scalar shipping_method');
        $this->assertNotNull(session('error'),
            'a scalar method list reached implode() and must be refused with a reason');
    }

    // ---------------------------------------------------------------------------------------
    //  store() — `required` passes a scalar, which is the same TypeError
    // ---------------------------------------------------------------------------------------

    public function test_a_scalar_method_on_a_new_zone_is_refused_and_not_a_server_error(): void
    {
        $response = $this->actingAs($this->merchant)
            ->post(route('shipping-zone.store'), [
                'zone_name' => 'Scalar zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
                'shipping_method' => 'Flat Rate',   // satisfies `required`, breaks implode()
            ]);

        $this->assertNotAServerError($response, 'store with a scalar shipping_method');
        $this->assertNotNull(session('error'),
            'a scalar method list reached implode() on the create path and must be refused');

        (new ShippingZone)->flushCache();
        $this->assertSame(0, ShippingZone::withoutGlobalScopes()
            ->where('zone_name', 'Scalar zone')->count(),
            'the refused create still wrote a zone row');
    }

    public function test_an_absent_method_on_a_new_zone_is_refused_and_not_a_server_error(): void
    {
        $response = $this->actingAs($this->merchant)
            ->post(route('shipping-zone.store'), [
                'zone_name' => 'Empty zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
            ]);

        $this->assertNotAServerError($response, 'store with no shipping_method');
        $this->assertNotNull(session('error'));

        (new ShippingZone)->flushCache();
        $this->assertSame(0, ShippingZone::withoutGlobalScopes()
            ->where('zone_name', 'Empty zone')->count());
    }

    // ---------------------------------------------------------------------------------------
    //  THE CONTROLS — without these, every refusal above is also what a dead fixture produces
    // ---------------------------------------------------------------------------------------

    public function test_a_legitimate_update_still_rewrites_the_zone_and_its_methods(): void
    {
        $response = $this->actingAs($this->merchant)
            ->put(route('shipping-zone.update', $this->zone->id), [
                'zone_name' => 'Renamed zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
                'shipping_method' => ['Flat Rate'],
            ]);

        $this->assertNotAServerError($response, 'legitimate update');
        $this->assertNull(session('error'),
            'the control save was refused, so every refusal assertion in this file could be '
            . 'measuring the fixture rather than the validator: ' . (string) session('error'));

        $stored = $this->stored();
        $this->assertSame('Renamed zone', (string) $stored->zone_name);
        $this->assertSame('Flat Rate', (string) $stored->shipping_method);

        (new ShippingMethod)->flushCache();
        $this->assertSame(1, ShippingMethod::withoutGlobalScopes()
            ->where('zone_id', $this->zone->id)->count(),
            'the control save did not rebuild the zone\'s method rows, so the handler was not '
            . 'reached for the reason this file assumes');
    }

    public function test_a_legitimate_create_still_writes_a_zone(): void
    {
        $response = $this->actingAs($this->merchant)
            ->post(route('shipping-zone.store'), [
                'zone_name' => 'Fresh zone',
                'country_id' => $this->countryId,
                'state_id' => $this->stateId,
                'shipping_method' => ['Flat Rate', 'Local pickup'],
            ]);

        $this->assertNotAServerError($response, 'legitimate create');
        $this->assertNull(session('error'),
            'the control create was refused: ' . (string) session('error'));

        (new ShippingZone)->flushCache();
        $this->assertSame(1, ShippingZone::withoutGlobalScopes()
            ->where('zone_name', 'Fresh zone')->count());
    }
}
