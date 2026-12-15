<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * GAP-661 — EVERY VISIBLE CONTROL ON A PAYMENT SURFACE HAS A PROGRAMMATIC NAME.
 * ================================================================================================
 *
 * FOUND WHILE DISCHARGING THE VIEWPORT EXEMPTION (GAP-660). The nine payment views were open for a
 * one-attribute change, and a census of their form controls read: **43 of 47 visible controls had
 * no programmatic label at all.** Only `front_end/payment/nmi-payment.blade.php`'s four were
 * named. Everything else — card number, CVV, expiry, cardholder name, the full Cybersource billing
 * address — was reachable only by its `placeholder`.
 *
 * TWO DISTINCT DEFECTS, and the first is worse than the second.
 *
 *   A. A `<label for="X">` WITH NO CONTROL CARRYING `id="X"` — 12 controls, in
 *      `payment/nmi-payment`, `plans/Powertranz-payment` and `plans/Powertranz-planpayment`. The
 *      markup CLAIMS an association that does not exist, so a reviewer reading the source sees
 *      `for="nmi_card_number"` beside `name="nmi_card_number"` and concludes the field is labelled.
 *      It is not: the input has no `id`, so the `for` resolves to nothing and clicking the label
 *      focuses nothing. This is asserted separately below, because "the names are missing" and
 *      "the names are claimed and missing" are different bugs with different review failures.
 *
 *   B. A `<label>` WITH NO `for` BESIDE AN INPUT WITH NO `id` — 31 controls, in
 *      `payment/authorizenet`, `plans/request`, `plans/cybersourcerequest` and `DPO/pay`. The
 *      labels are SIBLINGS of the inputs, not wrappers, so there is no implicit association
 *      either. WCAG 2.1 SC 1.3.1 (Info and Relationships, A) and SC 4.1.2 (Name, Role, Value, A).
 *
 * A PLACEHOLDER IS NOT A NAME HERE, and that is a decision this test makes explicitly rather than
 * by omission. The accessible-name computation does fall back to `placeholder`, so several of these
 * fields are not literally silent to a screen reader — but the placeholder VANISHES the moment the
 * shopper types, which is exactly when a card-number field is being checked, it is not rendered to
 * a speech-only user as a label, and it is what every voice-control user must guess at. The
 * instrument's refusal to count it is self-tested below on a fixture, so the decision cannot be
 * quietly reversed by an edit to the parser.
 *
 * WHY THIS LIVES BESIDE THE VIEWPORT TEST AND SHARES ITS LIST. `PAYMENT_VIEWS` is read from
 * `ViewportAllowsZoomTest` by reflection and asserted identical. `CLAUDE.md` §4: "a duplicated
 * figure is only safe if something checks it" — and a second hand-maintained copy of a nine-entry
 * list is exactly the drift that put eleven stale docblocks in `app/`.
 *
 * WHAT THIS DOES NOT PROVE. It reads SOURCE, so it cannot see a name a script attaches at runtime,
 * and it cannot see what a browser actually computes. `tests/Support/bin/measure-payment-surface-a11y.cjs`
 * is the rendered-DOM half and reads `el.labels` and the computed accessible name in Chromium; this
 * test is the cheap ratchet that runs in CI.
 */
class PaymentControlAccessibleNameTest extends TestCase
{
    /**
     * The visible-control count MEASURED in each payment view, so a parse that silently stopped
     * finding controls fails instead of passing vacuously.
     *
     * `plans/Braintreepayment` is ZERO BY DESIGN and is kept in the list to say so: it mounts
     * Braintree's hosted Drop-in UI into `<div id="dropin-container">`, so its card fields are in
     * a cross-origin iframe the gateway owns and there is nothing in this repository to label. A
     * zero that is explained is evidence; a view quietly missing from the list is not.
     */
    private const EXPECTED_VISIBLE_CONTROLS = [
        'resources/views/front_end/payment/nmi-payment.blade.php' => 4,
        'resources/views/payment/nmi-payment.blade.php' => 4,
        'resources/views/payment/authorizenet.blade.php' => 6,
        'resources/views/plans/request.blade.php' => 6,
        'resources/views/plans/cybersourcerequest.blade.php' => 14,
        'resources/views/plans/Braintreepayment.blade.php' => 0,
        'resources/views/plans/Powertranz-payment.blade.php' => 4,
        'resources/views/plans/Powertranz-planpayment.blade.php' => 4,
        'resources/views/DPO/pay.blade.php' => 5,
    ];

