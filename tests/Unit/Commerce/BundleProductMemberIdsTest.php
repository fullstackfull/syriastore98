<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\BundleProductMemberIds;
use PHPUnit\Framework\TestCase;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`) — THE TWO EDGES OF DECODING A HISTORICAL `bundle_products` ROW.
 * ================================================================================================
 *
 * `App\Support\Commerce\BundleProductMemberIds` is shared by the two host readers of that column —
 * the PUBLIC storefront slider (`App\View\Composers\BundleProductStorefrontScope`) and the
 * MERCHANT's own list (`App\DataTables\TenantScopedBundleProductData`) — and it exists as one class
 * precisely because it has two edges that were each got wrong once, and a second copy is how one of
 * them comes back.
 *
 * It is a Unit test and not a Feature one on purpose: **the Feature suite does not run when the
 * Unit suite is red** (CLAUDE.md §3), and this is the layer where a wrong answer is silent — both
 * edges fail in the direction that drops a legitimate member rather than the direction that leaks,
 * so neither would ever surface as a security defect. It would surface as a merchant's bundle
 * quietly losing a product.
 *
 * NOTHING HERE IS A TENANT CONTROL and nothing here is asserted as one: every id this class returns
 * is still put to a query carrying an explicit `store_id` in both callers. This file asks only
 * "what is an id".
 */
final class BundleProductMemberIdsTest extends TestCase
{
    /**
     * A ZERO-PADDED ID IS A REAL ID. The first draft of the storefront decoder used
     * `(string) (int) $value === $value`, which drops `"07"`; `filter_var(…, FILTER_VALIDATE_INT)`
     * — which `App\Support\Commerce\ProductBundle::identifier()` uses correctly for a definition
     * the HOST writes — also rejects it. The module stores whatever the form posted.
     */
    public function test_a_zero_padded_id_resolves(): void
    {
        $this->assertSame([7], BundleProductMemberIds::fromStored('["07"]'));
        $this->assertSame([7], BundleProductMemberIds::fromStored('["007"]'));
    }

    /** STRINGS, because `json_encode($request->bundle_products)` over a form's `[]` field yields them. */
    public function test_string_ids_resolve_and_keep_their_stored_order(): void
    {
        $this->assertSame([9, 3, 5], BundleProductMemberIds::fromStored('["9","3","5"]'));
    }

    public function test_integer_ids_resolve(): void
    {
        $this->assertSame([9, 3], BundleProductMemberIds::fromStored('[9,3]'));
    }

    /**
     * A VALUE THAT IS NOT A WHOLE POSITIVE NUMBER IS DROPPED, NEVER COERCED.
     *
     * `(int) 'all'` is 0 and `(int) '7abc'` is 7, and neither is an id anybody stored — MySQL would
     * coerce `'7abc'` to row 7 in a `WHERE id = ?` comparison, so the coercion has to be refused
     * here rather than relied on not to happen.
     */
    public function test_a_value_that_is_not_a_whole_positive_number_is_dropped(): void
    {
        $this->assertSame([], BundleProductMemberIds::fromStored('["all"]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('["7abc"]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('["7.9"]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[7.9]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('["-7"]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[-7]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[0]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('["0"]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[true]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[null]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[{"a":1}]'));
        $this->assertSame([], BundleProductMemberIds::fromStored('[[5]]'));
    }

    /** A junk entry does not take its neighbours with it. */
    public function test_the_valid_ids_in_a_mixed_list_survive(): void
    {
        $this->assertSame([5, 11], BundleProductMemberIds::fromStored('["5","all",null,{"a":1},"11",true]'));
    }

    /**
     * EVERY STATE THE NULLABLE `string` COLUMN REACHES ANSWERS `[]`, AND NONE OF THEM THROWS.
     *
     * The merchant caller renders a list and the storefront caller renders a public product page, so
     * a throw here is a 500 a malformed historical row should not be able to cause. Four of these
     * are what the vendored `foreach (json_decode(…))` crashed on.
     */
    public function test_every_malformed_state_answers_empty_and_does_not_throw(): void
    {
        foreach ([null, '', '   ', 'not json', '"7"', '7', 'null', 'true', '[]', '{}'] as $stored) {
            $this->assertSame([], BundleProductMemberIds::fromStored($stored),
                'a stored member list of ' . var_export($stored, true) . ' produced ids');
        }
    }

    /**
     * AND NOT ONE OF THEM RAISES A PHP WARNING, WHICH IS WHAT MAKES THE SHAPE GUARD LOAD-BEARING.
     *
     * **MEASURED, AND IT IS WHY THIS CASE EXISTS.** Mutating the `is_array($decoded)` guard away
     * leaves `foreach ($decoded as ...)` over a non-iterable. That is a PHP **warning**, not an
     * error: the loop body does not run, the function still answers `[]`, and every assertion in
     * the case above still passes — the mutant SURVIVED the whole of this file.
     *
     * In production it is a 500. `Illuminate\Foundation\Bootstrap\HandleExceptions::handleError()`
     * turns any raised PHP warning into an `ErrorException`, so that `foreach` takes down the
     * merchant's bundle list and the public product page that call this. PHPUnit does not fail on
     * a warning by default — `failOnWarning` is not set in `phpunit.xml` — so the production
     * handler's behaviour is installed here for the duration of the calls rather than assumed.
     *
     * The Feature tests see the same thing through a real request; this is the half that runs in
     * the suite CI blocks on.
     */
    public function test_no_malformed_state_raises_a_php_error_which_the_framework_promotes_to_a_500(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            foreach ([null, '', '   ', 'not json', '"7"', '7', 'null', 'true', '[]', '{}'] as $stored) {
                $this->assertSame([], BundleProductMemberIds::fromStored($stored),
                    'a stored member list of ' . var_export($stored, true) . ' produced ids');
            }

            /* AND THE CONTROL: a well-formed list still answers under the same handler, so the
               case cannot pass because the handler made everything throw. */
            $this->assertSame([5], BundleProductMemberIds::fromStored('["5"]'));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * THE HANDLER THIS FILE INSTALLS CAN ACTUALLY FAIL — asserted, because a handler that never
     * fires would make the case above a free pass.
     *
     * CLAUDE.md's rule: a detector is evidence only once it has been shown to be able to fail.
     * The same `foreach` over a non-iterable, written out here, must throw.
     */
    public function test_that_handler_does_fire_on_the_very_shape_the_guard_refuses(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        $thrown = null;

        try {
            $decoded = json_decode('not json', true);

            /** @phpstan-ignore-next-line the whole point is that this is not iterable */
            foreach ($decoded as $ignored) {
                $this->assertNull($ignored);
            }
        } catch (\ErrorException $e) {
            $thrown = $e;
        } finally {
            restore_error_handler();
        }

        $this->assertNotNull($thrown,
            'the error handler installed by the case above does not fire on a `foreach` over a '
            . 'non-iterable, so that case would pass with the shape guard deleted');
    }

    /**
     * AN OBJECT-SHAPED STORED VALUE YIELDS ITS VALUES, AND THAT IS NOT A LOOSE READING — IT IS THE
     * ONE THE FORM CAN ACTUALLY PRODUCE, AND IT IS WHAT THE VENDORED CELL DID.
     *
     * This case was written as `[]` on a guess and the measurement refuted it, which is why it has
     * its own method instead of sitting in the list above. PHP parses `bundle_products[a]=5` into
     * `['a' => '5']`, and the module stores `json_encode()` of exactly that — so `{"a":"5"}` is a
     * row a merchant who really selected product 5 can produce. The vendored closure's
     * `foreach (json_decode($stored))` over a `stdClass` iterates its properties and reached the
     * same id.
     *
     * Dropping it would be the tighter rule and the WRONG one here: it fails in the direction that
     * silently loses a member of a legitimate bundle, which is the direction this project records
     * as never surfacing as a defect. Nothing is admitted across a tenant boundary either way —
     * the id is still put to a query carrying an explicit `store_id`.
     */
    public function test_an_object_shaped_stored_value_yields_its_values(): void
    {
        $this->assertSame([5], BundleProductMemberIds::fromStored('{"a":"5"}'));
        $this->assertSame([5, 9], BundleProductMemberIds::fromStored('{"a":"5","b":"9"}'));
        $this->assertSame([], BundleProductMemberIds::fromStored('{"a":"all"}'));
    }

    /**
     * DUPLICATES COLLAPSE, which is the one way the merchant list is not byte-identical to the
     * vendored cell. Asserted here so the difference is measured rather than discovered: the
     * storefront reader puts these ids to a single `whereIn`, so it cannot honour a repeat anyway.
     */
    public function test_a_repeated_id_appears_once(): void
    {
        $this->assertSame([5, 9], BundleProductMemberIds::fromStored('["5","9","5"]'));
        $this->assertSame([5], BundleProductMemberIds::fromStored('["5","05"]'));
    }

    /** The keys are a list, so a caller may `foreach` it without reindexing. */
    /**
     * THIS CASE COULD NOT FAIL UNTIL 2026-12-03, AND THE INPUT IS THE WHOLE REASON.
     *
     * It used to pass `'["all","5","all","9"]'`. `array_unique()` preserves keys, so a hole can
     * only appear when a DUPLICATE precedes a later unique value -- and in that input the two valid
     * entries are already at keys 0 and 1 before `array_unique` ever runs. Deleting
     * `array_values(...)` from the implementation left this case GREEN, measured, so the property
     * in its own name was unpinned while reading as covered. Found by an independent review of the
     * diff that introduced it.
     *
     * `'["5","5","9"]'` is the shape that can fail: `[5, 5, 9]` -> `array_unique` -> `[0 => 5,
     * 2 => 9]`, whose keys `assertSame` rejects. The duplicate-collapse case below asserts the
     * VALUES; this one asserts the KEYS, and only this input distinguishes them.
     */
    public function test_the_answer_is_always_a_list(): void
    {
        $ids = BundleProductMemberIds::fromStored('["5","5","9"]');

        $this->assertSame([5, 9], $ids,
            'premise: the duplicate did not collapse, so the key question below is not the one '
            . 'this case means to ask');

        $this->assertSame([0, 1], array_keys($ids),
            'the answer has holes in its keys, so a caller indexing it positionally would skip. '
            . '`array_unique()` preserves keys: without `array_values()` this is [0 => 5, 2 => 9]');
    }
}
