<?php

namespace Tests\Unit\Commerce;

use App\Support\Channels\ChannelWebhookDelivery;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * `GAP-925` — WHICH HEADER IS READ FOR A DELIVERY KEY, AND WHICH ONES ARE DELIBERATELY NOT.
 * =================================================================================================
 *
 * `ChannelWebhookDelivery::keyFrom()` is pure: a request in, a key and its source out. No
 * application, no database, no connection — so this extends PHPUnit's `TestCase` directly.
 *
 * THE NEGATIVE CASES ARE THE REASON THIS FILE EXISTS. A test that only drove the happy header
 * would pass against a resolver that read every `X-*` header it could find, including the ones
 * whose semantics are wrong for this job. The two that matter are asserted by name:
 *
 *   - `X-Request-Id` — set PER ATTEMPT, usually by a proxy, so a redelivery carries a NEW one.
 *     Reading it would make the control look live while deduplicating nothing.
 *   - a body hash — two legitimately identical events hash the same, so deduplicating on it
 *     DISCARDS a real provider event. Asserted here as "an identical body yields no key", and
 *     behaviourally at the route by
 *     `ZidWebhookDeliveryIdempotencyTest::test_two_identical_bodies_under_different_delivery_keys_are_both_recorded`.
 */
final class ChannelWebhookDeliveryKeyTest extends TestCase
{
    /** @param array<string, string> $headers */
    private function request(array $headers = [], array $body = []): Request
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create('/zid/events/v1', 'POST', $body, [], [], $server);
    }

    public function test_the_declared_header_supplies_the_key_and_names_itself(): void
    {
        [$key, $source] = ChannelWebhookDelivery::keyFrom(
            $this->request(['Idempotency-Key' => 'abc-123'])
        );

        $this->assertSame('abc-123', $key);
        $this->assertSame('Idempotency-Key', $source);
    }

    public function test_a_request_with_no_declared_header_yields_no_key(): void
    {
        [$key, $source] = ChannelWebhookDelivery::keyFrom($this->request());

        $this->assertNull($key, 'a key was produced for a request that carried none');
        $this->assertNull($source);
    }

    public function test_an_empty_or_whitespace_header_yields_no_key(): void
    {
        foreach (['', '   ', "\t"] as $value) {
            [$key, $source] = ChannelWebhookDelivery::keyFrom(
                $this->request(['Idempotency-Key' => $value])
            );

            $this->assertNull($key, 'an empty delivery key was accepted as an identifier, so every '
                . 'such delivery would collide with every other');
            $this->assertNull($source);
        }
    }

    public function test_the_key_is_trimmed(): void
    {
        [$key] = ChannelWebhookDelivery::keyFrom(
            $this->request(['Idempotency-Key' => "  abc-123\t"])
        );

        $this->assertSame('abc-123', $key, 'surrounding whitespace makes a retry a different '
            . 'delivery, which defeats the whole mechanism');
    }

    /**
     * A KEY TOO LONG TO STORE FAITHFULLY IS TREATED AS NO KEY, NOT TRUNCATED.
     *
     * Truncating maps two distinct deliveries onto one stored value, and the consequence of THAT
     * collision is a real provider event dropped. Both sides of the boundary are driven, so a
     * resolver that refused everything would not pass either.
     */
    public function test_an_over_long_key_is_refused_rather_than_truncated(): void
    {
        $atTheLimit = str_repeat('k', ChannelWebhookDelivery::MAX_KEY_LENGTH);
        $overTheLimit = str_repeat('k', ChannelWebhookDelivery::MAX_KEY_LENGTH + 1);

        [$accepted] = ChannelWebhookDelivery::keyFrom(
            $this->request(['Idempotency-Key' => $atTheLimit])
        );
        $this->assertSame($atTheLimit, $accepted, 'a key the column can hold was refused');

        [$refused, $source] = ChannelWebhookDelivery::keyFrom(
            $this->request(['Idempotency-Key' => $overTheLimit])
        );

        $this->assertNull($refused, 'an over-long key was accepted; if it was truncated to fit, two '
            . 'distinct deliveries now collide and a real event will be dropped');
        $this->assertNull($source);
        $this->assertNotSame(
            mb_substr($overTheLimit, 0, ChannelWebhookDelivery::MAX_KEY_LENGTH),
            $refused,
            'the key was truncated to the column width rather than refused'
        );
    }

    /** THE TRAP: a per-attempt header is NOT delivery identity and must not be read. */
    public function test_a_per_attempt_request_id_header_is_not_read_as_a_delivery_key(): void
    {
        [$key, $source] = ChannelWebhookDelivery::keyFrom(
            $this->request(['X-Request-Id' => 'req-0001', 'X-Correlation-Id' => 'corr-0001'])
        );

        $this->assertNull($key, '`X-Request-Id` was read as a delivery key. It is set per ATTEMPT, '
            . 'usually by a proxy, so a redelivery carries a new one and this control would '
            . 'deduplicate nothing while appearing to work.');
        $this->assertNull($source);
    }

    /** THE EVENT NAME IS A TYPE, NOT A DELIVERY: two different events share it. */
    public function test_the_zid_event_header_is_not_read_as_a_delivery_key(): void
    {
        [$key] = ChannelWebhookDelivery::keyFrom(
            $this->request(['X-Zid-Event' => 'order.status.update'])
        );

        $this->assertNull($key, '`X-Zid-Event` was read as a delivery key. It carries an event TYPE, '
            . 'so every delivery of that type would collapse into one.');
    }

    /** NO CONTENT HASH: an identical body produces no key at all. */
    public function test_an_identical_body_with_no_header_produces_no_key(): void
    {
        $body = ['store_id' => 'zid-merchant-1', 'event' => 'order.create', 'id' => 4242];

        [$first] = ChannelWebhookDelivery::keyFrom($this->request([], $body));
        [$second] = ChannelWebhookDelivery::keyFrom($this->request([], $body));

        $this->assertNull($first, 'a key was derived from the body. Two legitimately identical '
            . 'events would then deduplicate and one real provider event would be discarded.');
        $this->assertNull($second);
    }

    /**
     * THE DECLARED SET IS ASSERTED, so adding a header is a deliberate act a reader sees.
     *
     * It is ONE name and it is not a guess about Zid: `Idempotency-Key` is the IETF HTTP header
     * whose definition is that a retry carries the same value. Nothing in this repository
     * establishes a Zid-specific delivery header, and inventing one would read to the next person
     * as evidence that the control is live. When Zid's real header is established it is added here.
     */
    public function test_the_declared_header_set_is_exactly_the_one_standard_name(): void
    {
        $this->assertSame(['Idempotency-Key'], ChannelWebhookDelivery::DELIVERY_KEY_HEADERS);

        $this->assertNotContains('X-Request-Id', ChannelWebhookDelivery::DELIVERY_KEY_HEADERS);
        $this->assertNotContains('X-Zid-Event', ChannelWebhookDelivery::DELIVERY_KEY_HEADERS);
    }

    public function test_the_key_length_ceiling_matches_the_column_it_is_stored_in(): void
    {
        $this->assertSame(191, ChannelWebhookDelivery::MAX_KEY_LENGTH,
            'the ceiling no longer matches `channel_webhook_deliveries.delivery_key`, so a key '
            . 'this resolver accepts may be silently truncated by the database instead');
    }

    /*
     * ═════════════════════════════════════════════════════════════════════════════════════════
     * THE TWO FORENSIC COLUMNS, WHICH ARE GOVERNED BY THE OPPOSITE RULE TO THE KEY
     * ═════════════════════════════════════════════════════════════════════════════════════════
     *
     * `event` and `channel_store_id` RECORD what arrived; nothing is keyed on either. So an
     * over-long one is TRUNCATED, where an over-long KEY is REFUSED. Both halves below, and
     * {@see test_an_over_long_key_is_refused_where_the_forensic_columns_truncate} drives the two
     * rules on ONE input so the asymmetry cannot be flattened by a later tidy-up.
     */

    public function test_a_non_scalar_value_is_recorded_as_null_rather_than_stringified(): void
    {
        // `store_id[]=x` reaches the handler as an array. `(string)` on one raises
        // `Array to string conversion`, which the framework turns into an exception the caller
        // then reports as a LEDGER failure -- blaming the ledger for a malformed request.
        $this->assertNull(ChannelWebhookDelivery::recordable(['a', 'b'], 255));
        $this->assertNull(ChannelWebhookDelivery::recordable(new \stdClass(), 255));
        $this->assertNull(ChannelWebhookDelivery::recordable(null, 255));
    }

    public function test_a_scalar_value_is_recorded_as_trimmed_text(): void
    {
        $this->assertSame('order.create', ChannelWebhookDelivery::recordable('  order.create  ', 191));
        $this->assertSame('8821', ChannelWebhookDelivery::recordable(8821, 255));
    }

    public function test_an_empty_or_whitespace_value_is_recorded_as_null(): void
    {
        $this->assertNull(ChannelWebhookDelivery::recordable('', 191));
        $this->assertNull(ChannelWebhookDelivery::recordable("  \t ", 191));
    }

    /**
     * MySQL in strict mode ERRORS on a value wider than its column instead of truncating it, so an
     * over-long event name would fail the claim, be caught by the handler's fail-open arm, and
     * SILENTLY DISABLE the duplicate check for that delivery -- on production only. SQLite enforces
     * no width at all, so no Feature test in this repository can fail for it. That is why the
     * narrowing is asserted here, in a pure case, rather than left to a driven one.
     */
    public function test_an_over_long_forensic_value_is_truncated_to_the_column_width(): void
    {
        $atTheCeiling = str_repeat('e', 191);
        $overIt       = str_repeat('e', 192);

        $this->assertSame($atTheCeiling, ChannelWebhookDelivery::recordable($atTheCeiling, 191));
        $this->assertSame(191, mb_strlen((string) ChannelWebhookDelivery::recordable($overIt, 191)));
    }

    /**
     * THE ASYMMETRY ITSELF, ON ONE INPUT. A truncated KEY maps two distinct deliveries onto one
     * stored value, and that collision drops a real provider event -- the single outcome this class
     * is shaped to avoid. A truncated RECORD costs a reader some context and costs the control
     * nothing. A later change that applies one rule to both fails here.
     */
    public function test_an_over_long_key_is_refused_where_the_forensic_columns_truncate(): void
    {
        $tooLong = str_repeat('k', ChannelWebhookDelivery::MAX_KEY_LENGTH + 1);

        [$key, $source] = ChannelWebhookDelivery::keyFrom(
            $this->request(['Idempotency-Key' => $tooLong])
        );

        $this->assertNull($key, 'an over-long key must be refused, never truncated');
        $this->assertNull($source);

        $this->assertSame(
            ChannelWebhookDelivery::MAX_KEY_LENGTH,
            mb_strlen((string) ChannelWebhookDelivery::recordable($tooLong, ChannelWebhookDelivery::MAX_KEY_LENGTH)),
            'the same over-long value must be TRUNCATED when it is a record and REFUSED when it is '
            . 'the key; one rule applied to both is the defect this case exists to catch'
        );
    }

    public function test_the_forensic_column_widths_match_the_columns_they_are_stored_in(): void
    {
        $this->assertSame(191, ChannelWebhookDelivery::MAX_EVENT_LENGTH,
            'no longer matches `channel_webhook_deliveries.event`');
        $this->assertSame(255, ChannelWebhookDelivery::MAX_STORE_ID_LENGTH,
            'no longer matches `channel_webhook_deliveries.channel_store_id`');
    }
}
