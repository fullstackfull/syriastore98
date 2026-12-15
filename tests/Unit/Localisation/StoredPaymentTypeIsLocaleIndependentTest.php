<?php

namespace Tests\Unit\Localisation;

use App\Services\Payments\Refunds\RefundDriverRegistry;
use Tests\Support\Commerce\PaymentTypeColumnWrites;
use Tests\TestCase;

/**
 * A STORED `payment_type` IS AN IDENTIFIER, NOT A LABEL — so no write of that column may depend on
 * whichever language the buyer happened to be using.
 * =================================================================================================
 *
 * THE HAZARD, MEASURED (2026-12-14). `__('Iyzipay')` under `ar` is `إيزباي`; under `ru`, `fr`, `es`,
 * `he`, `ja` and `zh` **every one** of the seven gateways that has a refund driver renders as a
 * translated word. Fifteen of the sixteen shipped locales change at least one. A column written
 * through the translator therefore holds a different identifier for every language the product is
 * sold in, and every reader that compares it against a literal is wrong in fifteen of them.
 *
 * =================================================================================================
 * WHICH TABLE — because this was reported against the wrong one, twice, and the second time it
 * reversed the severity
 * =================================================================================================
 *
 * **`orders.payment_type` IS NOT AFFECTED AND THE REFUND RAIL IS NOT BROKEN.** All 51 writes this
 * census finds target `plan_orders` (`new PlanOrder()` / `PlanOrder::create()`), the SaaS
 * subscription table. `orders.payment_type` is written only from the checkout dispatcher's own case
 * token, from a request value, or from a bare literal — `PaymentTypeColumnWrites::all()` reports
 * all 41 of those as locale-independent. `OrderRefund::order()` is
 * `hasOne(Order::class, 'id', 'order_id')`, so `RefundDriverRegistry` never sees a plan order, and
 * an Arabic-operating merchant's gateway refund resolves exactly as an English one does.
 * `test_a_translated_label_would_lose_the_refund_rail_which_is_why_orders_never_stores_one` holds
 * both halves of that: the registry really does fail on a translated label, AND nothing puts one in
 * front of it.
 *
 * `PaymentBrandNameTranslationTest`'s own docblock records this same misreading being made and
 * caught by independent review: *"That is wrong … both instantiate `new PlanOrder()` a few lines
 * above, as does every other `payment_type = __(...)` site in `app/`."* It is recorded here too
 * because a reader arriving from the refund rail needs to find the correction on the way in.
 *
 * =================================================================================================
 * WHAT IT DOES COST, WHICH IS REAL
 * =================================================================================================
 *
 * `plan_orders.payment_type` is compared against Latin literals by the platform operator's own
 * screens. F153 fixed two of the three comparisons in `plans/receipt.blade.php` and left the third;
 * `PlanReceiptLinkSurvivesTheBuyersLanguageTest` drives that one. Ledger row **F116** recorded the
 * whole family and judged that *"storing canonical literals going forward (as Paystack now does)
 * fixes new rows"* — which is this change, and `PaystackPaymentController::PAYMENT_TYPE` is the
 * shape it follows.
 *
 * **NO HISTORICAL ROW IS REWRITTEN.** The stored values are financial records and the F153 ruling is
 * explicit that the write side is corrected forward while the read side learns to recognise what it
 * finds. The existing read-side instruments —
 * `GuardsPlanActivation::planProviderTypeSpellings()` and `App\Payments\PlanPaymentType` — already
 * cover the replay guard and the two F153 comparisons, and they put the canonical spelling FIRST,
 * so a row written after this change costs one lookup.
 *
 * **AND A GENERAL READ-SIDE MAPPING IS MEASURABLY UNSAFE**, which is why this change does not add
 * one: see `test_a_general_read_side_mapping_back_to_a_gateway_is_ambiguous`.
 *
 * THE CHANGE IS A NO-OP FOR AN ENGLISH BUYER. Measured over all 43 keys these sites pass to the
 * translator: not one has an `en.json` value that differs from the key, so replacing the call with
 * the literal changes no stored value under `en`.
 * `test_the_canonical_literal_is_what_english_already_stored` pins that.
 */
