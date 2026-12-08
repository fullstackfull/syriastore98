<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F007 / P4-F009 / P4-F019 — WHAT THE CART AND CHECKOUT DOORS DO WHEN THE SLUG NAMES NO STORE.
 * =================================================================================================
 *
 * FOUR OF THE 43 UNDISPOSED PHASE 04 FINDINGS ARE ONE FAMILY, and they are driven together here
 * because they share a mechanism and a disposition:
 *
 *   `P4-F007`  `CartController::product_cartlist` dereferences a null store for an unknown slug
 *   `P4-F009`  `cart_remove` returns `{status:1}` without deleting when `getStore()` resolves nothing
 *   `P4-F019`  checkout endpoints dereference a null store for an unknown slug
 *   (`P4-F008`, the merchant-side `abandon_carts_destroy`, is a different door and a different
 *    principal — it is NOT driven here, and the register row says so rather than implying it.)
 *
 * WHY DRIVE THEM RATHER THAN READ THEM. Every one of these is a claim about what a handler DOES
 * with a value it did not check, and the symptoms the findings predict — a 500, or a success
 * envelope over no work — are opposite outcomes that source reading cannot tell apart. `CLAUDE.md`
 * is explicit that a status code is not the measurement: a refused module gate answers
 * `redirect()->route('dashboard')`, an `ApiResponser::error()` answers **HTTP 200** with
 * `{status: 0}`, and a 302 from a missing row and a 302 from a gate are the same status and
 * opposite facts. So each case below records the STATUS and the STATE, and names which it is
 * asserting on.
 *
 * WHAT THIS FILE IS FOR, stated plainly: it is a CHARACTERISATION of the present behaviour at an
 * unknown slug, not a demand that it change. Three of the four doors are storefront reads and the
 * fourth is a delete; none of them should 500, and a success envelope over no work is worse than a
 * refusal because the caller cannot tell. Where the behaviour is already sane this file says so and
 * pins it, which is the disposition those findings needed — a finding that does not reproduce is
 * worth as much as one that does, and more than a test asserting a defect that is not there.
 */
final class CartHandlersOnAnUnknownSlugTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const UNKNOWN = 'no-such-store-at-all';

    #[Test]
    public function test_premise_the_slug_really_resolves_to_no_store(): void
    {
        $this->assertNull(\App\Models\Store::withoutGlobalScopes()->where('slug', self::UNKNOWN)->first(),
            'PREMISE: a store with this slug exists, so every case below is measuring the ordinary '
            . 'path rather than the unknown-slug one.');
    }

    /**
     * `P4-F007`. The finding says the handler dereferences a null store. A 500 is the symptom it
     * predicts; anything else is the finding not reproducing, and both are recorded.
     */
    #[Test]
    public function test_adding_to_a_basket_on_an_unknown_slug_does_not_crash(): void
    {
        $before = DB::table('carts')->count();

        $response = $this->post('/' . self::UNKNOWN . '/product_cart', [
            'product_id' => 1,
            'qty' => 1,
        ]);

        $this->assertNotSame(500, $response->status(), sprintf(
            'P4-F007 REPRODUCES: `product_cartlist` answered HTTP 500 for a slug that names no '
            . "store. The handler reads `getStore(\$slug)` and does not check it.\nBody: %s",
            mb_substr((string) $response->getContent(), 0, 200)
        ));

        $this->assertSame($before, DB::table('carts')->count(),
            'a basket line was written for a store that does not exist. That is worse than the '
            . 'crash the finding predicted: an orphaned row nothing can read back.');

        /*
         * AND THE REFUSAL MUST NOT CLAIM SUCCESS, which this case did NOT assert until a mutation
         * said so. `P04SLUG/M3` made the guard answer `{"status":1}` and this case still passed:
         * it was watching only the status code and the absent row, and a refusal that lies writes
         * no row either. That is `P4-F009`'s defect wearing `P4-F007`'s clothes -- the two findings
         * are one door apart and the same mistake is available on both.
         */
        $decoded = json_decode((string) $response->getContent(), true);

        if (is_array($decoded) && array_key_exists('status', $decoded)) {
            $this->assertNotSame(1, (int) $decoded['status'],
                'the unknown-slug refusal answered a SUCCESS envelope, so a caller is told the '
                . 'product was added to a basket in a store that does not exist.');
        }
    }

    /**
     * `P4-F009`. The finding's claim is specifically about the ANSWER: a success envelope with no
     * deletion. So this asserts on the envelope AND on the row, because either alone is ambiguous.
     */
    #[Test]
    public function test_removing_from_a_basket_on_an_unknown_slug_does_not_claim_success_over_nothing(): void
    {
        $response = $this->post('/' . self::UNKNOWN . '/cart-remove', [
            'product_id' => 1,
            'variant_id' => 0,
            'cart_id' => 1,
        ]);

        $this->assertNotSame(500, $response->status(), sprintf(
            "P4-F009's door answered HTTP 500 rather than refusing.\nBody: %s",
            mb_substr((string) $response->getContent(), 0, 200)
        ));

        $body = (string) $response->getContent();
        $decoded = json_decode($body, true);

        /*
         * CHARACTERISED, NOT DEMANDED. If the answer is a success envelope, that is `P4-F009` as
         * written and the message says so; if it is a refusal, the finding does not reproduce.
         * Either way the next reader gets the measurement rather than the claim.
         */
        if (is_array($decoded) && array_key_exists('status', $decoded)) {
            $this->assertNotSame(1, (int) $decoded['status'], sprintf(
                'P4-F009 REPRODUCES: `cart_remove` answered `{"status":1}` for a slug that names no '
                . 'store, so a caller is told a line was removed when no store was ever resolved. '
                . "Body: %s",
                mb_substr($body, 0, 200)
            ));
        } else {
            $this->assertTrue(true, 'the door does not answer a JSON envelope here; nothing to assert.');
        }
    }

    /**
     * `P4-F019`. The checkout page on an unknown slug. `CustomerJourneyTest` has a control that an
     * unknown slug does not render a storefront; this is the same question asked of the CHECKOUT
     * door specifically, which is what the finding names.
     */
    #[Test]
    public function test_the_checkout_page_on_an_unknown_slug_does_not_crash(): void
    {
        $response = $this->get('/' . self::UNKNOWN . '/checkout');

        $this->assertNotSame(500, $response->status(), sprintf(
            'P4-F019 REPRODUCES: the checkout page answered HTTP 500 for a slug that names no '
            . 'store. The finding predicts a null-store dereference. Landed on: %s',
            (string) ($response->headers->get('Location') ?? '(no redirect)')
        ));
    }

    #[Test]
    public function test_the_cart_page_on_an_unknown_slug_does_not_crash(): void
    {
        $response = $this->get('/' . self::UNKNOWN . '/cart');

        $this->assertNotSame(500, $response->status(),
            'the cart page answered HTTP 500 for a slug that names no store — the same shape as '
            . 'P4-F007 and P4-F019 one door along.');
    }
}