    /** A control of one of these types submits or hides rather than being filled in. */
    private const NON_VISIBLE_TYPES = ['hidden', 'submit', 'button', 'reset', 'image'];

    /**
     * PREMISE. This file's subject is whatever `ViewportAllowsZoomTest` calls a payment view, so
     * the two cannot disagree about which nine views those are.
     */
    public function test_premise_the_payment_view_list_matches_the_viewport_tests(): void
    {
        $theirs = (new ReflectionClass(ViewportAllowsZoomTest::class))
            ->getConstant('PAYMENT_VIEWS');

        $this->assertIsArray($theirs);

        $mine = array_keys(self::EXPECTED_VISIBLE_CONTROLS);
        sort($mine);
        sort($theirs);

        $this->assertSame($theirs, $mine,
            'This test and ViewportAllowsZoomTest disagree about which views are payment surfaces. '
            . 'One of the two lists was edited alone, so one of the two is now measuring a '
            . 'different set of files than it says it does.');
    }

    /**
     * PREMISE. The parser still finds the controls that are there.
     *
     * Without this a regex that stopped matching would make every assertion below pass over an
     * empty list — `CLAUDE.md` §3's vacuous-census trap, which has cost this project real
     * dispositions.
     */
    public function test_premise_the_parser_finds_the_measured_number_of_controls(): void
    {
        foreach (self::EXPECTED_VISIBLE_CONTROLS as $view => $expected) {
            $this->assertCount($expected, $this->visibleControls($this->read($view)),
                $view . ': the parser no longer finds the measured number of visible form '
                . 'controls. Either the view changed — in which case re-measure and change the '
                . 'figure in the same commit — or the parser has gone blind, in which case every '
                . 'assertion in this file is now vacuous.');
        }
    }

    /** THE DISCHARGE for defect B, and for defect A's consequence. */
    public function test_every_visible_payment_control_has_a_programmatic_name(): void
    {
        $nameless = [];

        foreach (array_keys(self::EXPECTED_VISIBLE_CONTROLS) as $view) {
            $source = $this->read($view);
            $ids    = $this->labelTargets($source);

            foreach ($this->visibleControls($source) as $control) {
                if ($this->namedBy($control, $ids) === null) {
                    $nameless[] = sprintf('%s: <%s%s> name=%s',
                        $view,
                        $control['element'],
                        $control['type'] === null ? '' : ' type=' . $control['type'],
                        $control['name'] ?? '(none)');
                }
            }
        }

        $this->assertSame([], $nameless,
            "A payment control has no programmatic name, so a screen-reader or voice-control user "
            . "cannot tell what to type into it. WCAG 2.1 SC 1.3.1 and SC 4.1.2, both level A. A "
            . "`placeholder` is deliberately NOT counted — it disappears as soon as the field is "
            . "filled, which on a card-number field is when it is being checked.\n  - "
            . implode("\n  - ", $nameless));
    }

