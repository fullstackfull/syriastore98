<?php

namespace Tests\Unit\Tenancy;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * EVERY SITE IN `app/` THAT TOUCHES `orders.delivery_id`, DEFAULT-DENY.
 *
 * ===============================================================================================
 *  THE SWEEP FOR THIS COLUMN WAS RUN THREE TIMES AND MISSED A SITE EVERY TIME. THIS IS THE
 *  INSTRUMENT THAT STOPS THE FOURTH.
 * ===============================================================================================
 *
 * Owner Decision 10's prerequisite clause -- *"correct the `delivery_id` tenant-ownership
 * validation"* -- was discharged for the twelve order WRITERS and then for two storefront API
 * readers. On 2026-12-06 re-running the census the brief actually prescribed
 * (`grep -rn delivery_id app/`) found THREE more resolving reads:
 *
 *   - `Order::getDeliveredImageAttribute()`      -- inert (no `shippings.image_path` column), but
 *                                                   a three-surface disclosure the day one is added;
 *   - `OrderController::order_assign()`          -- LIVE, decided a driver's commission;
 *   - `Api\DashboardController::assignOrder()`   -- LIVE, the same, in the Flutter app's door.
 *
 * Each earlier sweep was keyed on the SPELLINGS somebody had already seen -- the assignment
 * `$order->delivery_id = ...`, then two named handlers -- so an accessor and two `find()` calls
 * were invisible to all of them. CLAUDE.md states the rule this class applies instead: **when a
 * census hunts for something dangerous, enumerate the SAFE set instead**, because a list of
 * dangerous spellings is always short by the one nobody thought of.
 *
 * SO THE RULE HERE IS DEFAULT-DENY, IN TWO TIERS.
 *
 *   TIER 1, automatic and preferred: the statement routes the value through
 *   `App\Support\Shipping\OrderShippingMethod` -- `idForStore()` for a write, `methodForStore()`
 *   for a `shipping_methods` read, `shippingClassForStore()` for a `shippings` read. Such a site
 *   needs no entry below; that class is the one definition of ownership for this column.
 *
 *   TIER 2, declared: anything else must appear in {@see self::CLASSIFIED} with a reason. These
 *   are the sites that do not RESOLVE A ROW at all -- a column name in an array, an emptiness
 *   test, a projection, a raw value echoed into a payload -- plus exactly one that does resolve
 *   and carries its own predicate, which has an extra assertion of its own below.
 *
 * ANY OTHER SITE FAILS, whatever it is spelled like. A new `Foo::find($order->delivery_id)`, a
 * `whereIn`, a `sprintf` into raw SQL, a bare variable passed to a helper -- none of them has to
 * be anticipated here, which is the whole point of inverting the axis.
 *
 * WHAT THIS DOES NOT CLAIM. It is a census of `app/` only. `packages/workdo/` writes `orders` too
 * and this lane may not edit it; a vendored module can still put a foreign id in the column, which
 * is precisely why the readers carry their own predicate rather than trusting the writers.
 *
 * KEYS ARE NORMALISED STATEMENT FRAGMENTS, NEVER LINE NUMBERS (`GAP-304`). Every line-keyed
 * inventory in this repository has gone stale, several of them inside the change that was citing
 * them; a fragment survives any insertion above it and a grep finds it.
 */
class DeliveryIdSiteCensusTest extends TestCase
{
    use StripsSourceComments;

    private const COLUMN = 'delivery_id';

    /** The one class allowed to resolve this column into a row. */
    private const PREDICATE = 'OrderShippingMethod::';

