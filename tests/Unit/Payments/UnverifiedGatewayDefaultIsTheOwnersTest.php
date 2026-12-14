<?php

namespace Tests\Unit\Payments;

use App\Services\PaymentVerificationService;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `Pending` WITH NO VERIFICATION RECORD IS THE OWNER'S DECISION, NOT A GAP — AND THE POPULATION
 * IT COVERS IS 43 OF 52 PAYMENT TYPES.
 * =================================================================================================
 *
 * **THE POPULATION MOVED 44 -> 43 ON 2026-12-14, BY AN OWNER DECISION AND NOT BY AN EDIT.** `paypal`
 * gained a `recordVerification()` producer with `GAP-483`: the storefront leg created a PayPal order
 * with `intent: CAPTURE` and **never captured it**, so the shopper was never charged, and the
 * capture now runs in `PaymentController::getProductStatus()` gated on the store's own `paypal_mode`
 * being `sandbox`. The ruling, verbatim: *"Complete PayPal capture safely in sandbox; keep
 * unverified production payment functionality disabled."* That is the decision this file's producer
 * census demands beside any enrolment — a *completed* capture is a verified payment, which is the
 * one thing the Phase 01 directive quoted below has never forbidden being recorded as `Paid`.
 * Everything else about the figures is unchanged, and `phonepe` and `tap` are still in the
 * unverified population, which is what refutes `P4-F052`'s status half.
 *
 * ONE MEASUREMENT, FOUR FINDINGS. `P4-F047`, `P4-F050`, `P4-F052` and `P4-F053` all rest on the same
 * unstated premise: that an order left `Pending` after a gateway return is a defect. `P4-F052`'s own
 * reviewer suspected otherwise — *"it is the accepted default for ~45 gateways"* — and that suspicion
 * is correct. This file measures it exactly, because an approximate population is what let four
 * separate rows read a deliberate design as four separate omissions.
 *
 * THE DECISION, QUOTED WHERE IT LIVES (`PaymentVerificationService::ENFORCED_PAYMENT_TYPES`'s own
 * docblock, Phase 01 final execution directive): *"Any unverified gateway payment must remain
 * Pending, never Paid. Do not create a falsely paid order, and preserve a safe reconciliation path
 * for customers who may have been charged."*
 *
 * So `resolveOrderPaymentStatus()` returning `Pending` for a gateway with no record is the directive
 * being obeyed. The order is still written — that IS the reconciliation path — no wallet is
 * credited, and the `Log::warning` on that branch is the queue a human works from.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE REMEDY THREE OF THOSE ROWS PROPOSE WOULD CHANGE NOTHING. THAT IS THE SECOND MEASUREMENT.
 * -------------------------------------------------------------------------------------------------
 *
 * `P4-F052` asks to *"enrol 'phonepe' and 'tap' in ENFORCED_PAYMENT_TYPES"*. That list does not
 * decide whether a type may be `Paid` — its own docblock says so in capitals, and the code agrees:
 * a type that is ABSENT from the list and has a matching record is `Paid` at once, while a type
 * that is PRESENT has its captured amount reconciled against the order total as well. **Membership
 * makes a gateway stricter, not payable.** What makes a type payable is a `recordVerification()`
 * producer, and there are exactly five in the whole application.
 *
 * So enrolling PhonePe and Tap with no producer leaves them `Pending`, and enrolling them *with* a
 * producer would be a money change — it decides when a payment is considered received and therefore
 * when a merchant's wallet is credited — which this lane does not make. Both halves are asserted
 * below, in both directions, because an inert remedy that reads as a fix is worse than no remedy.
 *
 * WHAT IS LEFT OF `P4-F052` AFTER THIS. Not the payment status, which is correct. Only that PhonePe's
 * and Tap's blocks make outbound provider calls whose answers are discarded — wasted work and a
 * missed opportunity to enrol them, not a wrong order. And its own reviewer records why enrolling
 * Tap would be unsafe today: Tap's check is against a caller-supplied `tap_id` with no comparison to
 * the stored amount or nonce, so recording it would convert a safe `Pending` into a forgeable
 * `Paid`. A refutation of the status claim is therefore the disposition, and the enrolment is an
 * owner question.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A UNIT TEST
 * -------------------------------------------------------------------------------------------------
 *
 * `tests/Feature/Commerce/UnverifiedGatewayStaysPendingTest` already pins the MECHANISM — a record
 * produces `Paid`, no record produces `Pending` — through the order writer. Nothing pins the
 * POPULATION or the misreading, and both are source facts that need no database: the figures come
 * from `getValidPaymentTypes()`, the two constants and a comment-stripped census of
 * `recordVerification()` call sites, and the two directional cases drive
 * `resolveOrderPaymentStatus()` itself.
 */
