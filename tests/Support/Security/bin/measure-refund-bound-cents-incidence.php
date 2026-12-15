<?php

/**
 * `J39`-d — HOW OFTEN A RAW-DOUBLE REFUND BOUND FIRES ON AN ORDER THAT IS CONSISTENT.
 * =================================================================================================
 *
 * WHY THIS IS COMMITTED, which is `F9` of the SECOND independent financial review of 2026-11-30.
 * The slice's completion document and the owner decision package both quoted **14.40%** as a
 * measurement, from a generator that was deliberately NOT committed ("it generates no evidence a
 * test could not"). The reviewer's own generator over 40,000 consistent orders returned **16.54%**.
 * Both numbers are right about their own inputs: THE PERCENTAGE IS A FUNCTION OF THE DISTRIBUTION,
 * and a figure that cannot be reproduced must not be quoted as a measurement. So the generator is
 * here, with its distribution and its seed stated, and the documents now quote THIS script.
 *
 * WHAT IS AND IS NOT DISTRIBUTION-DEPENDENT, which is the part that actually matters:
 *
 *   * the RAW-DOUBLE fire rate            -- depends on the distribution. A real figure about these
 *                                            inputs, and nothing more.
 *   * the CENTS fire rate                 -- **0**, and that is not a sampling result: a consistent
 *                                            order's components and its total are the same integer
 *                                            number of cents, so the comparison cannot fire.
 *   * the largest spurious reduction      -- bounded by the DOUBLE'S OWN SPACING at the magnitudes
 *                                            drawn, so it moves with the range and not with the
 *                                            sample size: 2.27e-13 with goods capped at 999.99,
 *                                            1.82e-12 with goods to 9999.99. Both are measured by
 *                                            this script. What is distribution-free is the ORDER OF
 *                                            MAGNITUDE: a femto-cent, i.e. no money.
 *
 * The CENTS figure is the load-bearing one: it says the clamp's warning -- which is that control's
 * only observability -- stopped carrying a false `cap_basis` into `audit_logs`. The reduction says
 * the money at stake in the defect was never more than a femto-cent. The percentage only says the
 * noise was common enough to rubber-stamp a real clamp, and THREE generators now agree on its order
 * of magnitude and on nothing finer: 14.40% (the slice's own, uncommitted), 16.54% (the second
 * independent review's own), and 14.68% here at the default seed. A one-decimal figure quoted from
 * any of them is a figure about that generator.
 *
 * WHAT A "CONSISTENT" ORDER IS. One whose recorded `final_price` is EXACTLY the decimal sum of its
 * goods, shipping and tax -- so every fire of `goods + shipping + tax > final_price` is spurious by
 * construction, and no judgement about which fires are real is needed.
 *
 * THE DISTRIBUTION, STATED BECAUSE THE ANSWER DEPENDS ON IT. Each component is drawn uniformly over
 * whole cents: goods in [1.00, 9999.99], shipping in [0.00, 999.99], tax in [0.00, 999.99]. The sum
 * is formed in INTEGER CENTS and only then divided, which is what makes the recorded total exact.
 * The seed is fixed, so two runs of this script agree -- which is the whole point of committing it.
 *
 * THE RANGE IS WIDE ON PURPOSE. The largest spurious reduction is bounded by the double's spacing
 * at the magnitudes reached, so a distribution capped at a few hundred reports a SMALLER one
 * (2.27e-13 over [1.00, 999.99] goods, measured) and would be a third number in the documents
 * rather than a reproduction of the two that already agree.
 *
 * WHY NOT A TEST. It is a statistical measurement of a floating-point representation, not a
 * behaviour: its answer moves with the distribution, so an assertion on it would be a ratchet on an
 * arbitrary choice. CLAUDE.md's rule is that evidence which cannot live in the suite goes here as an
 * executable script stating its own preconditions. The BEHAVIOUR is pinned in the suite, by
 * `RefundSettlementCarriesTheTaxTest::test_the_bound_does_not_fire_on_a_binary_representation_difference`,
 * which carries one of the triples this script finds.
 *
 * PRECONDITIONS: none. No database, no network, no fixture. PHP 8.3 with the same float semantics
 * the application runs on, which is the only thing being measured.
 *
 *     php tests/Support/Security/bin/measure-refund-bound-cents-incidence.php [orders] [seed]
 *
 * Exit 0 always unless the cents comparison fires, which would mean the premise above is false.
 */

$orders = isset($argv[1]) ? max(1, (int) $argv[1]) : 40000;
$seed = isset($argv[2]) ? (int) $argv[2] : 20261130;

mt_srand($seed);

/** The service's own helper, copied by VALUE rather than called, so this script needs no bootstrap.
 *  It is three lines and `RefundIntegrityService::cents()` is private; the shape under measurement
 *  is `round()` before the cast, which is what makes `(int) (0.29 * 100) === 28` not apply. */
$cents = static fn (float $amount): int => (int) round($amount * 100);

$rawFires = 0;
$centFires = 0;
$largestSpuriousReduction = 0.0;
$firstFiringTriple = null;

for ($i = 0; $i < $orders; $i++) {
    $goodsCents = mt_rand(100, 999999);
    $shippingCents = mt_rand(0, 99999);
    $taxCents = mt_rand(0, 99999);

    $goods = $goodsCents / 100;
    $shipping = $shippingCents / 100;
    $tax = $taxCents / 100;

    /* THE TOTAL IS EXACT BY CONSTRUCTION: summed as integers, divided once. */
    $recordedTotal = ($goodsCents + $shippingCents + $taxCents) / 100;

    $components = $goods + $shipping + $tax;

    if ($components > $recordedTotal) {
        $rawFires++;

        $reduction = $components - $recordedTotal;

        if ($reduction > $largestSpuriousReduction) {
            $largestSpuriousReduction = $reduction;
        }

        if ($firstFiringTriple === null) {
            $firstFiringTriple = sprintf('%.2f + %.2f + %.2f against a recorded %.2f', $goods, $shipping, $tax, $recordedTotal);
        }
    }

    if ($cents($components) > $cents($recordedTotal)) {
        $centFires++;
    }
}

printf("orders:            %d  (seed %d)\n", $orders, $seed);
printf("raw-double fires:  %d  (%.2f%%)\n", $rawFires, $orders > 0 ? $rawFires / $orders * 100 : 0.0);
printf("cents fires:       %d  (%.2f%%)\n", $centFires, $orders > 0 ? $centFires / $orders * 100 : 0.0);
printf("largest spurious reduction: %.6g\n", $largestSpuriousReduction);
printf("first firing triple: %s\n", $firstFiringTriple ?? '(none)');

if ($centFires > 0) {
    fwrite(STDERR, "FAILED: the cents comparison fired on an order whose total IS the exact sum of "
        . "its components. That is not a sampling result -- it means the premise of this script, "
        . "and of the clamp, is false.\n");

    exit(1);
}

exit(0);