    /**
     * DEFECT A ON ITS OWN. A `for` that resolves to nothing is a false claim in the source, and it
     * is what made this defect survive review: `for="nmi_card_number"` sitting beside
     * `name="nmi_card_number"` reads as a labelled field.
     */
    public function test_no_payment_label_points_at_an_id_no_control_carries(): void
    {
        $dangling = [];

        foreach (array_keys(self::EXPECTED_VISIBLE_CONTROLS) as $view) {
            $source = $this->read($view);
            $ids    = $this->declaredIds($source);

            foreach ($this->labelTargets($source) as $target) {
                if (! in_array($target, $ids, true)) {
                    $dangling[] = $view . ': <label for="' . $target . '">';
                }
            }
        }

        $this->assertSame([], $dangling,
            "A label on a payment surface points at an id nothing in the document carries. The "
            . "association is CLAIMED and absent, which is worse than absent: clicking the label "
            . "focuses nothing, the accessible name falls through to the placeholder, and a "
            . "reviewer reading the source sees a labelled field.\n  - "
            . implode("\n  - ", $dangling));
    }

    /** Two controls sharing an id make one of the two labels point at the wrong field. */
    public function test_payment_control_ids_are_unique_within_each_view(): void
    {
        foreach (array_keys(self::EXPECTED_VISIBLE_CONTROLS) as $view) {
            $ids = array_map(
                static fn (array $control): ?string => $control['id'],
                $this->visibleControls($this->read($view)));

            $ids = array_values(array_filter($ids, static fn (?string $id): bool => $id !== null));

            $this->assertSame(array_values(array_unique($ids)), $ids,
                $view . ': two form controls share an id, so a `for` naming it resolves to '
                . 'whichever comes first and the other field is unlabelled. ids: '
                . implode(', ', $ids));
        }
    }

    /* =========================================================== the instrument's self-test ==== */

    /**
     * THE INSTRUMENT IS TESTED ON A FIXTURE, in both directions, because every assertion above is
     * only as good as `namedBy()`. `CLAUDE.md` §3 and the vendored TDD rule both say the same
     * thing: a green test is worth nothing until it has been seen to go red for the right reason.
     *
     * The placeholder case is the one that matters most. If a later edit made `namedBy()` accept a
     * placeholder, every assertion above would go green against the defect this file exists to
     * stop, and nothing else in the suite would notice.
     */
    public function test_the_instrument_refuses_a_placeholder_and_accepts_the_four_real_mechanisms(): void
    {
        $cases = [
            'a placeholder alone' => ['<input type="text" name="n" placeholder="Card Number">', null],
            'a dangling for' => [
                '<label for="x">Card</label><input type="text" name="n" placeholder="Card">', null],
            'no name at all' => ['<input type="text" name="n">', null],

            'a resolving label[for]' => [
                '<label for="x">Card</label><input type="text" id="x" name="n">', 'label[for]'],
            'a wrapping label' => [
                '<label>Card <input type="text" name="n"></label>', 'wrapping label'],
            'an aria-label' => ['<input type="text" name="n" aria-label="Card">', 'aria-label'],
            'an aria-labelledby' => [
                '<span id="t">Card</span><input type="text" name="n" aria-labelledby="t">',
                'aria-labelledby'],
            'a title' => ['<input type="text" name="n" title="Card">', 'title'],
        ];

        foreach ($cases as $description => [$fixture, $expected]) {
            $controls = $this->visibleControls($fixture);

            $this->assertCount(1, $controls,
                'the fixture for "' . $description . '" did not parse to exactly one control');

            $this->assertSame($expected, $this->namedBy($controls[0], $this->labelTargets($fixture)),
                'the instrument is wrong about ' . $description);
        }
    }

    /** A control that submits or hides is not a field a shopper fills in, and must not be counted. */
    public function test_the_instrument_skips_hidden_and_submit_controls(): void
    {
        foreach (self::NON_VISIBLE_TYPES as $type) {
            $this->assertSame([],
                $this->visibleControls('<input type="' . $type . '" name="n" value="v">'),
                'a type=' . $type . ' control was counted as a field to label');
        }

        /* `<button>` carries its own name from its text content, which is a different question
           from a field's label, and counting it would make this file about two things. */
        $this->assertSame([], $this->visibleControls('<button type="submit">Pay</button>'));
    }

    /* ======================================================================= the parser ======== */