    /**
     * TIER 2 -- the sites that do not go through the predicate class, each with the reason it is
     * safe without one. A fragment is matched against the whitespace-normalised statement, so
     * reformatting is tolerated and a CHANGE of meaning is not.
     *
     * @var array<string, string>
     */
    private const CLASSIFIED = [
        "'delivery_id' => 'required'"
            => 'A VALIDATION RULE. Names the request key; resolves nothing. Note what it does NOT '
            . 'do: `required` is not `exists:shipping_methods,id` and never was, which is why '
            . 'ownership lives in the predicate class rather than in a rule array.',

        "'delivery_id',"
            => 'A COLUMN NAME in an array ($fillable / a column list). No value is read.',

        '$order_array[\'delivery_id\'] = $order->delivery_id;'
            => 'ECHOES THE RAW VALUE into the order payload without resolving it. The id itself is '
            . 'the order\'s own column, so it discloses nothing the order does not already own -- '
            . 'and the Flutter admin app reads this key, so removing it would be a contract '
            . 'change, not a fix.',

        '$detail[\'delivery_id\'] = $detail[\'delivery_id\'] ?? ($order->delivery_id ?? 0);'
            => 'THE SAME ECHO in the admin API\'s order detail. Resolves nothing.',

        'if (!empty($this->delivery_id)) {'
            => 'AN EMPTINESS TEST guarding the accessor whose resolving line is Tier 1 immediately '
            . 'below it.',

        'if (!empty($order->delivery_id)) {'
            => 'AN EMPTINESS TEST guarding the `Order::order_detail()` lookup covered by its own '
            . 'assertion below.',

        '->where(\'id\', $order->delivery_id)'
            => 'THE ONE SITE THAT RESOLVES A ROW WITHOUT THE PREDICATE CLASS, in '
            . '`Order::order_detail()`. It is safe because the same statement carries '
            . '`->where(\'store_id\', $order->store_id)`, which '
            . 'test_the_one_hand_written_lookup_carries_its_own_store_predicate asserts '
            . 'separately -- this entry alone would be a promise, not a check.',

        '\'delivery_id\', \'delivered_status\', \'order_date\', \'shipped_date\', \'delivery_date\''
            => 'A PROJECTION in `CarrierPerformance`, whose own query is scoped to one store. The '
            . 'column is selected, not resolved.',

        '$carrierId = (int) $row->delivery_id;'
            => 'A CAST of the projected value above, used as a grouping key in the carrier report. '
            . 'No row is fetched by it.',

        '\'delivery_date\', \'product_order_id as product_order_id\''
            => 'TWO `Order::select()` PROJECTIONS in the storefront API that list this column '
            . 'among many. Projections, not lookups.',
    ];

    /** @return list<array{file: string, line: int, statement: string}> */
    private function sites(): array
    {
        $root = dirname(__DIR__, 3) . '/app';
        $found = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = 'app/' . substr($file->getPathname(), strlen($root) + 1);
            $code = (string) file_get_contents($file->getPathname());

            if (! str_contains($code, self::COLUMN)) {
                continue;
            }

            foreach (explode("\n", $this->sourceWithoutComments($relative)) as $i => $line) {
                if (! str_contains($line, self::COLUMN)) {
                    continue;
                }

                $found[] = [
                    'file' => $relative,
                    'line' => $i + 1,
                    'statement' => (string) preg_replace('/\s+/', ' ', trim($line)),
                ];
            }
        }

        usort($found, fn ($a, $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return $found;
    }

    /**
     * SAFE, or not. The classifier the whole census rests on, applied to a single statement so
     * that the load-bearing case below can hand it a string the repository does not contain.
     */
    private function classify(string $statement): ?string
    {
        if (str_contains($statement, self::PREDICATE)) {
            return 'tier 1: routed through ' . self::PREDICATE;
        }

        foreach (self::CLASSIFIED as $fragment => $reason) {
            if (str_contains($statement, (string) preg_replace('/\s+/', ' ', $fragment))) {
                return 'tier 2: ' . $reason;
            }
        }

        return null;
    }

    /**
     * PREMISE, AND IT IS THE ONE THAT MAKES THE REST MEAN ANYTHING: the stripping is load-bearing.
     *
     * `app/` carries a great deal of PROSE about this column -- this very family of fixes wrote
     * most of it, including the literal spelling `$order->delivery_id = $requests_data['method_id']`
     * inside two docblocks. A census that read comments would classify its own documentation, and
     * CLAUDE.md records that failing eight times in three syntaxes.
     */
    public function test_premise_the_comment_stripping_is_load_bearing(): void
    {
        $root = dirname(__DIR__, 3) . '/app';
        $raw = 0;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $raw += substr_count((string) file_get_contents($file->getPathname()), self::COLUMN);
        }

        $stripped = count($this->sites());

        $this->assertGreaterThan(0, $stripped, 'the census found no code sites at all, so it is measuring nothing');
        $this->assertGreaterThan(
            $stripped,
            $raw,
            'The raw occurrence count is not greater than the comment-stripped site count, which '
            . 'means either the prose about this column has gone or the stripper has stopped '
            . 'stripping. Either way the figures below are no longer the figures this class '
            . 'claims to measure.'
        );
    }

    /**
     * THE CENSUS. Default-deny: every code site is Tier 1 or declared, or this fails.
     */
    public function test_every_code_site_is_routed_through_the_predicate_or_declared_safe(): void
    {
        $unclassified = [];

        foreach ($this->sites() as $site) {
            if ($this->classify($site['statement']) === null) {
                $unclassified[] = $site['file'] . ':' . $site['line'] . '  ' . $site['statement'];
            }
        }

        $this->assertSame(
            [],
            $unclassified,
            "A SITE TOUCHES `orders.delivery_id` AND IS NEITHER ROUTED THROUGH\n"
            . "App\\Support\\Shipping\\OrderShippingMethod NOR DECLARED SAFE IN THIS CLASS.\n\n"
            . "This is not a style complaint. The sweep for this column missed a site three times,\n"
            . "the last two of which decided a delivery driver's commission off another tenant's\n"
            . "shipping method, in both directions (see OrderShippingMethod::methodForStore()).\n\n"
            . "If the new site RESOLVES A ROW from this column, route it through that class --\n"
            . "idForStore() to write, methodForStore() for shipping_methods, shippingClassForStore()\n"
            . "for shippings. If it does not resolve anything, add a fragment and a reason to\n"
            . "self::CLASSIFIED saying why. Do not widen the classifier to make this pass.\n\n"
            . "Unclassified:\n" . implode("\n", $unclassified)
        );
    }