final class UnverifiedGatewayDefaultIsTheOwnersTest extends TestCase
{
    use StripsSourceComments;

    /**
     * THE FIVE TYPES THAT CAN BE `Paid`, each because some handler calls `recordVerification()` with
     * that literal. Enumerated so the census below can be asserted in BOTH directions: a new
     * producer fails this file, which is the point — adding one decides when money is considered
     * received, and that is not a change to make quietly.
     *
     * `'paypal'` JOINED 2026-12-14 WITH THE CAPTURE THAT MAKES IT TRUE — `GAP-483`, and it arrived
     * with the decision this constant's own failure message asks for rather than as an incidental
     * edit. Before it, the storefront leg created a PayPal order with `intent: CAPTURE` and never
     * captured it, so a `paypal` order was `Pending` because **nobody had been charged** — not
     * because a capture had gone unrecorded. The producer is
     * `PaymentController::getProductStatus()`'s `paypal` arm, it only runs when the store's own
     * `paypal_mode` setting is `sandbox`, and `'paypal'` is enrolled in `ENFORCED_PAYMENT_TYPES` in
     * the same change so the recorded capture is reconciled against the order total.
     */
    private const PRODUCERS = ['authorizenet', 'khalti', 'nmi', 'paymera', 'paypal'];

    /** Not gateways: COD has its own state machine, and these three settle off-platform. */
    private const NOT_A_GATEWAY = ['cod', 'bank_transfer', 'whatsapp', 'telegram'];

    /** @return list<string> the payment types the storefront checkout will accept */
    private function acceptedPaymentTypes(): array
    {
        $method = new ReflectionMethod(\App\Http\Controllers\PaymentController::class, 'getValidPaymentTypes');
        $method->setAccessible(true);

        return $method->invoke(
            (new \ReflectionClass(\App\Http\Controllers\PaymentController::class))->newInstanceWithoutConstructor()
        );
    }

    /**
     * Every `recordVerification()` call in `app/`, with its payment-type literal — PHP comments
     * stripped first.
     *
     * COMMENTS STRIPPED BECAUSE THIS CENSUS WOULD OTHERWISE READ PROSE ABOUT ITSELF. Measured while
     * writing this file: an unstripped grep reported `PaiementProPaymentController` as a producer,
     * on the strength of a docblock describing a shape that was REMOVED, and
     * `PaymentVerificationService` as one on the strength of its own documentation. CLAUDE.md
     * records eight instances of that failure mode; this is one more, and it would have inflated
     * the producer count by two in the direction that makes the finding look right.
     *
     * @return array<string, list<string>> file => the literals it passes
     */
    private function producerCensus(): array
    {
        $found = [];

        foreach ($this->phpFilesUnder(app_path()) as $file) {
            $code = $this->sourceWithoutComments($file);

            if (! str_contains($code, 'recordVerification(')) {
                continue;
            }

            /* The service DEFINES the method; it is not one of its callers. */
            if (str_ends_with($file, 'PaymentVerificationService.php')) {
                continue;
            }

            preg_match_all("/recordVerification\(\s*'([a-z_]+)'/", $code, $m);

            $relative = str_replace(base_path() . '/', '', $file);
            $found[$relative] = array_values(array_unique($m[1]));
        }

        return $found;
    }

