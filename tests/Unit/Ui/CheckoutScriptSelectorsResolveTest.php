<?php

namespace Tests\Unit\Ui;

use Tests\TestCase;

/**
 * P4-F022 — THE CHECKOUT'S SHIPPING SCRIPT GATES ON `#state`, AN ELEMENT THE PAGE NEVER RENDERS.
 * =================================================================================================
 *
 * THE FINDING, RE-DRIVEN AT HEAD AND CONFIRMED. *"Checkout's city-list hold gates on `$('#state')`,
 * an element the checkout page never renders"* — one of the 43 confirmed Phase 04 findings
 * `PHASE-04-FINDINGS-DISPOSITIONS.md` measured as named nowhere but the findings register.
 *
 * THE MECHANISM IS FULLY TRACEABLE FROM SOURCE, which is why this is a Unit test and not a browser
 * run. In `front_end/pages/checkout.blade.php`'s inline script:
 *
 *     var activeShippingState = null;                                   // and reset to null later
 *     … || activeShippingState !== $('#state').val()                    // the guard
 *     if (… && activeShippingState !== $('#state').val()) {             // the release branch
 *         activeShippingState = $('#state').val();
 *
 * `$('#state').val()` is **`undefined`** on this page — jQuery on an empty set returns `undefined`,
 * and the only `id="state"` in the storefront is in `pages/address-form.blade.php`, which the
 * ADDRESS BOOK loads over AJAX and which the checkout page does not include. So:
 *
 *   - the GUARD is `null !== undefined` → **always true**, so a condition written to withhold never
 *     withholds and the two tests beside it in the same `if` are dead weight;
 *   - the RELEASE BRANCH fires once, assigns `undefined`, and from then on compares
 *     `undefined !== undefined` → **false**, so *"release the held cities"* never happens again
 *     until something resets `activeShippingState` to `null`.
 *
 * A selector that matches nothing throws nothing and logs nothing. That is why it survived: the
 * page works, mostly, and the failure is a branch quietly becoming unreachable.
 *
 * WHY THE CENSUS IS SCOPED TO THE PAGE'S OWN INCLUDE GRAPH, and this is the measurement that
 * corrected my first version. Searching every file under `front_end/` for `id="state"` FINDS one —
 * in the address-book form — and reports the selector as resolving. That is a census answering a
 * wider question than the one asked, the same shape as a `.first()` that matched a hidden dialog
 * and a pattern that matched the tail of `AuditLog::record`. The graph here is `checkout.blade.php`
 * plus what it `@include`s, transitively: two views.
 *
 * PINNED, NOT FIXED. Repairing it means choosing what the guard SHOULD read — `#billing_state_id`
 * and `#delivery_state_id` are what the rest of the theme's JS reads for the same purpose
 * (`front-theme.js` does `$('#delivery_state_id').val() || $('#billing_state_id').val()` at four
 * sites) — and that changes **which shipping methods a shopper is offered as they change address**,
 * on a page where the offer decides what they are charged. This workstream's standing rule reserves
 * that. The pin fails the day somebody makes the selector resolve, which is the fix.
 */
final class CheckoutScriptSelectorsResolveTest extends TestCase
{
    private const CHECKOUT = 'front_end.pages.checkout';

    /**
     * Selectors this page uses that resolve somewhere ELSE than its own markup, each with a reason.
     * Keyed on the id, because an id is what the selector names.
     */
    private const DECLARED = [
        'formdata' => 'written into the DOM by a gateway redirect form at submit time, not rendered '
            . 'with the page',
        'get-payfast-input-data' => 'PayFast-specific: present only when that gateway renders its '
            . 'own form, which this page does not include',
        'payment_type' => 'the payment panel is swapped in per gateway, so the id arrives with the '
            . 'panel rather than with the page',
    ];

