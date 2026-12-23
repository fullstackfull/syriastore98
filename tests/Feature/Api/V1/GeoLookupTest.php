<?php

namespace Tests\Feature\Api\V1;

use App\Models\City;
use App\Models\Country;
use App\Models\State;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream B, B01: api/v1 geo reference reads (GAP-V1-03).
 *
 * countries / states-by-country / cities-by-state are GLOBAL reference tables
 * (no store_id), so the rows are the same for every store; the only tenancy
 * concern is that an unknown slug still fails closed via v1.store. The reads must
 * filter by the parent id when given, and return the full list (not an error)
 * when it is absent.
 */
final class GeoLookupTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slug;
    private int $syria;
    private int $lebanon;
    private int $damascus;
    private int $aleppo;
    private int $beirut;

    protected function setUp(): void
    {
        parent::setUp();
        [, $store] = $this->makeTenant();
        $this->slug = $store->slug;

        $this->syria = (int) Country::create(['name' => 'Syria'])->id;
        $this->lebanon = (int) Country::create(['name' => 'Lebanon'])->id;

        $damGov = (int) State::create(['name' => 'Damascus Governorate', 'country_id' => $this->syria])->id;
        $aleGov = (int) State::create(['name' => 'Aleppo Governorate', 'country_id' => $this->syria])->id;
        $beirutGov = (int) State::create(['name' => 'Beirut Governorate', 'country_id' => $this->lebanon])->id;
        $this->damascus = $damGov;
        $this->aleppo = $aleGov;
        $this->beirut = $beirutGov;

        City::create(['name' => 'Damascus City', 'state_id' => $damGov, 'country_id' => $this->syria]);
        City::create(['name' => 'Douma', 'state_id' => $damGov, 'country_id' => $this->syria]);
        City::create(['name' => 'Aleppo City', 'state_id' => $aleGov, 'country_id' => $this->syria]);
        City::create(['name' => 'Beirut City', 'state_id' => $beirutGov, 'country_id' => $this->lebanon]);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slug . '/' . $path;
    }

    public function test_countries_returns_all_rows(): void
    {
        $r = $this->getJson($this->url('geo/countries'))->assertOk()->assertJsonPath('status', 1);
        $names = array_column($r->json('data.countries'), 'name');
        $this->assertContains('Syria', $names);
        $this->assertContains('Lebanon', $names);
    }

    public function test_states_filter_by_country_id(): void
    {
        $r = $this->getJson($this->url('geo/states?country_id=' . $this->syria))->assertOk()->assertJsonPath('status', 1);
        $names = array_column($r->json('data.states'), 'name');
        sort($names);
        $this->assertSame(['Aleppo Governorate', 'Damascus Governorate'], $names);
        $this->assertNotContains('Beirut Governorate', $names, 'Lebanese state leaked into a Syria-filtered list');
    }

    public function test_states_without_a_filter_return_the_full_list_not_an_error(): void
    {
        $r = $this->getJson($this->url('geo/states'))->assertOk()->assertJsonPath('status', 1);
        $this->assertCount(3, $r->json('data.states'));
    }

    public function test_cities_filter_by_state_id(): void
    {
        $r = $this->getJson($this->url('geo/cities?state_id=' . $this->damascus))->assertOk()->assertJsonPath('status', 1);
        $names = array_column($r->json('data.cities'), 'name');
        sort($names);
        $this->assertSame(['Damascus City', 'Douma'], $names);
        $this->assertNotContains('Aleppo City', $names);
        $this->assertNotContains('Beirut City', $names);
    }

    public function test_cities_for_a_state_with_no_cities_return_empty_not_an_error(): void
    {
        $empty = (int) State::create(['name' => 'Empty Governorate', 'country_id' => $this->syria])->id;
        $r = $this->getJson($this->url('geo/cities?state_id=' . $empty))->assertOk()->assertJsonPath('status', 1);
        $this->assertSame([], $r->json('data.cities'));
    }

    public function test_geo_reads_fail_closed_on_an_unknown_slug(): void
    {
        $this->getJson('/api/v1/no-such-slug/geo/countries')
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'store_not_found');
    }
}