    /** @return list<string> */
    private function phpFilesUnder(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));

        foreach ($it as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    // =============================================================================================
    //  THE POPULATION
    // =============================================================================================

    #[Test]
    public function test_exactly_five_payment_types_have_a_verification_producer(): void
    {
        $census = $this->producerCensus();

        $types = [];
        foreach ($census as $literals) {
            foreach ($literals as $literal) {
                $types[$literal] = true;
            }
        }
        $types = array_keys($types);
        sort($types);

        $this->assertSame(self::PRODUCERS, $types, sprintf(
            "The set of payment types that can be recorded Paid has changed.\n\n"
            . "Census (comments stripped):\n  %s\n\n"
            . 'Adding a producer decides WHEN A PAYMENT IS CONSIDERED RECEIVED, and therefore when a '
            . "merchant's wallet is credited. That is an owner decision, so it may not arrive as an "
            . 'incidental edit — if this file is red because a gateway was enrolled, the enrolment '
            . 'needs the decision recorded beside it.',
            implode("\n  ", array_map(
                fn ($f, $l) => $f . ' -> ' . implode(', ', $l),
                array_keys($census),
                array_values($census)
            ))
        ));
    }

    /**
     * THE EXACT FIGURE, because `P4-F052` says "~45" and `P4-F047` says "~38" and the two cannot
     * both be right about the same population. 52 accepted types, four of which are not gateways,
     * five of which have a producer.
     *
     * THE METHOD NAME MOVED WITH THE FIGURE (`forty_four` -> `forty_three`, 2026-12-14, `GAP-483`),
     * because a name asserting one number while the body asserts another is this project's
     * most-repeated documentary defect: `CLAUDE.md` §3 records eleven docblocks carrying a stale
     * model-caching figure that nothing checked. Update the copy or delete it; never leave it.
     */
    #[Test]
    public function test_forty_three_gateway_types_are_pending_by_the_owners_decision(): void
    {
        $accepted = $this->acceptedPaymentTypes();

        $this->assertCount(52, $accepted,
            'the accepted payment-type list has changed size, so the arithmetic below is stale. '
            . 'Re-measure rather than adjusting the expected figure.');

        $gateways = array_values(array_filter(
            $accepted,
            fn ($type) => ! in_array(strtolower(trim($type)), self::NOT_A_GATEWAY, true)
        ));

        $this->assertCount(48, $gateways,
            'the non-gateway set has changed. `cod` has its own state machine and bank_transfer, '
            . 'whatsapp and telegram settle off-platform by arrangement; anything else belongs in '
            . 'the gateway population.');

        $payable = array_values(array_filter(
            $gateways,
            fn ($type) => in_array(strtolower(trim($type)), self::PRODUCERS, true)
        ));

        $this->assertCount(5, $payable,
            'the payable gateway set has changed; see the producer census case above.');

        $this->assertSame(43, count($gateways) - count($payable),
            'THE POPULATION FIGURE HAS MOVED. 43 of the 52 payment types this checkout accepts are '
            . 'gateways with no verification producer, so an order paid through one of them is '
            . '`Pending` by the owner\'s Phase 01 directive — not by omission. PhonePe and Tap are '
            . 'two of the 44, which is what refutes the status half of `P4-F052`.');
    }

    /** The two it names are really in that population, asserted by name rather than by arithmetic. */
    #[Test]
    public function test_phonepe_and_tap_are_two_of_them(): void
    {
        $accepted = array_map(fn ($t) => strtolower(trim($t)), $this->acceptedPaymentTypes());

        foreach (['phonepe', 'tap'] as $type) {
            $this->assertContains($type, $accepted, "premise: the checkout no longer accepts {$type}.");
            $this->assertNotContains($type, self::PRODUCERS,
                "{$type} now has a verification producer, so the status half of `P4-F052` is no "
                . 'longer refuted and the enrolment question has been answered by somebody. Find '
                . 'the owner decision before trusting this file.');
        }
    }

    // =============================================================================================
    //  THE MISREADING, IN BOTH DIRECTIONS
    // =============================================================================================

    /**
     * ENROLMENT WITHOUT A PRODUCER IS INERT. This is the case that refutes `P4-F052`'s stated
     * remedy: `phonepe` is driven exactly as an enrolled type would be — no record — and the answer
     * is `Pending` either way.
     */
    #[Test]
    public function test_a_gateway_with_no_record_is_pending_whether_or_not_it_is_enrolled(): void
    {
        $service = app(PaymentVerificationService::class);

        foreach (['phonepe', 'tap', 'paymera', 'nmi', 'khalti'] as $type) {
            $this->assertSame(
                PaymentVerificationService::STATUS_PENDING,
                $service->resolveOrderPaymentStatus($type, null, '100.00', 'unit-test', 'nonce-1'),
                sprintf(
                    'a %s payment with NO verification record was not Pending. `%s` is in '
                    . 'ENFORCED_PAYMENT_TYPES: %s — and it makes no difference, which is the point. '
                    . 'The list reconciles AMOUNTS; what decides payable is a producer.',
                    $type,
                    $type,
                    in_array($type, PaymentVerificationService::ENFORCED_PAYMENT_TYPES, true) ? 'yes' : 'no'
                )
            );
        }
    }

    /**
     * AND THE OTHER DIRECTION, which is what makes the first one a measurement rather than a
     * tautology: a type that is NOT enrolled but DOES carry a matching record is `Paid` at once.
     * So the list cannot be read as a permission list in either direction.
     */
    #[Test]
    public function test_an_unenrolled_gateway_with_a_matching_record_is_paid_at_once(): void
    {
        $service = app(PaymentVerificationService::class);

        $this->assertNotContains('phonepe', PaymentVerificationService::ENFORCED_PAYMENT_TYPES,
            'premise: phonepe is now enrolled, so this case no longer drives an UNENROLLED type.');

        $status = $service->resolveOrderPaymentStatus(
            'phonepe',
            ['payment_type' => 'phonepe', 'amount' => '1.00', 'checkout_nonce' => 'nonce-1'],
            '100.00',
            'unit-test',
            'nonce-1'
        );

        $this->assertSame(PaymentVerificationService::STATUS_PAID, $status,
            'an unenrolled gateway carrying a matching verification record was not Paid. If this '
            . 'is now Pending, the default has been tightened for every one of the 44 and that is a '
            . 'far larger change than any of these four findings asked for.');

        /*
         * AND THE PRICE OF NOT BEING ENROLLED, stated where somebody will see it: the record said
         * 1.00 against an order total of 100.00 and the answer was still Paid, because only an
         * ENROLLED type has its amount reconciled. That is the real content of `P4-F052`'s remedy
         * and the real reason enrolling PhonePe and Tap is worth doing — once a producer exists and
         * is bound to the stored checkout.
         */
        $this->assertSame(
            PaymentVerificationService::STATUS_PENDING,
            $service->resolveOrderPaymentStatus(
                'paymera',
                ['payment_type' => 'paymera', 'amount' => '1.00', 'checkout_nonce' => 'nonce-1'],
                '100.00',
                'unit-test',
                'nonce-1'
            ),
            'an ENROLLED type was marked Paid on a record for the wrong amount, so the amount '
            . 'reconciliation that enrolment buys is not happening — which would make the list '
            . 'decorative and the distinction this file documents false.'
        );
    }

    /**
     * THE DECISION IS QUOTED IN THE CODE, so a reader who finds a `Pending` order can see why
     * without this test. If that text goes, the next reader meets 44 unexplained Pendings.
     */
    #[Test]
    public function test_the_owner_decision_is_recorded_where_the_default_is_implemented(): void
    {
        /*
         * NORMALISED FIRST, because the quotation is WRAPPED across comment lines and a plain
         * substring search missed it — measured: this case failed against a file that quotes the
         * directive twice. A census over source has to read the source the way a human does, with
         * the comment asterisks and the line breaks collapsed, or it reports an absence that is
         * only a line wrap.
         */
        $source = (string) preg_replace(
            '/\s+/',
            ' ',
            (string) preg_replace(
                '/^\s*\*\s?/m',
                '',
                (string) file_get_contents(app_path('Services/PaymentVerificationService.php'))
            )
        );

        /*
         * COUNTED, NOT MERELY FOUND, AND A MUTATION IS WHY. The directive is quoted TWICE in this
         * file — once on `ENFORCED_PAYMENT_TYPES` to say what that list is NOT, and once on the
         * `$verification === null` branch that implements it. A `assertStringContainsString` SURVIVED
         * the mutation that removed the first copy, because the second satisfied it: measured, not
         * reasoned. Each quotation answers a different reader's question, so losing either one is
         * the loss this case is about.
         */
        $this->assertSame(
            2,
            substr_count($source, 'Any unverified gateway payment must remain Pending, never Paid'),
            'the Phase 01 directive is quoted a different number of times in the service that '
            . 'implements it. There are two places a reader needs it: on `ENFORCED_PAYMENT_TYPES`, '
            . 'to learn that the list is not a permission list, and on the no-record branch that '
            . 'returns Pending. Four Phase 04 findings were raised against this behaviour by '
            . 'readers who could not see the decision; losing either quotation invites a fifth.'
        );
    }
}