class StoredPaymentTypeIsLocaleIndependentTest extends TestCase
{
    /**
     * The smallest number of column writes this census must find before its zero means anything.
     *
     * A scanner that finds nothing reads exactly like a codebase with nothing to find, which is
     * CLAUDE.md's "a census that stops looking at part of its subject". Deliberately a FLOOR and
     * not the exact total, so an ordinary new write does not have to edit this file — the figure
     * that is ratcheted exactly is the one that must stay at zero.
     */
    private const AT_LEAST_THIS_MANY_WRITES = 80;

    public function test_no_payment_type_column_write_depends_on_the_buyers_language(): void
    {
        $offenders = PaymentTypeColumnWrites::localeDependent(base_path());

        $this->assertSame(
            [],
            array_map(
                static fn ($write) => $write['file'] . ':' . $write['line'] . ' => ' . $write['expression'],
                $offenders
            ),
            'A `payment_type` column is written from an expression that can vary with the request '
            . 'locale, so the stored identifier is whatever language the buyer was using. Store the '
            . 'canonical literal, as `PaystackPaymentController::PAYMENT_TYPE` and '
            . '`MidtransController` do; do not rewrite historical rows.'
        );
    }

    /** ANTI-VACUITY: the scanner is looking at something. */
    public function test_the_census_is_not_vacuous(): void
    {
        $all = PaymentTypeColumnWrites::all(base_path());

        $this->assertGreaterThanOrEqual(
            self::AT_LEAST_THIS_MANY_WRITES,
            count($all),
            'The payment_type column-write census collapsed. A zero in the case above would then '
            . 'mean "the scanner found nothing", not "nothing is locale-dependent".'
        );

        // and it can still TELL THE TWO APART, proved on expressions rather than on the codebase.
        $this->assertTrue(PaymentTypeColumnWrites::isLocaleDependent("__('Iyzipay')"));
        $this->assertTrue(PaymentTypeColumnWrites::isLocaleDependent("trans('Iyzipay')"));
        $this->assertTrue(PaymentTypeColumnWrites::isLocaleDependent("sprintf(__('%s'), 'x')"));
        $this->assertTrue(PaymentTypeColumnWrites::isLocaleDependent("Lang::get('Iyzipay')"));
        $this->assertFalse(PaymentTypeColumnWrites::isLocaleDependent("'Iyzipay'"));
        $this->assertFalse(PaymentTypeColumnWrites::isLocaleDependent('self::PAYMENT_TYPE'));
        $this->assertFalse(PaymentTypeColumnWrites::isLocaleDependent("strtolower(trim(\$type))"));
        $this->assertFalse(PaymentTypeColumnWrites::isLocaleDependent('$request->payment_type'));
    }

    /**
     * BOTH HALVES OF THE REFUND-RAIL QUESTION. The registry genuinely cannot resolve a translated
     * label — and nothing stores one where it can see it.
     */
    public function test_a_translated_label_would_lose_the_refund_rail_which_is_why_orders_never_stores_one(): void
    {
        $registry = app(RefundDriverRegistry::class);

        app()->setLocale('en');
        $this->assertTrue($registry->supports(__('Iyzipay')), 'PREMISE: the rail resolves in English.');

        app()->setLocale('ar');
        $translated = __('Iyzipay');

        $this->assertNotSame('Iyzipay', $translated,
            'PREMISE: `ar` still translates this brand. If it no longer does, re-measure the whole '
            . 'docblock rather than deleting this case — fifteen other locales did too.');
        $this->assertFalse($registry->supports($translated));
        $this->assertNull($registry->for($translated));
        $this->assertSame(
            RefundDriverRegistry::NO_CONTRACT_AND_NO_REFERENCE,
            $registry->unsupportedReason($translated),
            'and the diagnostic blames the wrong thing — it reports no contract and no reference '
            . 'for a gateway that has both. That is what makes this hazard class expensive.'
        );

        // THE OTHER HALF: every locale-dependent write goes to the plan table, so the rail is safe.
        foreach (PaymentTypeColumnWrites::localeDependent(base_path()) as $write) {
            $this->fail(
                'A locale-dependent payment_type write exists at ' . $write['file'] . ':'
                . $write['line'] . '. Before trusting the refund rail, re-read WHICH TABLE it '
                . 'writes: a write to `orders` makes the registry measurements above a live defect.'
            );
        }

        $this->addToAssertionCount(1);
    }