    /**
     * Every form control in the source that a shopper fills in.
     *
     * Blade comments are stripped first: `CLAUDE.md` §3 records eight occasions where a census was
     * satisfied or broken by prose about the thing it measures, and this file's own docblock quotes
     * `for="nmi_card_number"`.
     *
     * @return list<array{element:string,type:?string,id:?string,name:?string,tag:string,wrapped:bool}>
     */
    private function visibleControls(string $source): array
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        if (! preg_match_all('/<(input|select|textarea)\b[^>]*>/i', $source, $matches,
            PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $controls = [];

        foreach ($matches[0] as $index => [$tag, $offset]) {
            $type = $this->attribute($tag, 'type');

            if ($type !== null && in_array(strtolower($type), self::NON_VISIBLE_TYPES, true)) {
                continue;
            }

            $controls[] = [
                'element' => strtolower($matches[1][$index][0]),
                'type' => $type === null ? null : strtolower($type),
                'id' => $this->attribute($tag, 'id'),
                'name' => $this->attribute($tag, 'name'),
                'tag' => $tag,
                /* An input INSIDE a <label> is associated implicitly, with no `for` and no `id`.
                   Measured by the nearest enclosing label open tag having no close between. */
                'wrapped' => $this->isInsideALabel($source, $offset),
            ];
        }

        return $controls;
    }

    /**
     * WHICH MECHANISM NAMES THIS CONTROL, or null when nothing does.
     *
     * The order is the accessible-name computation's own precedence as far as it matters here:
     * `aria-labelledby`, then `aria-label`, then a native label (`for` or wrapping), then `title`.
     * A `placeholder` is NOT in this list — see the class docblock.
     *
     * @param  list<string>  $labelTargets
     */
    private function namedBy(array $control, array $labelTargets): ?string
    {
        if ($this->attribute($control['tag'], 'aria-labelledby') !== null) {
            return 'aria-labelledby';
        }

        if ($this->attribute($control['tag'], 'aria-label') !== null) {
            return 'aria-label';
        }

        if ($control['id'] !== null && in_array($control['id'], $labelTargets, true)) {
            return 'label[for]';
        }

        if ($control['wrapped']) {
            return 'wrapping label';
        }

        if ($this->attribute($control['tag'], 'title') !== null) {
            return 'title';
        }

        return null;
    }

    /** @return list<string> every id a `<label for>` in this source points at */
    private function labelTargets(string $source): array
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        preg_match_all('/<label\b[^>]*>/i', $source, $matches);

        $targets = [];

        foreach ($matches[0] as $tag) {
            $for = $this->attribute($tag, 'for');

            if ($for !== null && $for !== '') {
                $targets[] = $for;
            }
        }

        return array_values(array_unique($targets));
    }

    /** @return list<string> every id declared anywhere in this source */
    private function declaredIds(string $source): array
    {
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        preg_match_all('/\sid\s*=\s*(["\'])(.*?)\1/i', $source, $matches);

        return array_values(array_unique($matches[2]));
    }

    /**
     * Is the tag at this offset inside a `<label>`?
     *
     * The last `<label` before it with no `</label>` between the two. Deliberately simple: labels
     * do not nest in HTML, so there is nothing to balance.
     */
    private function isInsideALabel(string $source, int $offset): bool
    {
        $before = substr($source, 0, $offset);
        $open   = strripos($before, '<label');

        if ($open === false) {
            return false;
        }

        return stripos($before, '</label', $open) === false;
    }

    /**
     * One attribute of one tag. Returns null when absent and '' for a valueless attribute, so a
     * bare `required` is distinguishable from `required=""` and from a missing one.
     */
    private function attribute(string $tag, string $name): ?string
    {
        $quoted = preg_quote($name, '/');

        if (preg_match('/\s' . $quoted . '\s*=\s*(["\'])(.*?)\1/is', $tag, $matches)) {
            return $matches[2];
        }

        if (preg_match('/\s' . $quoted . '(?=[\s>\/])/i', $tag)) {
            return '';
        }

        return null;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