    /**
     * AND THE CLASSIFIER REALLY IS DEFAULT-DENY, proved on spellings the repository does not
     * contain -- including the three shapes the real sweeps actually missed.
     *
     * Without this case the census above could be passing because its classifier says yes to
     * everything, which is how a safe-set census fails: the axis is inverted correctly and the
     * recognition is then keyed so loosely that nothing can fall outside it.
     */
    public function test_the_classifier_refuses_spellings_nobody_thought_of(): void
    {
        $mustBeRefused = [
            '$shippingMethod = ShippingMethod::find($order->delivery_id);'
                => 'the exact shape of the two live commission defects',
            '$Shipping = Shipping::find($this->delivery_id);'
                => 'the exact shape of the inert accessor defect',
            '$m = ShippingMethod::whereIn(\'id\', [$order->delivery_id])->get();'
                => 'a plural lookup, which no dangerous-spellings list would have held',
            '$row = DB::table(\'shipping_methods\')->find($order->delivery_id);'
                => 'a raw builder, below the model layer and below every global scope',
            '$sql = sprintf(\'select * from shipping_methods where id = %d\', $order->delivery_id);'
                => 'raw SQL built by sprintf, the spelling that defeated the concatenation census',
            '$method = $this->resolver($order->delivery_id);'
                => 'a bare variable handed to a helper, with no recognisable call shape at all',
        ];

        foreach ($mustBeRefused as $statement => $why) {
            $this->assertNull(
                $this->classify((string) preg_replace('/\s+/', ' ', $statement)),
                "The classifier accepted a statement it must refuse ({$why}):\n  {$statement}\n"
                . 'Default-deny has been lost, and the census above is now green for any new site.'
            );
        }

        // And the positive controls, so a classifier that refuses EVERYTHING cannot pass either.
        foreach ([
            '$order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($x, $y, \'site\');',
            '\'delivery_id\' => \'required\',',
        ] as $safe) {
            $this->assertNotNull(
                $this->classify((string) preg_replace('/\s+/', ' ', $safe)),
                "The classifier refused a statement that is genuinely safe:\n  {$safe}\n"
                . 'A census that refuses everything is as useless as one that accepts everything.'
            );
        }
    }

    /**
     * THE ONE DECLARED SITE THAT RESOLVES A ROW MUST STILL CARRY ITS OWN PREDICATE.
     *
     * `Order::order_detail()` looks up the order's shipping method by hand. Its `CLASSIFIED` entry
     * says it is safe *because* the statement also filters on `store_id`, and an entry that only
     * asserts a promise is the shape of ratchet this repository keeps finding passing for the
     * wrong reason. So the companion predicate is measured, inside the same statement rather than
     * anywhere in the file -- CLAUDE.md's "scope the search to the block" rule, after a mutation
     * survived an assertion made over a whole 7,000-line stylesheet.
     */
    public function test_the_one_hand_written_lookup_carries_its_own_store_predicate(): void
    {
        $code = $this->sourceWithoutComments('app/Models/Order.php');

        $statements = array_values(array_filter(
            preg_split('/;/', (string) preg_replace('/\s+/', ' ', $code)) ?: [],
            fn ($s) => str_contains((string) $s, "->where('id', \$order->delivery_id)")
        ));

        $this->assertCount(
            1,
            $statements,
            'Order.php no longer contains exactly one hand-written lookup on delivery_id. If it '
            . 'has gone, delete this case and its CLASSIFIED entry; if there are now two, the '
            . 'second needs OrderShippingMethod::methodForStore().'
        );

        $this->assertStringContainsString(
            "->where('store_id', \$order->store_id)",
            $statements[0],
            'THE HAND-WRITTEN SHIPPING-METHOD LOOKUP IN Order::order_detail() HAS LOST ITS STORE '
            . 'PREDICATE. ShippingMethod is absent from config/tenancy.php\'s scoped_models, so '
            . 'StoreScope::isActiveFor() short-circuits and this statement is the only thing '
            . 'keeping one tenant\'s method name out of another tenant\'s order payload -- which '
            . 'the merchant screen, the Flutter admin app and the shopper\'s storefront page all '
            . 'read. Route it through OrderShippingMethod::methodForStore() instead.'
        );
    }
}