    /** @dataProvider canonicalKeyProvider */
    public function test_the_canonical_literal_is_what_english_already_stored(string $key): void
    {
        app()->setLocale('en');

        $this->assertSame(
            $key,
            __($key),
            'en.json renders this key as something other than itself, so replacing the translator '
            . 'call with the literal would CHANGE what an English buyer stores. That is a data '
            . 'change rather than a hardening, and it needs an owner decision.'
        );
    }

    public static function canonicalKeyProvider(): array
    {
        $keys = [
            'Aamarpay', 'AuthorizeNet', 'Bank Transfer', 'Benefit', 'Braintree', 'Cashfree',
            'CinetPay', 'CoinGAte', 'Cybersource', 'DPO Pay', 'ESewa', 'FedPay', 'Flutterwave',
            'Iyzipay', 'Khalti', 'Manually', 'Midtrans', 'Mollie', 'MyFatoorah', 'Nepalste',
            'Paddle', 'Paiement Pro', 'PayFast', 'PayHere', 'PayTR', 'PayU', 'PAYPAL', 'Paynow',
            'Paystack', 'Paytabs', 'paytm', 'Phone Pe', 'PowerTranz', 'Razorpay', 'SSLCommerz',
            'Skrill', 'Sofort', 'Sspay', 'STRIPE', 'Tap', 'Toyyibpay', 'Xendit', 'yookassa',
        ];

        return array_combine($keys, array_map(static fn ($key) => [$key], $keys));
    }

    /**
     * WHY NO READ-SIDE MAPPING IS ADDED FOR THE HISTORICAL ROWS — measured, not assumed.
     *
     * A resolver from a stored (possibly translated) value back to a canonical gateway can only be
     * trusted if no two gateways ever rendered the same string. Swept over all 43 keys in all 16
     * shipped locales, folded for case and whitespace exactly as `PlanPaymentType::fold()` does:
     * **ten spellings are claimed by more than one gateway.** `子` is `STRIPE`, `CoinGAte`,
     * `Razorpay` AND `Sspay` under `zh`; `Zahlung` is `PayTR`, `PayU` and `PAYPAL` under `de`.
     *
     * So the general mapping is left to the owner, and F153's two types keep theirs — their
     * spelling sets are disjoint from everything else, which is the measurement that made that fix
     * safe and makes this one not. The case asserts the ambiguity is still there rather than
     * asserting a number, so a language-file edit that removes it says so instead of passing.
     */
    public function test_a_general_read_side_mapping_back_to_a_gateway_is_ambiguous(): void
    {
        $claims = [];

        foreach (self::canonicalKeyProvider() as [$key]) {
            foreach ($this->shippedLocales() as $locale) {
                $spelling = $this->fold((string) trans($key, [], $locale));

                if ($spelling === '') {
                    continue;
                }

                $claims[$spelling][$key] = true;
            }
        }

        $ambiguous = array_filter($claims, static fn ($byKey) => count($byKey) > 1);

        $this->assertNotEmpty(
            $ambiguous,
            'No stored spelling is claimed by two gateways any more, so a read-side resolver for '
            . 'the historical rows would now be unambiguous. That is a change in the evidence this '
            . 'decision rests on: re-read F116 and this docblock before leaving it to the owner.'
        );

        // Named explicitly, because "some collision exists" is weaker than the case this rests on.
        $this->assertArrayHasKey(
            $this->fold((string) trans('STRIPE', [], 'zh')),
            $ambiguous,
            'The Stripe arm is the one `PlanReceiptLinkSurvivesTheBuyersLanguageTest` drives, so '
            . 'the ambiguity that matters is Stripe\'s own.'
        );
    }

    /** @return list<string> */
    private function shippedLocales(): array
    {
        $locales = [];

        foreach ((array) glob(resource_path('lang/*.json')) as $file) {
            $name = basename((string) $file, '.json');

            if ($name !== 'language') {
                $locales[] = $name;
            }
        }

        sort($locales);

        $this->assertGreaterThan(10, count($locales), 'PREMISE: the locale sweep found almost no language files.');

        return $locales;
    }

    /** `PlanPaymentType::fold()`'s comparison, so this census asks the question that class asks. */
    private function fold(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }
}
