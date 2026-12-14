<?php

namespace Tests\Unit\Commerce;

use App\Models\ShippingZone;
use App\Support\Shipping\ShippingMethodKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-262` — THE RESOLVER'S OWN RULES, INCLUDING THE ONE THAT KEEPS IT PRICE-NEUTRAL.
 * =================================================================================================
 *
 * The HTTP doors are driven by `ShippingMethodKindIdentityTest`. This file pins the decisions
 * underneath them, and two of its cases are boundaries rather than behaviour:
 *
 *   * {@see test_the_legacy_map_recognises_exactly_the_names_the_platform_writes} — the legacy map
 *     must cover every option the zone form offers. A fifth option added to
 *     `ShippingZone::modules()` without a kind would be priced by the default arm, i.e. shipped
 *     free, and nothing else in the suite would say so.
 *
 *   * {@see test_the_legacy_map_contains_no_translated_name} — **this is owner decision I13 made
 *     executable.** Adding `'استلام من المتجر' => LOCAL_PICKUP` to the legacy map would make every
 *     existing Arabic-named row start charging its cost where it ships free today: a live,
 *     shopper-visible price change the standing rules reserve to the owner. It is a one-line edit
 *     that looks like completing the i18n fix, and it is not. The identity is DECLARED, never
 *     inferred from language.
 */
final class ShippingMethodKindTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    public function test_a_declared_identity_decides_whatever_the_name_says(): void
    {
        $this->assertSame(
            ShippingMethodKind::LOCAL_PICKUP,
            ShippingMethodKind::of((object) [
                'method_type' => ShippingMethodKind::LOCAL_PICKUP,
                'method_name' => 'Flat Rate',
            ]),
            'the declared identity must win over a name that says something else — otherwise a '
            . 'merchant could never rename a method at all'
        );
    }

    public function test_an_absent_identity_falls_back_to_the_legacy_name(): void
    {
        $this->assertSame(
            ShippingMethodKind::FLAT_RATE,
            ShippingMethodKind::of((object) ['method_type' => null, 'method_name' => 'Flat Rate']),
            'every row in production carries no identity, so the read-time map IS the behaviour for '
            . 'them'
        );
    }

    public function test_an_unrecognised_declared_identity_is_unknown_and_does_not_read_the_name(): void
    {
        $this->assertSame(
            ShippingMethodKind::UNKNOWN,
            ShippingMethodKind::of((object) [
                'method_type' => 'courier-of-some-kind',
                'method_name' => 'Local pickup',
            ]),
            'a typo in the identity column must not silently reinstate name-based pricing for '
            . 'exactly the rows that tried to avoid it'
        );
    }

    public function test_a_name_the_platform_never_wrote_is_unknown(): void
    {
        foreach (['استلام من المتجر', 'Standard', 'Express', '', '   ', 'Livraison'] as $name) {
            $this->assertSame(
                ShippingMethodKind::UNKNOWN,
                ShippingMethodKind::of((object) ['method_type' => null, 'method_name' => $name]),
                sprintf('%s must not be inferred to be any known kind', var_export($name, true))
            );
        }
    }

    /**
     * THE LEGACY NAME IS MATCHED BYTE FOR BYTE, AND THAT IS THE PRICE-NEUTRALITY GUARANTEE.
     *
     * The instinct is to fold and trim: `method_name` is `varchar(255)` under `utf8mb4_unicode_ci`
     * (read with `SHOW CREATE TABLE` on MariaDB 10.11, not off the migration), so the ENGINE treats
     * `'Local Pickup'` and `'local pickup'` as one value, and the driver-commission gate folds.
     *
     * **A first draft of the resolver did fold, and it was wrong in the direction that costs money.**
     * The two pricing doors compare with PHP's `==` on two strings — a byte comparison — so TODAY a
     * method named `'Local Pickup'` reaches the default arm and ships FREE on the web door. A folding
     * map routes it to the pickup arm and it starts being CHARGED: a live, shopper-visible price
     * change on rows nobody looked at, arriving as a side effect of a refactor and authorised by
     * nobody. Both directions are asserted here so the leniency cannot creep back in.
     */
    public function test_the_legacy_name_is_matched_byte_for_byte(): void
    {
        $this->assertSame(
            ShippingMethodKind::LOCAL_PICKUP,
            ShippingMethodKind::of((object) ['method_type' => null, 'method_name' => 'Local pickup']),
            'the exact literal the platform writes must resolve'
        );

        foreach (['Local Pickup', 'LOCAL PICKUP', '  local pickup  ', 'local pickup', 'Local  pickup'] as $variant) {
            $this->assertSame(
                ShippingMethodKind::UNKNOWN,
                ShippingMethodKind::of((object) ['method_type' => null, 'method_name' => $variant]),
                sprintf(
                    '%s was resolved to a kind. The web pricing door compares bytes, so this row '
                    . 'ships FREE today — resolving it starts charging a shopper, which is owner '
                    . 'decision I13 and is unanswered. A merchant who wants it charged declares '
                    . 'method_type; the map does not guess.',
                    var_export($variant, true)
                )
            );
        }
    }

    // --------------------------------------------- GAP-1421: the DRIVER-COMMISSION door's identity

    /**
     * THE EARNINGS-PRESERVATION ASSERTION, and the reason `ofForDriverCommission()` exists at all.
     *
     * Every commission fixture in this repository names its method `'Local Pickup'` — capital P —
     * so a byte-exact conversion of the two gates would have turned three test files red, and each
     * red case is a driver who is paid today. The accepted set is pinned here as exactly what
     * `strtolower(trim($name))` accepts: the gates' own expression, so "preserved" is measured
     * rather than argued.
     */
    public function test_the_commission_door_keeps_every_spelling_the_gates_paid_on(): void
    {
        foreach (['Local pickup', 'Local Pickup', 'LOCAL PICKUP', '  local pickup  ', 'local pickup'] as $paid) {
            $this->assertSame(
                ShippingMethodKind::LOCAL_PICKUP,
                ShippingMethodKind::ofForDriverCommission((object) ['method_type' => null, 'method_name' => $paid]),
                sprintf(
                    '%s is paid a commission today — strtolower(trim()) matched it in both gates. '
                    . 'Refusing it here CUTS a real driver\'s earnings, which is the one thing the '
                    . 'authorisation for GAP-1421 forbids.',
                    var_export($paid, true)
                )
            );
        }
    }

    /**
     * AND NOT ONE SPELLING MORE. `trim()` strips the ends, never the middle, so a doubled internal
     * space is unpaid today and stays unpaid — the boundary that distinguishes "preserve the gates'
     * acceptance set" from "be generally lenient about names".
     */
    public function test_the_commission_door_widens_nothing_beyond_that_set(): void
    {
        foreach (['Local  pickup', 'Localpickup', 'local-pickup', 'pickup', 'استلام من المتجر'] as $unpaid) {
            $this->assertSame(
                ShippingMethodKind::UNKNOWN,
                ShippingMethodKind::ofForDriverCommission((object) ['method_type' => null, 'method_name' => $unpaid]),
                sprintf(
                    '%s pays NOTHING today. Resolving it here STARTS a commission on a row nobody '
                    . 'looked at, which is the direction GAP-1421 and owner decision I13 both '
                    . 'reserve. A merchant who wants it paid declares method_type.',
                    var_export($unpaid, true)
                )
            );
        }
    }

    /**
     * THE ONE BEHAVIOUR CHANGE, ASSERTED RATHER THAN BURIED IN A DOCBLOCK.
     *
     * A row that DECLARES itself a local pickup is paid from now on whatever it is called. The two
     * pricing doors already read that column, so this store's shopper IS charged the pickup cost
     * today while its driver is paid 0.00 on the same order — the inconsistency with a victim, not
     * a tidiness argument. Forward-only: both gates compute at assignment time.
     */
    public function test_a_declared_pickup_is_paid_whatever_language_it_is_named_in(): void
    {
        $arabicDeclaredPickup = (object) [
            'method_type' => ShippingMethodKind::LOCAL_PICKUP,
            'method_name' => 'استلام من المتجر',
        ];

        $this->assertSame(
            ShippingMethodKind::LOCAL_PICKUP,
            ShippingMethodKind::ofForDriverCommission($arabicDeclaredPickup),
            'a declared pickup must pay the driver — this is the authorised commission policy '
            . 'applied to the identity the shopper was actually charged under'
        );

        $this->assertSame(
            ShippingMethodKind::of($arabicDeclaredPickup),
            ShippingMethodKind::ofForDriverCommission($arabicDeclaredPickup),
            'and it must be the SAME identity the pricing doors read. That agreement is the whole '
            . 'of what GAP-1421 asked for; if these two ever disagree on a DECLARED row, the '
            . 'shopper is charged under one identity and the driver paid under another.'
        );
    }

    /**
     * THE TWO ENTRY POINTS DISAGREE ON A CASE VARIANT, DELIBERATELY — pinned so that nobody
     * "simplifies" one into the other.
     *
     * Collapsing them in either direction moves money: `of()` becoming lenient starts CHARGING
     * shoppers on rows that ship free (owner decision I13, unanswered), and
     * `ofForDriverCommission()` becoming byte-exact stops PAYING drivers who are paid today.
     */
    public function test_the_pricing_identity_and_the_commission_identity_deliberately_disagree(): void
    {
        $caseVariant = (object) ['method_type' => null, 'method_name' => 'Local Pickup'];

        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of($caseVariant),
            'the PRICING identity is byte-exact and must stay so: resolving this charges a shopper');

        $this->assertSame(ShippingMethodKind::LOCAL_PICKUP, ShippingMethodKind::ofForDriverCommission($caseVariant),
            'the COMMISSION identity is lenient and must stay so: refusing this unpays a driver');
    }

    /** An unrecognised declared identity is a fact about the row at this door too, not a hint. */
    public function test_the_commission_door_does_not_fall_back_to_the_name_of_a_declared_row(): void
    {
        $this->assertSame(
            ShippingMethodKind::UNKNOWN,
            ShippingMethodKind::ofForDriverCommission(
                (object) ['method_type' => 'courier_whatever', 'method_name' => 'Local Pickup']
            ),
            'a row carrying an identity this application does not know must not be re-read as free '
            . 'text — that reintroduces GAP-262 for exactly the rows that tried to avoid it'
        );
    }

    /** A `stdClass` decoded from JSON may simply not carry the property, and that is not a warning. */
    public function test_a_payload_missing_both_keys_is_unknown_rather_than_an_error(): void
    {
        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of((object) []));
        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of([]));
        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of(null));
        $this->assertSame(ShippingMethodKind::UNKNOWN, ShippingMethodKind::of('Local pickup'),
            'a bare string is not a method; answering LOCAL_PICKUP for one would mean the resolver '
            . 'accepts a name where it asks for a row');
    }

    /**
     * THE LEGACY MAP MUST COVER EVERY OPTION THE ZONE FORM OFFERS — in both directions.
     *
     * A fifth option added to `ShippingZone::modules()` with no kind of its own resolves as UNKNOWN
     * and is therefore quoted FREE by the web door. That is a price, and no HTTP test would name it.
     */
    public function test_the_legacy_map_recognises_exactly_the_names_the_platform_writes(): void
    {
        foreach (array_keys(ShippingZone::modules()) as $offered) {
            $this->assertNotNull(
                ShippingMethodKind::fromLegacyName($offered),
                sprintf(
                    'the zone form offers %s and ShippingMethodKind does not know it, so a merchant '
                    . 'selecting it gets the default arm — free on the web door. Give it a kind.',
                    var_export($offered, true)
                )
            );
        }

        $this->assertSame(
            ['Delivery Syria', 'Flat Rate', 'Free shipping', 'Local pickup'],
            array_map(
                static fn (string $kind): ?string => ShippingMethodKind::canonicalName($kind),
                ShippingMethodKind::declaredKinds()
            ),
            'and no kind exists that the form cannot produce: an unreachable kind is a decision '
            . 'nobody can take through the product'
        );
    }

    /**
     * OWNER DECISION **I13**, MADE EXECUTABLE. See the class docblock.
     *
     * Read off the SOURCE with comments stripped, because this file's own prose quotes the very
     * string it forbids — CLAUDE.md records a census satisfied by a docblock eight times.
     */
    public function test_the_legacy_map_contains_no_translated_name(): void
    {
        $source = $this->sourceWithoutComments('app/Support/Shipping/ShippingMethodKind.php');

        $this->assertSame(
            1,
            preg_match('/private const LEGACY_NAMES = \[(.*?)\];/s', $source, $matches),
            'the legacy map was renamed or restructured; re-read this boundary rather than '
            . 'deleting the case'
        );

        $this->assertSame(
            0,
            preg_match('/[^\x00-\x7F]/', $matches[1]),
            'a non-ASCII name was added to the legacy map. That makes an existing row in that '
            . 'language START CHARGING where it ships free today — a live, shopper-visible price '
            . 'change, which is owner decision I13 (docs/development/OWNER-DECISION-PACKAGE.md) and '
            . 'is unanswered. The kind is DECLARED on the row, never inferred from the words in a '
            . 'name. Do not relax this case to land the one-line edit it is here to stop.'
        );
    }

    /**
     * THE WRITE HELPERS RECORD A KIND ONLY WHEN THERE IS ONE TO RECORD.
     *
     * The negative leg is the one that matters: a value the merchant typed must yield `[]`, so the
     * writer stores no identity rather than a guessed one.
     */
    public function test_the_write_helpers_never_guess_an_identity(): void
    {
        ShippingMethodKind::forget();

        $this->assertSame(
            [ShippingMethodKind::COLUMN => ShippingMethodKind::LOCAL_PICKUP],
            ShippingMethodKind::identityForPostedValue('Local pickup')
        );

        foreach (['استلام من المتجر', 'Standard', '', null] as $typed) {
            $this->assertSame([], ShippingMethodKind::identityForPostedValue($typed), sprintf(
                'the writer guessed a kind for %s. The system does not know what a merchant\'s own '
                . 'words mean and must store nothing.', var_export($typed, true)
            ));
        }

        $this->assertSame(
            [ShippingMethodKind::COLUMN => ShippingMethodKind::DELIVERY_SYRIA],
            ShippingMethodKind::identityFor(ShippingMethodKind::DELIVERY_SYRIA)
        );
        $this->assertSame([], ShippingMethodKind::identityFor('not-a-kind'));
        $this->assertSame([], ShippingMethodKind::identityFor(null));
    }

    /**
     * THE DELIVERY SYRIA DISPATCH GATE ADMITS A DECLARED IDENTITY **IN ADDITION TO** ITS NAME TEST.
     *
     * **A SOURCE PIN, AND IT SAYS SO, BECAUSE THE BEHAVIOUR CANNOT HONESTLY BE DRIVEN HERE.**
     * `PaymentService`'s Delivery Syria limb calls `webhook()`, which posts a parcel to the live
     * Delivery Syria tunnel. CLAUDE.md records that this container HAS outbound egress and that a
     * lane acting on a document which said otherwise really sent a fabricated credential to a live
     * payment provider. A test that drove this gate to its positive outcome would do the same thing
     * to a courier's API, so it is not written.
     *
     * What is asserted instead is the property the change rests on: BOTH tests are present, so the
     * limb is additive. Replacing the name test with the identity would stop dispatching for a row
     * named `' Delivery Syria'` — which the byte-exact legacy map does not resolve — and that is a
     * fulfilment regression. Comments are stripped, because this very docblock names both halves.
     */
    public function test_the_delivery_syria_dispatch_gate_is_additive_and_not_a_replacement(): void
    {
        $source = $this->sourceWithoutComments('app/Services/PaymentService.php');

        $this->assertStringContainsString(
            "trim((string) \$selectedShippingMethod->method_name) === 'Delivery Syria'",
            $source,
            'the original name test was REPLACED rather than added to. A method named '
            . "' Delivery Syria' with a stray space dispatches today and would stop: the legacy "
            . 'name map is byte-exact and does not resolve it.'
        );

        /* Whitespace collapsed: the limb is written over three lines, and a needle that depends on
           the wrapping would go stale on the next reformat. */
        $collapsed = (string) preg_replace('/\s+/', ' ', $source);

        $this->assertStringContainsString(
            'ShippingMethodKind::fromDeclaredType( $selectedShippingMethod->method_type ) '
            . '=== \App\Support\Shipping\ShippingMethodKind::DELIVERY_SYRIA',
            $collapsed,
            'a method DECLARED delivery_syria is priced as carriage by '
            . 'CartController::get_shipping_method() and must also have a parcel created, or this '
            . 'slice introduces an order that charges for a delivery nobody was asked to make.'
        );
    }

    /**
     * THE RESIDUAL CENSUS IS ACCURATE, IN BOTH DIRECTIONS.
     *
     * `ShippingMethodKind`'s own docblock states that ELEVEN sites in `app/` still compare
     * `method_name` to a literal, and names which. CLAUDE.md's standing rule is that **a duplicated
     * figure is only safe if something checks it** — eleven docblocks once carried a stale
     * model-caching figure that nothing asserted. This is that check.
     *
     * Both directions matter. A site REMOVED without the docblock being updated leaves a reader
     * hunting a fixed defect; a site ADDED is a new copy of GAP-262 arriving silently, in a family
     * whose whole lesson is that the siblings do not get looked at.
     *
     * Comments are stripped with the tokenizer, because this project has been bitten eight times by
     * a census a docblock could satisfy — and this very file, and the class it measures, both quote
     * the strings being counted.
     */
    public function test_the_residual_name_comparison_census_is_accurate(): void
    {
        $found = [];

        foreach ($this->appPhpFiles() as $file) {
            $relative = ltrim(str_replace(dirname(__DIR__, 3), '', $file), '/');

            foreach (explode("\n", $this->sourceWithoutComments($relative)) as $line) {
                if (preg_match('/method_name[^\n]{0,24}(===?|!==?)\s*["\']/', $line) === 1
                    || preg_match('/["\'][^"\']*["\']\s*(===?|!==?)[^\n]{0,24}method_name/', $line) === 1) {
                    $found[$relative] = ($found[$relative] ?? 0) + 1;
                }
            }
        }

        ksort($found);

        $this->assertSame([
            'app/Http/Controllers/CartController.php' => 8,
            'app/Services/PaymentService.php' => 1,
        ], $found, "the set of sites still deciding something from a shipping method's NAME has "
            . "changed. If one was removed, update ShippingMethodKind's residual paragraph with it. "
            . 'If one was ADDED, it is a new copy of GAP-262 — route it through '
            . 'ShippingMethodKind::of() instead, and read that paragraph on why the eight in '
            . 'get_shipping_data() were left. THE TWO DRIVER-COMMISSION GATES WERE CONVERTED under '
            . 'GAP-1421 on 2026-12-14 and must not come back: they ask '
            . 'ShippingMethodKind::ofForDriverCommission() now, and a name literal reappearing in '
            . 'either file is a driver-payment regression.');

        $this->assertSame(9, array_sum($found),
            'and the total the class docblock states is nine');
    }

    /** Every first-party PHP file under `app/`. */
    private function appPhpFiles(): array
    {
        $files = [];
        $root = dirname(__DIR__, 3) . '/app';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        $this->assertGreaterThan(300, count($files),
            'premise: the scan found almost no files, so the census above would pass vacuously');

        sort($files);

        return $files;
    }

    /** The display name translates a canonical name and leaves a merchant's own text alone. */
    public function test_the_display_name_translates_only_a_canonical_name(): void
    {
        $this->assertSame(
            (string) __('Local pickup'),
            ShippingMethodKind::displayName((object) ['method_name' => 'Local pickup'])
        );

        foreach (['استلام من المتجر', 'Standard', 'Yes', 'Name'] as $own) {
            $this->assertSame(
                $own,
                ShippingMethodKind::displayName((object) ['method_name' => $own]),
                sprintf(
                    '%s is the merchant\'s own text and must be returned verbatim. Passing it '
                    . 'through __() would translate a name that happens to collide with a '
                    . 'translation key.', var_export($own, true)
                )
            );
        }
    }
}
