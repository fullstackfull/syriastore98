<?php

namespace App\Support\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SAAS-001 «الفواتير» — THE SUBSCRIPTION INVOICE, ISSUED FROM A SETTLED PAYMENT.
 * =================================================================================================
 *
 * `SAAS-001`'s invoicing limb was measured as NOT DELIVERED: a one-cell receipt fragment that
 * emitted the gateway's own hosted document, the merchant's uploaded bank slip, or a literal `-`,
 * and **zero** migrations naming an invoice — "so there is no number series, issuer identity, tax
 * treatment or line items". This class and `plan_invoices` are that record.
 *
 * -------------------------------------------------------------------------------------------------
 * A RAW `DB::table()` REPOSITORY AND NOT AN ELOQUENT MODEL, FOR TWO RECORDED REASONS.
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **Immutability is easier to hold than to document.** This class offers `issueFor()` and three
 *     readers. There is no `update`, no `save`, no mass-assignment surface and no observer, so a
 *     later caller cannot amend an issued document by accident. An invoice that changes after the
 *     fact is not an invoice.
 *  2. **`app/Models/` is a censused directory.** CLAUDE.md's model-caching paragraph is asserted
 *     against `glob('app/Models/*.php')` in both directions, so a new model there obliges an edit to
 *     an instruction file every lane shares. That is the second reason and not the first: the
 *     caching question would also have had to be answered, and the answer for a financial record is
 *     the one `AuditLog` already gives — not `Cachable`, because a stale read of a money record is
 *     the defect. A raw repository has no model layer to go stale.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY FIGURE COMES FROM THE PAYMENT RECORD, AND THE PERIOD COMES FROM THE EXISTING AUTHORITY.
 * -------------------------------------------------------------------------------------------------
 *
 * `plan_orders` holds `price` (what was charged), `discount_price` (what a plan coupon took off),
 * `coupon`, `price_currency`, `payment_type`, `payment_status` and `created_at`. The service period
 * is **not** computed here: `App\Support\Saas\PaidPeriod` already answers *"what did this payment
 * buy, and from when"*, measured from `plan_orders.created_at`, and is held to `User::assignPlan()`
 * by `PaidPeriodAgreesWithAssignPlanTest`. A second copy of that arithmetic on an invoice is the
 * duplicated-figure hazard this repository records at length, on a money path.
 *
 * `plan_orders.price` IS A FLOAT COLUMN (a MySQL `double`, measured on MariaDB 10.11 — see
 * `SAAS-007`'s withdrawn `FLOAT_PRECISION` caveat) and `plan_invoices` stores `DECIMAL(15,2)`. The
 * narrowing is deliberate and happens exactly once, at issue: an invoice quotes one exact figure,
 * and quoting it to two places is what makes the document a statement rather than a reading.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS DELIBERATELY *NOT* ON THE DOCUMENT.
 * -------------------------------------------------------------------------------------------------
 *
 * **NO TAX RATE AND NO REGISTRATION NUMBER.** The platform records neither; the `tax` tables in
 * this schema are the MERCHANT's, applied to shopper orders. `taxNote()` states the treatment as a
 * sentence — by default that no tax has been applied — because inventing a rate on a document a
 * merchant may file with an authority would be fabricating a legal fact. An owner who registers
 * supplies the real text through `settings.plan_invoice_tax_note`, which is an owner decision.
 *
 * **NO FIGURE IS ADDED ACROSS CURRENCIES, ever.** Each invoice is denominated in the currency its
 * payment was taken in, resolved through `CurrencySymbol::code()` — the project's single definition
 * of a currency code, and the one whose absence split one real currency into two on the platform
 * revenue screen (`SAAS-007`).
 *
 * -------------------------------------------------------------------------------------------------
 * TENANT ISOLATION IS THE READER'S JOB AND IS DONE HERE RATHER THAN AT THE CALLER.
 * -------------------------------------------------------------------------------------------------
 *
 * `forMerchant()` and `find()` both take the owner id and predicate on it. `find()` takes the
 * number AND the owner, so a merchant who guesses `SS-2026-000001` gets null rather than another
 * merchant's invoice — `plan_invoices` is not in `config/tenancy.php`'s `scoped_models` (it is not a
 * model at all), and CLAUDE.md records `null_tenant => 'open'` meaning an unresolved tenant adds no
 * predicate. There is nothing to rely on, so the predicate is explicit and it is in one place.
 *
 * An OPERATOR reader is a separate method, `forPlatform()`, so that "every invoice" can never be
 * reached by passing a falsy owner id to a merchant reader.
 */
final class SubscriptionInvoices
{
    /** The series prefix. Year-scoped; see the migration header. */
    public const PREFIX = 'SS';

    /** How many times a number collision is retried before the caller is told. */
    private const ALLOCATION_ATTEMPTS = 5;

    private function __construct()
    {
    }

    /**
     * Issue the invoice for a settled plan payment, or return the one already issued.
     *
     * IDEMPOTENT BY SCHEMA: `plan_invoices.plan_order_id` is unique, so a merchant refreshing their
     * billing page and a replayed gateway return both reach the existing row.
     *
     * RETURNS NULL RATHER THAN THROWING for a payment that is not invoiceable, because the caller
     * is a page render: a payment with no row, no owner, or a status that is not settled has no
     * invoice, and a billing screen must still render.
     *
     * @return array<string, mixed>|null
     */
    public static function issueFor(mixed $planOrderId): ?array
    {
        $id = filter_var($planOrderId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        $existing = DB::table('plan_invoices')->where('plan_order_id', $id)->first();

        if ($existing !== null) {
            return (array) $existing;
        }

        $order = PlanOrder::find($id);

        if ($order === null) {
            return null;
        }

        if (! self::isSettled($order->payment_status)) {
            return null;
        }

        $owner = User::find($order->user_id);

        if (! $owner instanceof User) {
            return null;
        }

        $row = self::compose($order, $owner);

        /*
         * THE UNIQUE INDEX IS THE RACE CONTROL AND THE RETRY IS THE RECOVERY.
         *
         * Two concurrent issues can compute the same `max + 1`. The second INSERT then violates
         * `number`'s unique index and throws, which is the correct outcome for an invoice series —
         * two documents sharing one number is unrecoverable, a failed insert is not. Each attempt
         * re-reads the high-water mark, so the retry converges. After the attempts are spent the
         * caller gets null and the page renders without an invoice rather than with a duplicate.
         *
         * `plan_order_id`'s unique index can also fire here, if a concurrent request issued the
         * same payment's invoice first. That is not a failure: the row that now exists is the
         * answer, so it is read back.
         */
        for ($attempt = 0; $attempt < self::ALLOCATION_ATTEMPTS; $attempt++) {
            $row['number'] = self::nextNumber((int) CarbonImmutable::now()->year);

            try {
                DB::table('plan_invoices')->insert($row);

                return (array) DB::table('plan_invoices')->where('plan_order_id', $id)->first();
            } catch (\Throwable $e) {
                $settled = DB::table('plan_invoices')->where('plan_order_id', $id)->first();

                if ($settled !== null) {
                    return (array) $settled;
                }

                /* Otherwise it was the number that collided: loop and re-read the mark. */
            }
        }

        return null;
    }

    /**
     * Issue invoices for every settled payment this merchant has made, and return them all.
     *
     * BACKFILL AND READ IN ONE CALL, deliberately. Every payment taken before this table existed
     * has no invoice, and a merchant opening their billing page should see the document for a
     * payment they made last year. Issuing is idempotent, so a page render is safe to repeat.
     *
     * @return list<array<string, mixed>>
     */
    public static function forMerchant(mixed $ownerId, bool $issueMissing = true): array
    {
        $id = filter_var($ownerId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return [];
        }

        if ($issueMissing) {
            $uninvoiced = DB::table('plan_orders')
                ->where('user_id', $id)
                ->whereNotIn('id', fn ($q) => $q->select('plan_order_id')->from('plan_invoices'))
                ->orderBy('id')
                ->pluck('id');

            foreach ($uninvoiced as $orderId) {
                self::issueFor($orderId);
            }
        }

        return DB::table('plan_invoices')
            ->where('user_id', $id)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
    }

    /**
     * One invoice, by its number, FOR THIS OWNER ONLY.
     *
     * The owner predicate is not optional and is not defaulted: see the class docblock.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $number, mixed $ownerId): ?array
    {
        $id = filter_var($ownerId, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0 || trim($number) === '') {
            return null;
        }

        $row = DB::table('plan_invoices')
            ->where('number', $number)
            ->where('user_id', $id)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Every invoice on the platform — THE OPERATOR READER.
     *
     * A separate method so that "every invoice" cannot be reached by passing a falsy owner id to a
     * merchant reader. The caller does the operator-first authorization; this only reads.
     *
     * @return list<array<string, mixed>>
     */
    public static function forPlatform(int $limit = 200): array
    {
        return DB::table('plan_invoices')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
    }

    /**
     * The next number in this year's series.
     *
     * The high-water mark is read from the numbers themselves rather than from a counter row,
     * because a counter is a second thing that can disagree with the documents. `LIKE 'SS-2026-%'`
     * then `max` over the suffix: the suffix is zero-padded to six digits, so lexical and numeric
     * order agree for the whole series and the comparison needs no cast.
     */
    public static function nextNumber(int $year): string
    {
        $prefix = self::PREFIX . '-' . $year . '-';

        $highest = DB::table('plan_invoices')
            ->where('number', 'like', $prefix . '%')
            ->orderByDesc('number')
            ->value('number');

        $next = 1;

        if (is_string($highest) && str_starts_with($highest, $prefix)) {
            $suffix = substr($highest, strlen($prefix));

            if (ctype_digit($suffix)) {
                $next = ((int) $suffix) + 1;
            }
        }

        return $prefix . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Is this payment status one the platform treats as money received?
     *
     * The same vocabulary `SaasRevenueFigures` reads, and the comparison is case-insensitive on the
     * trimmed value because 60-odd gateway controllers write this column and they do not agree on
     * capitalisation. An uninvoiceable status is not an error — a pending bank transfer simply has
     * no invoice yet, and will have one when it is approved.
     */
    public static function isSettled(mixed $status): bool
    {
        $word = strtolower(trim((string) $status));

        return in_array($word, ['paid', 'succeeded', 'success', 'approved', 'complete', 'completed'], true);
    }

    /**
     * The row to insert for a settled payment.
     *
     * @return array<string, mixed>
     */
    private static function compose(PlanOrder $order, User $owner): array
    {
        $plan = Plan::find($order->plan_id);

        $gross = round((float) ($order->price ?? 0), 2);
        $discount = round((float) ($order->discount_price ?? 0), 2);

        /*
         * `plan_orders.price` IS WHAT WAS CHARGED, NOT THE LIST PRICE.
         *
         * Measured in the gateway controllers: each writes `price` as the amount it actually took,
         * after any plan coupon, and `discount_price` as what the coupon removed. So the net is the
         * charge and the gross is the charge plus the discount — stating it the other way round
         * would make every coupon purchase's total disagree with the money that moved.
         */
        $net = $gross;
        $grossBeforeDiscount = round($gross + $discount, 2);

        $anchor = PaidPeriod::anchorFrom($order->created_at);
        $periodEnd = $anchor === null ? null : PaidPeriod::endsAt($plan, $anchor);

        $issuer = self::issuer();

        return [
            'number' => '',  /* allocated by the caller, which retries on collision */
            'plan_order_id' => (int) $order->id,
            'user_id' => (int) $owner->getKey(),
            'store_id' => $order->store_id === null ? null : (int) $order->store_id,
            'merchant_name' => self::clip((string) ($owner->name ?? ''), 191),
            'merchant_email' => self::clip((string) ($owner->email ?? ''), 191),
            'issuer_name' => self::clip($issuer['name'], 191),
            'issuer_detail' => $issuer['detail'],
            'plan_id' => $order->plan_id === null ? null : (int) $order->plan_id,
            'plan_name' => self::clip((string) ($order->plan_name ?? ($plan->name ?? '')), 191),
            'plan_duration' => $plan === null ? null : self::clip((string) $plan->duration, 32),
            'currency_code' => self::clip(self::currencyCode($order->price_currency), 10),
            'gross_amount' => $grossBeforeDiscount,
            'discount_amount' => $discount,
            'net_amount' => $net,
            'coupon_code' => self::couponCode($order),
            'period_start' => $anchor?->format('Y-m-d'),
            'period_end' => $periodEnd,
            'payment_type' => self::clip((string) ($order->payment_type ?? ''), 100) ?: null,
            'payment_status' => self::clip((string) ($order->payment_status ?? ''), 100) ?: null,
            /* NULL unless the owner has written one; see `configuredTaxNote()`. */
            'tax_note' => ($ssNote = self::configuredTaxNote()) === null ? null : self::clip($ssNote, 255),
            'issued_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
            'created_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
            'updated_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * The platform's own identity, as it is at the moment of issue.
     *
     * Read from the operator's settings, which is where the platform's own name already lives. A
     * blank falls back to the application name rather than to an empty document: an invoice with no
     * issuer is not an invoice, and `config('app.name')` is a real value every environment has.
     *
     * @return array{name: string, detail: string|null}
     */
    private static function issuer(): array
    {
        $settings = self::platformSettings();

        $name = trim((string) ($settings['company_name'] ?? ''));

        if ($name === '') {
            $name = trim((string) ($settings['site_title'] ?? ''));
        }

        if ($name === '') {
            $name = (string) config('app.name', 'Store Syria');
        }

        $detail = [];

        foreach (['company_address', 'company_city', 'company_country', 'company_email', 'company_telephone'] as $key) {
            $value = trim((string) ($settings[$key] ?? ''));

            if ($value !== '') {
                $detail[] = $value;
            }
        }

        return [
            'name' => $name,
            'detail' => $detail === [] ? null : implode(', ', $detail),
        ];
    }

    /**
     * THE OWNER'S OWN TAX SENTENCE, OR NULL. Never a rate; see the class docblock.
     *
     * NULL IS STORED WHEN NOTHING IS CONFIGURED, AND THAT IS A BILINGUAL DECISION RATHER THAN A
     * MISSING VALUE. Measured: storing the default sentence at issue froze it in whatever language
     * the request that triggered the issue happened to be in, so an Arabic merchant whose invoice
     * was first rendered by an English request read an English tax line forever — caught by
     * `MerchantSubscriptionScreenTest::test_the_invoice_renders_in_arabic`, which failed on exactly
     * that string while every other field read Arabic.
     *
     * So the two cases are stored differently on purpose:
     *
     *   nothing configured  -> NULL, and `noteFor()` renders the translated default per reader;
     *   a configured text   -> STORED VERBATIM, because a real tax sentence is a legal statement
     *                          the owner wrote and must not be re-worded, translated or re-rendered
     *                          from a key that could later change.
     */
    public static function configuredTaxNote(): ?string
    {
        $configured = trim((string) (self::platformSettings()['plan_invoice_tax_note'] ?? ''));

        return $configured === '' ? null : $configured;
    }

    /**
     * The tax sentence to show on an issued invoice, in the reader's language where it is ours.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function noteFor(array $invoice): string
    {
        $stored = trim((string) ($invoice['tax_note'] ?? ''));

        return $stored !== '' ? $stored : __('No tax has been applied to this subscription charge.');
    }

    /**
     * The platform operator's settings, as an array, with every read tolerant of an empty table.
     *
     * @return array<string, mixed>
     */
    private static function platformSettings(): array
    {
        try {
            $settings = getSuperAdminAllSetting();
        } catch (\Throwable $e) {
            return [];
        }

        if (is_array($settings)) {
            return $settings;
        }

        return [];
    }

    /**
     * The currency code for a payment, through the project's single definition of one.
     *
     * `CurrencySymbol::code()` answers a three-letter ISO code or an empty string — it does NOT
     * normalise `Dollar` to `USD`, and `SAAS-007` records what reading such a value with
     * `strtoupper(trim())` cost there: one real currency split into two buckets on the platform
     * revenue screen. **That hazard is about ADDITION and this class performs none** — an invoice is
     * one document denominated in one currency, and nothing here sums across them. So an unreadable
     * value is kept as what the payment recorded, upper-cased, and the document says what it says
     * rather than claiming a code the payment never carried.
     */
    private static function currencyCode(mixed $raw): string
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return '';
        }

        try {
            $code = \App\Support\Money\CurrencySymbol::code($value);
        } catch (\Throwable $e) {
            return strtoupper($value);
        }

        return (string) ($code === '' ? strtoupper($value) : $code);
    }

    /**
     * The coupon code a payment used, or null.
     *
     * `plan_orders.coupon` is a `longText` written by many hands: some gateways store the code,
     * some store JSON. A value that parses as JSON is read for a code key; anything else is taken
     * as the code itself, clipped. A coupon that cannot be read is null rather than a guess.
     */
    private static function couponCode(PlanOrder $order): ?string
    {
        foreach ([$order->coupon_json, $order->coupon] as $raw) {
            $value = trim((string) ($raw ?? ''));

            if ($value === '' || $value === '0') {
                continue;
            }

            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                foreach (['code', 'coupon', 'coupon_code'] as $key) {
                    $candidate = trim((string) ($decoded[$key] ?? ''));

                    if ($candidate !== '') {
                        return self::clip($candidate, 100);
                    }
                }

                continue;
            }

            return self::clip($value, 100);
        }

        return null;
    }

    private static function clip(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
