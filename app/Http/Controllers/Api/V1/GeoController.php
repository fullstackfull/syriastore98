<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\City;
use App\Models\Country;
use App\Models\State;
use Illuminate\Http\Request;

/**
 * api/v1 geo reference reads — countries, states-by-country, cities-by-state.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream B, B01.
 * Closes GAP-V1-03 (address-form picker / id→name resolution).
 *
 * TENANCY: countries/states/cities are GLOBAL reference tables (no store_id
 * column; not in config/tenancy.php scoped_models), so there is no store
 * predicate on the ROWS — the data is identical for every store. These routes
 * still sit inside the v1.store group so an unknown slug fails closed with the
 * same store_not_found envelope as the sibling public catalogue reads; the store
 * is resolved (store()) but intentionally not used to filter global lookups.
 *
 * READ-ONLY and ADDITIVE: no financial, order, cart or product-identity change.
 */
class GeoController extends V1Controller
{
    public function countries(Request $request)
    {
        // Resolve the store so an unknown slug 404s via v1.store, consistently.
        $this->store($request);

        $rows = Country::orderBy('name')->get(['id', 'name']);

        return $this->success([
            'countries' => $rows->map(fn ($c) => [
                'id'   => (int) $c->id,
                'name' => $c->name,
            ])->all(),
        ], __('Countries loaded.'));
    }

    public function states(Request $request)
    {
        $this->store($request);

        $query = State::query();
        // No parent id → return the full list; an absent filter is not an error.
        if ($request->filled('country_id')) {
            $query->where('country_id', (int) $request->country_id);
        }

        $rows = $query->orderBy('name')->get(['id', 'name', 'country_id']);

        return $this->success([
            'states' => $rows->map(fn ($s) => [
                'id'         => (int) $s->id,
                'name'       => $s->name,
                'country_id' => $s->country_id !== null ? (int) $s->country_id : null,
            ])->all(),
        ], __('States loaded.'));
    }

    public function cities(Request $request)
    {
        $this->store($request);

        $query = City::query();
        if ($request->filled('state_id')) {
            $query->where('state_id', (int) $request->state_id);
        }

        $rows = $query->orderBy('name')->get(['id', 'name', 'state_id', 'country_id']);

        return $this->success([
            'cities' => $rows->map(fn ($c) => [
                'id'         => (int) $c->id,
                'name'       => $c->name,
                'state_id'   => $c->state_id !== null ? (int) $c->state_id : null,
                'country_id' => $c->country_id !== null ? (int) $c->country_id : null,
            ])->all(),
        ], __('Cities loaded.'));
    }
}