    /** The view names reachable from the checkout page by `@include`, transitively. */
    private function includeGraph(string $view): array
    {
        $seen = [];
        $stack = [$view];

        while ($stack !== []) {
            $name = array_pop($stack);

            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $path = $this->pathOf($name);

            if (! is_file($path)) {
                continue;
            }

            $source = (string) file_get_contents($path);

            preg_match_all('/@include\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $m);

            foreach ($m[1] as $included) {
                $stack[] = $included;
            }
        }

        return array_keys($seen);
    }

    private function pathOf(string $view): string
    {
        return base_path('resources/views/' . str_replace('.', '/', $view) . '.blade.php');
    }

    /** @return list<string> */
    private function idsRenderedBy(array $views): array
    {
        $ids = [];

        foreach ($views as $view) {
            $path = $this->pathOf($view);

            if (! is_file($path)) {
                continue;
            }

            preg_match_all('/id="([A-Za-z0-9_\-]+)"/', (string) file_get_contents($path), $m);
            $ids = array_merge($ids, $m[1]);
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    private function selectorsUsedByTheCheckoutScript(): array
    {
        $source = (string) file_get_contents($this->pathOf(self::CHECKOUT));

        preg_match_all('/\$\(\s*[\'"]#([A-Za-z0-9_\-]+)[\'"]\s*\)/', $source, $m);

        return array_values(array_unique($m[1]));
    }

    public function test_the_premise_the_include_graph_and_the_selectors_were_both_read(): void
    {
        $graph = $this->includeGraph(self::CHECKOUT);

        $this->assertContains(self::CHECKOUT, $graph, 'PREMISE: the page itself is not in its own graph.');
        $this->assertGreaterThan(1, count($graph),
            'PREMISE: the checkout page includes nothing, so the graph walk is broken. It includes '
            . '`front_end.hooks.checkout_form` at minimum.');

        $this->assertNotEmpty($this->selectorsUsedByTheCheckoutScript(),
            'PREMISE: no `$(\'#id\')` selectors were found in the checkout page, so this census is '
            . 'measuring nothing.');

        $this->assertNotEmpty($this->idsRenderedBy($graph),
            'PREMISE: the graph renders no ids at all.');
    }

    /**
     * THE SCOPE IS THE POINT, and this case asserts it rather than trusting it. `id="state"` EXISTS
     * in the storefront — in the address book's form — and a census over all of `front_end/` would
     * therefore report `$('#state')` as resolving and refute a true finding.
     */
    public function test_the_premise_the_wider_search_would_have_found_it_and_been_wrong(): void
    {
        $elsewhere = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views/front_end'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $entry) {
            if ($entry->isFile() && str_ends_with($entry->getFilename(), '.blade.php')
                && str_contains((string) file_get_contents($entry->getPathname()), 'id="state"')
            ) {
                $elsewhere[] = $entry->getFilename();
            }
        }

        $this->assertNotSame([], $elsewhere,
            'PREMISE: `id="state"` no longer exists anywhere in the storefront. If the address-book '
            . 'form lost it, this case has nothing to say -- but re-read the one below, because the '
            . 'finding it pins may have been fixed or may have got worse.');

        $this->assertNotContains('state', $this->idsRenderedBy($this->includeGraph(self::CHECKOUT)),
            'the checkout page NOW renders `id="state"`, which would be one of the two ways to fix '
            . '`P4-F022`. If that is what happened, invert the case below rather than deleting it.');
    }

    /**
     * THE PIN. Every selector the checkout script uses must resolve within the page's own graph,
     * except those declared above with a reason.
     */
    public function test_pinned_the_shipping_guard_names_an_element_the_page_does_not_render(): void
    {
        $rendered = $this->idsRenderedBy($this->includeGraph(self::CHECKOUT));
        $unresolved = [];

        foreach ($this->selectorsUsedByTheCheckoutScript() as $id) {
            if (in_array($id, $rendered, true) || array_key_exists($id, self::DECLARED)) {
                continue;
            }

            $unresolved[] = $id;
        }

        $this->assertSame(['state'], $unresolved, sprintf(
            "The checkout script's unresolved selectors are %s, and this case pins exactly one: "
            . "`#state`.\n\n"
            . "IF `state` IS GONE FROM THIS LIST, `P4-F022` IS FIXED -- invert this case: assert "
            . "that every selector resolves, and check that the guard now reads the ids the rest of "
            . "the theme uses (`#billing_state_id` / `#delivery_state_id`). Note that the fix "
            . "changes WHICH SHIPPING METHODS a shopper is offered as they change address, which is "
            . "reserved.\n\n"
            . "IF A NEW ID APPEARS, it is a second instance of the same defect: a selector that "
            . "matches nothing throws nothing and logs nothing, so the branch it guards quietly "
            . 'becomes unreachable. Read it before declaring it.',
            json_encode($unresolved)
        ));
    }

    /**
     * AND THE CONSEQUENCE, asserted on the source so the pin is about behaviour and not spelling:
     * the comparison that uses the dead selector is both the guard and the thing the branch
     * assigns, which is what makes it fire exactly once.
     */
    public function test_pinned_the_dead_selector_is_both_the_guard_and_the_assignment(): void
    {
        $source = (string) file_get_contents($this->pathOf(self::CHECKOUT));

        $this->assertSame(1, preg_match_all('/activeShippingState\s*=\s*\$\(\s*\'#state\'\s*\)\.val\(\)/', $source),
            'the branch no longer assigns `$(\'#state\').val()` to `activeShippingState`. That '
            . 'assignment is what turns the comparison into `undefined !== undefined` on every run '
            . 'after the first, so if it is gone the finding has changed shape -- re-read it.');

        $this->assertSame(2, preg_match_all('/activeShippingState\s*!==\s*\$\(\s*\'#state\'\s*\)\.val\(\)/', $source),
            'the two comparisons against the dead selector are no longer exactly two. One is the '
            . 'guard that never withholds (`null !== undefined` is always true) and one is the '
            . 'release branch that fires once. A change in the count means the mechanism moved.');
    }

    /**
     * The delivery methods exist only once the page has asked for them. A saved address arrives
     * already filled in and changes nothing, and a redrawn summary comes back without its list, so
     * both have to ask. `tests/Support/bin/web-checkout-journey.cjs` buys this way in a browser.
     */
    public function test_a_saved_address_and_a_redrawn_summary_ask_for_the_delivery_methods(): void
    {
        $script = (string) file_get_contents(base_path('public/assets/js/front-theme.js'));
        $form = (string) file_get_contents(base_path('resources/views/front_end/pages/checkout.blade.php'));

        $cart = strstr($script, "\nfunction get_cartlist(");
        $cart = substr($cart, 0, strpos($cart, "\n}"));
        $this->assertStringContainsString('refreshDelivery();', $cart);
        $this->assertMatchesRegularExpression('/\$\(targetElement\)\.html\(response\.data\.html\);\s+if [^\n]+\s+refreshDelivery\(\);/', $form);
        $this->assertStringContainsString("on('change', '.delivery_list'", $script);
    }
}
