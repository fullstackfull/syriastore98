<?php

namespace Tests\Contract;

use App\Models\Store;
use App\Models\User;
use App\Support\Api\DashboardFigureNotes;
use App\Support\Metrics\MetricCaveat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-007`(f) — THE DASHBOARD'S NEW `figure_notes` KEY IS ADDITIVE, AND THE FIGURES STAY SCALAR.
 * =================================================================================================
 *
 * Clause (f) measured `POST api/admin/dashboard` as returning its figures *"as bare values with no
 * caveat field, no period label and no omission field"*. The additive key is the remedy, and the
 * coordinator's ruling of 2026-12-06 made the safety argument explicit: it is additive and therefore
 * not a public-API escalation, on three measurements — and **this file exists because the third of
 * them is also the reason nothing else can hold the shape**.
 *
 *   1. `DashboardData.fromJson` in `StoreSyria_app98` reads named keys only, so an unknown key is
 *      inert in every installed build.
 *   2. `Api\DashboardController::customerLedgerPayload()` already ships a nested object with
 *      `period` and three `*_note` strings from this same controller, so the shape is a precedent
 *      generalised rather than a convention invented.
 *   3. `ShippedClientResponseKeysContractTest::test_every_response_key_the_shipped_client_reads_is_still_sent`
 *      compares with `array_diff($published, $present)` — a SUBSET check. That is exactly why an
 *      additive key passes it, and exactly why it **cannot see whether this key is still right**.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLAIM IT PROVES IS THE ONE THAT WOULD MAKE THIS AN ESCALATION IF IT FAILED
 * -------------------------------------------------------------------------------------------------
 *
 * Not *"the new key is present"* — that is the cheap half. **The figures beside it are still
 * SCALARS**, which is the boundary the whole ruling rests on. Measured in the shipped client:
 * `lib/core/model/dashboard_model.dart` declares `int? products;`, `int? sales;`, `int? order;` and
 * assigns each with a bare `sales = json['sales'];` out of a `dynamic`. An object where an `int?` is
 * declared is a Dart `TypeError` at parse time and the merchant's dashboard stops rendering — and
 * the app cannot be redeployed alongside this server, so it is a shipped-app crash rather than a
 * degradation.
 *
 * So `test_the_figures_beside_the_notes_are_still_scalars` is the real contract case here, and it
 * would fail the day somebody folds the notes into the figures they describe. The docblock on
 * `DashboardFigureNotes` says so in prose; this says it in an assertion.
 *
 * AND THE KEY SET IS COMPARED AS A WHOLE, minus the one declared addition — CLAUDE.md's
 * enumerate-the-safe-set rule, which `Inv008ShipmentsAreAdditiveForOldClientsContractTest` applies
 * the same way for the same reason: a field list is always short by the one nobody thought of, so an
 * UNDECLARED new key must fail rather than pass unnoticed.
 */
class DashboardFigureNotesContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * Every key the dashboard payload held before this change, for a fully permissioned merchant.
     *
     * Written out as literals rather than derived from the handler, which is the point: deriving
     * them would make this case agree with whatever the handler does, and what it has to catch is
     * the handler gaining a key nobody announced.
     */
    private const KEYS_BEFORE = [
        'permissions', 'user_type', 'user', 'store', 'qr-code',
        'products', 'sales', 'order', 'product', 'recent_order', 'coupons',
        'orderchart', 'visitorchart',
    ];

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant(['password' => bcrypt('password')]);
        $store = $this->makeStore($merchant, ['default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    private function dashboardFor(User $user): array
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $user->createToken('auth_token')->plainTextToken)
            ->postJson('/api/admin/dashboard');

        $this->assertSame(200, $response->getStatusCode(),
            'premise: the dashboard must have answered. The absence of a field in a 500 proves '
            . 'nothing about the contract. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $body = $response->json();

        $this->assertArrayHasKey('data', $body, 'premise: no data envelope');

        return $body['data'];
    }

    /** A merchant who may read every gated figure, so the payload is the full one. */
    private function fullyPermissionedMerchant(): User
    {
        [$merchant] = $this->merchantWithStore();

        foreach (['Manage Products', 'Manage Order', 'Manage Coupon', 'Manage Store Analytics'] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        return User::find($merchant->id);
    }

    public function test_the_payload_gains_exactly_one_key_and_loses_none(): void
    {
        $data = $this->dashboardFor($this->fullyPermissionedMerchant());

        foreach (self::KEYS_BEFORE as $key) {
            $this->assertArrayHasKey($key, $data,
                "`{$key}` is no longer sent by api/admin/dashboard, and the shipped Flutter app "
                . 'reads it. THE FIX IS NOT TO REMOVE IT FROM THIS LIST: dropping a published key '
                . 'is a public API compatibility change and therefore an owner escalation '
                . '(CLAUDE.md section 2), and the client cannot be redeployed alongside the server.');
        }

        $added = array_values(array_diff(array_keys($data), self::KEYS_BEFORE));

        $this->assertSame([DashboardFigureNotes::KEY], $added, sprintf(
            "api/admin/dashboard gained %s beyond the one key this change declares.\n\n"
            . 'An undeclared new key is what a cross-repository contract case exists to catch: it '
            . 'is harmless if it is a sibling scalar and a shipped-app crash if it reshapes a '
            . 'figure, and only a human reading the Dart model can tell which. Declare it here and '
            . 'say which.',
            json_encode($added)
        ));
    }

    /**
     * THE BOUNDARY THE WHOLE RULING RESTS ON. See the class docblock for the measured Dart types.
     */
    public function test_the_figures_beside_the_notes_are_still_scalars(): void
    {
        $data = $this->dashboardFor($this->fullyPermissionedMerchant());

        foreach (['products', 'sales', 'order'] as $figure) {
            $this->assertIsInt($data[$figure], sprintf(
                '`%s` is no longer an integer but a %s. The shipped Flutter admin app declares it '
                . '`int? %s;` and assigns it with a bare `json[\'%s\']` out of a `dynamic` with no '
                . 'type check, so this is a Dart TypeError at parse time and the merchant dashboard '
                . 'stops rendering. ANA-007(f) is served by a SIBLING key, never by wrapping a '
                . 'figure.',
                $figure,
                get_debug_type($data[$figure]),
                $figure,
                $figure
            ));
        }

        foreach (['orderchart', 'visitorchart'] as $chart) {
            $this->assertIsArray($data[$chart], "`{$chart}` is no longer a list.");

            foreach ($data[$chart] as $row) {
                $this->assertIsArray($row, "a `{$chart}` row is no longer a map.");
                $this->assertArrayHasKey('date', $row, "a `{$chart}` row lost its `date`.");
            }
        }
    }

    public function test_the_notes_describe_every_served_figure_with_all_four_fields(): void
    {
        $data = $this->dashboardFor($this->fullyPermissionedMerchant());
        $notes = $data[DashboardFigureNotes::KEY];

        $this->assertSame(DashboardFigureNotes::DESCRIBED, array_keys($notes),
            'the notes do not describe exactly the figures this endpoint serves to a fully '
            . 'permissioned merchant, in the declared order.');

        foreach ($notes as $key => $note) {
            foreach (['period', 'basis', 'caveats', 'authoritative'] as $field) {
                $this->assertArrayHasKey($field, $note,
                    "the note for `{$key}` has no `{$field}`. All four are always present: an "
                    . 'absent `caveats` and "no caveats" are the same bytes to a client and '
                    . 'opposite facts to a merchant.');
            }

            $this->assertIsString($note['period']);
            $this->assertIsString($note['basis']);
            $this->assertIsArray($note['caveats']);
            $this->assertIsBool($note['authoritative']);

            $this->assertNotSame('', trim($note['period']),
                "the note for `{$key}` names no period, which is the field clause (f) asked for "
                . 'first: a count with no window is a number a merchant cannot reconcile.');
            $this->assertNotSame('', trim($note['basis']),
                "the note for `{$key}` carries no basis sentence.");
        }
    }

    /**
     * A FIGURE THE CALLER MAY NOT READ GETS NO NOTE, which is a disclosure question and not tidiness.
     *
     * The handler gates `products`, `sales` and `order` behind `Manage Products` and
     * `Manage Order`/`Show Order`; `AdminApiPermissionExposureTest` is where that gating itself is
     * asserted. A note for a withheld figure would tell a refused principal which figures exist.
     */
    public function test_a_withheld_figure_gets_no_note(): void
    {
        [$staff] = $this->merchantWithStore();
        $this->grantPermission($staff, 'Manage Order');

        $data = $this->dashboardFor(User::find($staff->id));

        $this->assertArrayHasKey('order', $data, 'premise: the permitted figure was served.');
        $this->assertArrayNotHasKey('products', $data,
            'premise: the gating this case depends on is still in place.');

        $notes = $data[DashboardFigureNotes::KEY];

        $this->assertArrayHasKey('order', $notes, 'a served figure was not described.');
        $this->assertArrayNotHasKey('products', $notes,
            'a figure this principal was refused is described in the notes, which publishes which '
            . 'figures exist to somebody who may not read them.');
    }

    /**
     * NO NEW 401 AND NO NEW REFUSAL SHAPE — the standing constraint, asserted rather than assumed.
     *
     * The shipped app force-logs-out on ANY 401, so a new one on a path a client calls is a
     * user-visible regression. This change touches only the success payload, and this case is what
     * says so: an anonymous call answers exactly what it answered before.
     */
    public function test_an_anonymous_call_is_refused_exactly_as_before(): void
    {
        $response = $this->postJson('/api/admin/dashboard');

        $this->assertNotSame(200, $response->getStatusCode(),
            'the dashboard answered an anonymous caller.');
        $this->assertArrayNotHasKey(DashboardFigureNotes::KEY, (array) $response->json('data'),
            'a refusal now carries the figure notes, which is a new refusal shape.');
    }

    /**
     * THE `caveats` AND `authoritative` FIELDS IN THE STATES THE PAYLOAD DOES NOT CURRENTLY PRODUCE.
     *
     * Every figure on this endpoint carries `caveats: []` today, and `DashboardFigureNotes::describe()`
     * records at length why that is a measured statement rather than an unfinished one: all five are
     * counts with no money, no currency and no cost basis, so not one of `MetricCaveat`'s sentences
     * is true of them. Attaching one anyway to make the field look exercised would be the `ANA-007`
     * defect one layer in — a caveat beside a figure it is not true of.
     *
     * So the SHAPE is driven instead of the absence. Without this, the first real caveat to arrive
     * on this payload would be the first time these two fields had ever carried a value, which is
     * the one-sided-fixture failure: green about a branch by construction.
     */
    public function test_a_qualifying_caveat_is_a_sentence_and_a_blocking_one_withdraws_authority(): void
    {
        $qualifying = DashboardFigureNotes::describe('all time', 'a basis', [MetricCaveat::MIXED_CURRENCY]);

        $this->assertSame([MetricCaveat::message(MetricCaveat::MIXED_CURRENCY)], $qualifying['caveats'],
            'the caveat reached the client as something other than its sentence. A client showing '
            . 'a merchant a raw `mixed_currency` is showing them an identifier.');
        $this->assertTrue($qualifying['authoritative'],
            'a QUALIFYING caveat withdrew authority. It means "this number is right, and here is '
            . 'what it does not include".');

        $blocking = DashboardFigureNotes::describe('all time', 'a basis', [MetricCaveat::COUPON_REDEMPTION_UNRELIABLE]);

        $this->assertFalse($blocking['authoritative'],
            'a BLOCKING caveat left the figure marked authoritative.');
        $this->assertNotSame([], $blocking['caveats'],
            'a blocking caveat withdrew authority and said nothing about why.');

        $unknown = DashboardFigureNotes::describe('all time', 'a basis', ['a_caveat_that_was_never_written']);

        $this->assertSame([], $unknown['caveats'],
            'an unknown key reached the client. There is no sentence for it, so printing the key '
            . 'would show a merchant an identifier.');
        $this->assertTrue($unknown['authoritative'],
            'an unknown key withdrew authority, which would let a typo blank a figure.');
    }
}
