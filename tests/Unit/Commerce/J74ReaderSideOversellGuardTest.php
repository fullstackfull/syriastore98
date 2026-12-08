<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\BackorderPolicy;
use Tests\TestCase;

/**
 * `J74` / `INV-004` — OVERSELLING MUST REQUIRE EXPLICIT PERMISSION, DECIDED AT THE **READER**.
 *
 * The owner's ruling of 2026-12-02, verbatim:
 *
 *   *"Authorize the reader-side inventory guard in development and test. Overselling must require
 *   explicit permission. Measure legacy NULL behaviour and prepare a safe migration or
 *   compatibility policy. Do not silently reinterpret existing production records."*
 *
 * The plan clause it serves, from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B: «منع البيع فوق المتاح افتراضياً» — *prevent selling above available by default* —
 * `INV-004`, read with its exception at :270 «الطلب المسبق الاختياري والصريح» (`INV-006`).
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE READER AND NOT THE WRITERS — the measurement that decided it, not a preference
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `BackorderPolicy::forCreate()`/`forUpdate()` already make every FIRST-PARTY write explicit, and
 * `BackorderChoiceIsExplicitTest` pins all eight of those sites. They cannot cover two further
 * writer families, because those families are in `packages/workdo/` and may not be edited:
 * `AuctionProductController` writes `stock_order_status` straight from the request at three sites
 * (**NULL** when the key is absent) and as `?: 0` at two more (**integer 0**) — on the very rows
 * `ProductStockService` decrements. A write-side policy can never reach them. One reader can.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE TWO AXES THIS FILE SEPARATES, because collapsing them is the defect the ruling's last
 * sentence is about
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * *"Do not silently reinterpret existing production records"* has a concrete trap in this schema,
 * and it is NOT the NULL rows — it is the **untracked** ones. `products.track_stock = 0` means the
 * merchant told the system not to count this product's units at all; `BackorderPolicy::UNTRACKED`
 * is the literal `''` those rows carry, and availability for them is decided by
 * `stock_status == 'out_of_stock'` (`Cart:142`, `Cart:176`, `Api\ApiController` ×6,
 * `StorefrontSeo::availabilityFor()`), never by `product_stock`. A guard that read `''` as *"nobody chose,
 * so refuse"* would start applying `WHERE product_stock >= ?` to a column those rows do not
 * maintain — **silently stopping every sale of every untracked product**, which is removing
 * shipped functionality rather than closing a gap.
 *
 * So the predicate has four answers and not two, and each is asserted on its own below:
 *
 *   explicit refusal     `not_allow`                      refuse  (unchanged)
 *   explicit permission  `notify_customer`, `allow`        permit  (unchanged)
 *   not counted at all   `track_stock = 0`                 permit  (unchanged — the compat clause)
 *   nobody chose         NULL, `0`, `''` on a tracked row  REFUSE  (**the change `J74` authorises**)
 *
 * `not_allow` is tested FIRST and wins over the untracked clause, so a legacy untracked row that
 * does carry the refusal word keeps refusing. Dropping that ordering would loosen a row that is
 * explicit today, which is the opposite of the ruling.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A VARIANT HAS NO `track_stock` COLUMN, AND THAT IS WHY THE CHECK IS NOT `== 0`
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `2024_01_01_104858_create_product_variants_table.php` declares `stock` and
 * `stock_order_status` and **no `track_stock`** — measured, and the reason this file drives a
 * variant-shaped row explicitly. An Eloquent model answers `null` for an absent attribute, so
 * `(int) ($variant->track_stock ?? null) === 0` would be TRUE for every variant in the platform and
 * the guard would permit an oversell on all of them while reading as though it refused. The
 * presence test (`is_numeric`) is what separates *"told not to count"* from *"this row has no such
 * column"*, and `test_a_variant_shaped_row_is_not_mistaken_for_an_untracked_product` is the case
 * that fails if it is ever relaxed.
 *
 * The Feature twin, `tests/Feature/Commerce/J74LegacyBackorderNullMeasurementTest`, drives the real
 * `ProductStockService` decrement and records the before/after figures the ruling asks for. This
 * file asserts the predicate with no database in the way.
 */
class J74ReaderSideOversellGuardTest extends TestCase
{
    /**
     * A row shaped like the column, without touching the database.
     *
     * `(object)` rather than a real `Product`: the predicate reads two attributes and nothing else,
     * and a `Cachable` Eloquent model would bring the stale-read hazard CLAUDE.md records into a
     * test about a pure function. The Feature twin drives the real models.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function row(array $attributes): object
    {
        return (object) $attributes;
    }

    // ══════════════════════════════════════════════════════════ THE CHANGE `J74` AUTHORISES

    public function test_a_row_nobody_chose_for_refuses_an_oversell(): void
    {
        foreach ([null, 0, '0', '', '   ', 'nope', 'Allow', 'ALLOW', 'not allow', []] as $stored) {
            $this->assertFalse(
                BackorderPolicy::permitsOversell($this->row([
                    'stock_order_status' => $stored,
                    'track_stock' => 1,
                ])),
                'a stock-TRACKED product whose stock_order_status is ' . var_export($stored, true)
                . ' permitted an oversell. INV-004 is "prevent selling above available BY DEFAULT", '
                . 'so a value nobody chose must refuse.'
            );
        }
    }

    /**
     * THE CASE-SENSITIVITY HALF IS ITS OWN ASSERTION, because the failure is invisible.
     *
     * `Allow` and `ALLOW` are in the set above deliberately: `BackorderPolicy::recognised()` compares
     * with `in_array(..., true)` against the three lower-case words, so a merchant (or a vendored
     * writer) storing a capitalised word has NOT given permission. Reading it as permission would
     * be a second vocabulary for the same column — the shape `payment_status` already has in this
     * schema, which `RefundIntegrityService` carries a constant list to contain.
     */
    public function test_permission_is_not_granted_by_a_differently_cased_word(): void
    {
        $this->assertFalse(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => 'Notify_Customer',
                'track_stock' => 1,
            ])),
            'a capitalised variant of a recognised word is not one of BackorderPolicy::CHOICES, so '
            . 'it is not explicit permission'
        );

        $this->assertTrue(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => ' notify_customer ',
                'track_stock' => 1,
            ])),
            'surrounding whitespace is trimmed, exactly as BackorderPolicy::recognised() already '
            . 'trims it on the write side, so the reader and the writer agree about one value'
        );
    }

    // ══════════════════════════════════════════════════════════ WHAT MUST NOT CHANGE

    public function test_an_explicit_permission_still_permits(): void
    {
        foreach ([BackorderPolicy::NOTIFY_CUSTOMER, BackorderPolicy::ALLOW] as $stored) {
            $this->assertTrue(
                BackorderPolicy::permitsOversell($this->row([
                    'stock_order_status' => $stored,
                    'track_stock' => 1,
                ])),
                'the merchant explicitly permitted a backorder with ' . $stored . ' and the guard '
                . 'refused it. INV-006 asks for the pre-order to be OPTIONAL as well as explicit, '
                . 'and ProductStockService\'s own docblock warns that tightening this away "would '
                . 'silently remove the backorder feature".'
            );
        }
    }

    public function test_an_explicit_refusal_still_refuses(): void
    {
        $this->assertFalse(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => BackorderPolicy::NOT_ALLOW,
                'track_stock' => 1,
            ])),
            'not_allow is the shipped create form\'s checked default and the one word the previous '
            . 'reader honoured; it must keep refusing'
        );
    }

    /**
     * THE COMPATIBILITY CLAUSE, and it is the whole of *"without silently removing functionality"*
     * for this change.
     */
    public function test_a_product_that_does_not_count_its_stock_is_not_newly_refused(): void
    {
        foreach ([0, '0'] as $trackStock) {
            $this->assertTrue(
                BackorderPolicy::permitsOversell($this->row([
                    'stock_order_status' => BackorderPolicy::UNTRACKED,
                    'track_stock' => $trackStock,
                ])),
                'an UNTRACKED product (track_stock ' . var_export($trackStock, true) . ') was '
                . 'refused. Its availability is decided by stock_status, not by product_stock, so '
                . 'applying the >= predicate to a column it does not maintain would stop every sale '
                . 'of every untracked product on the platform.'
            );
        }

        $this->assertTrue(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => null,
                'track_stock' => 0,
            ])),
            'and the clause is keyed on track_stock rather than on the empty-string literal, '
            . 'because a legacy untracked row can hold NULL just as easily as it can hold \'\''
        );
    }

    /**
     * An untracked row that DOES carry the refusal word keeps refusing.
     *
     * The ordering of the two clauses is the assertion: explicit refusal is read before the
     * untracked clause, so this change cannot loosen a row that is explicit today.
     */
    public function test_an_explicit_refusal_wins_over_the_untracked_clause(): void
    {
        $this->assertFalse(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => BackorderPolicy::NOT_ALLOW,
                'track_stock' => 0,
            ])),
            'an untracked row carrying not_allow was permitted an oversell, so the untracked clause '
            . 'is being read before the explicit refusal and the change LOOSENS a row that refuses '
            . 'today'
        );
    }

    // ══════════════════════════════════════════════════════════ THE SHAPE THAT WOULD BE INVISIBLE

    /**
     * A VARIANT IS NOT AN UNTRACKED PRODUCT, and nothing but this case says so.
     *
     * `product_variants` has no `track_stock` column, so a variant answers `null` for it. If the
     * untracked clause tested `(int) ($row->track_stock ?? null) === 0` it would be satisfied by
     * every variant in the platform: the guard would permit an oversell on all of them, the
     * `>= ?` predicate would never be attached, and nothing else in this file would notice.
     */
    public function test_a_variant_shaped_row_is_not_mistaken_for_an_untracked_product(): void
    {
        $this->assertFalse(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => null,
                'stock' => 3,
            ])),
            'a variant-shaped row — stock_order_status NULL and NO track_stock attribute at all — '
            . 'permitted an oversell. The untracked clause must require the column to be PRESENT, '
            . 'not merely to read as 0 when it is absent.'
        );

        $this->assertTrue(
            BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => BackorderPolicy::ALLOW,
                'stock' => 3,
            ])),
            'and a variant with explicit permission still permits, so the case above is measuring '
            . 'the absent column and not a blanket refusal'
        );
    }

    /**
     * A non-scalar `track_stock` is not a decision either.
     *
     * The same rule as `BackorderPolicy::recognised()`'s type guard, for the same reason: a loose
     * comparison is exactly how an unexpected type slips through, and `(int) []` is 0.
     */
    public function test_an_unreadable_track_stock_does_not_grant_permission(): void
    {
        foreach ([[], new \stdClass(), 'off', null, ''] as $trackStock) {
            $this->assertFalse(
                BackorderPolicy::permitsOversell($this->row([
                    'stock_order_status' => null,
                    'track_stock' => $trackStock,
                ])),
                'track_stock ' . (is_object($trackStock) ? 'stdClass' : var_export($trackStock, true))
                . ' was read as "this product does not count stock" and permitted an oversell'
            );
        }
    }

    /** A row with neither attribute refuses, which is the default-deny direction INV-004 asks for. */
    public function test_a_row_with_neither_attribute_refuses(): void
    {
        $this->assertFalse(
            BackorderPolicy::permitsOversell($this->row([])),
            'a row carrying neither column must refuse: "nobody chose" is not permission'
        );

        $this->assertFalse(
            BackorderPolicy::permitsOversell(null),
            'and a null model must refuse rather than raising, because the three callers reach this '
            . 'with whatever they were handed'
        );
    }

    // ══════════════════════════════════════════════════════════ THE VOCABULARY IS NOT RESTATED

    /**
     * The predicate's permissive set is derived from `CHOICES`, not from a second literal list.
     *
     * CLAUDE.md's rule about duplicated figures applies to vocabularies too: a second copy of
     * "which words permit" is a second thing to drift, and this one decides whether a shop can
     * oversell. Asserted by construction — every word in `CHOICES` except the refusal must permit.
     */
    public function test_the_permissive_set_is_exactly_the_choices_that_are_not_the_refusal(): void
    {
        $permitting = [];

        foreach (BackorderPolicy::CHOICES as $choice) {
            if (BackorderPolicy::permitsOversell($this->row([
                'stock_order_status' => $choice,
                'track_stock' => 1,
            ]))) {
                $permitting[] = $choice;
            }
        }

        $this->assertSame(
            array_values(array_diff(BackorderPolicy::CHOICES, [BackorderPolicy::NOT_ALLOW])),
            $permitting,
            'exactly the recognised choices that are not the refusal must permit an oversell, so a '
            . 'fourth word added to CHOICES cannot arrive without this case saying which side it '
            . 'falls on'
        );
    }
}
