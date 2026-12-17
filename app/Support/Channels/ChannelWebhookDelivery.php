<?php

namespace App\Support\Channels;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * `GAP-925` / `CHAN-001`…`CHAN-004` — WHAT IDENTIFIES ONE **DELIVERY** OF A CHANNEL WEBHOOK.
 * =================================================================================================
 *
 * The `/zid/events` handler inserted one `zid_events` row per HTTP delivery with no delivery-level
 * key, so a provider redelivery produced a second inbox row. That is harmless at the ORDER level
 * today — `ZidProcessEvents::saveOrder()` keys on `zid_orders.zid_order_id`, which carries a UNIQUE
 * index, and `ZidExternalOrderImportTest` drives it — and the hazard is any future event type that
 * is NOT idempotent, which would then be applied twice.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT ZID ACTUALLY SENDS: **NOT ESTABLISHED IN THIS REPOSITORY**, AND SAYING SO IS THE POINT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Everything this repository holds about Zid's delivery semantics, read rather than assumed:
 *
 *   - `ZidOAuthController::callback()` registers each webhook with `event`, `target_url`,
 *     `original_id`, `conditions`, `username` and `password` — it asks for no delivery identifier
 *     and is told of none.
 *   - the handler knows exactly ONE Zid header, `X-Zid-Event`, and that carries an event **TYPE**
 *     (`order.create`), not a delivery. Two genuinely different events share it.
 *   - `ZidProcessEvents::saveNewEvents()` keys on `isset($o['id'], $o['order_status'])` and
 *     `saveOrder()` reads `data_get($o, 'store_id')` — both from the payload ROOT, with no
 *     envelope. The `id` there is the **ORDER's**, so two status updates for one order carry the
 *     same value and keying on it would DROP the second.
 *   - `docs/security/P01-SECURITY-WORK-QUEUE.md` already records, for the sibling question of where
 *     the event NAME lives, that *"Nothing in this repository states Zid's uninstall payload
 *     shape"*.
 *
 * **No outbound request was made to find out.** CLAUDE.md records a lane sending a fabricated
 * credential to `api.paystack.co` after acting on a claim that this container has no egress; it
 * has egress. Zid's delivery semantics are a question for the operator or for Zid, and the work
 * queue already names the cheap way to settle the sibling question — one query against the live
 * table.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * SO THE KEY IS READ FROM A DECLARED HEADER AND IS NULL UNTIL ONE ARRIVES
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * {@see DELIVERY_KEY_HEADERS} holds exactly one name, and **it is not a guess about Zid**:
 * `Idempotency-Key` is the IETF HTTP idempotency-key header, whose whole definition is that a
 * client retrying a request sends the SAME value — which is delivery identity and nothing else.
 * Honouring it costs nothing and is correct for any caller that follows the convention.
 *
 * THREE HEADERS WERE CONSIDERED AND REJECTED, each for a reason worth keeping:
 *
 *   - `X-Zid-Delivery-Id` and its spellings — **invented**. Nothing in this repository or in any
 *     request it has seen says Zid sends such a header, and a key named to look complete is worse
 *     than an honest NULL: it would read, to the next person, as evidence that the control is live.
 *   - `X-Request-Id` — the trap. It is ubiquitous and it is set PER ATTEMPT, usually by a proxy, so
 *     a redelivery carries a NEW one. Reading it would make this control look live while
 *     deduplicating nothing, which is the worst of the three outcomes.
 *   - a hash of the body — **the whole reason this class exists is to not do that.** Two
 *     legitimately identical events (the same stock level reported twice, two identical status
 *     pings) hash the same, and deduplicating on that silently DISCARDS a real provider event.
 *     Recording a duplicate of an idempotent event is a nuisance; dropping a real one is a defect.
 *
 * **When Zid's real header is established, add it to that constant. That is the whole change** —
 * the table, the unique index and the handler need no further work, which is the point of building
 * the mechanism now rather than after a second event type exists.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS CLASS HOLDS NO DATABASE STATEMENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The `insertOrIgnore` lives in `routes/web.php`, immediately beside the `zid_events` insert it
 * gates and inside the same secret-checked closure, for two reasons and in that order. **On the
 * merits:** the claim and the write it guards must commit together, so they belong in one
 * transaction in the handler; splitting them across a service would put a claim in one place and
 * the thing it authorises in another. **And second, recorded rather than exploited:**
 * `tests/Feature/Tenancy/OwnedPathRawQueryInventoryTest` already classifies `routes/web.php` as
 * `webhook` and counts every raw site in it, so the statement lands under a census that governs it
 * and the count is raised there with a dated note. A statement in `app/Support/Channels/` would
 * instead move four figures across two files — and `ExternalOrderImport`'s eleven statements are
 * invisible to `RawQueryTenancyInventoryTest` altogether, because they are spelled
 * `$this->db->table(...)` and its pattern keys on `DB::`. That blind spot is named here rather than
 * used.
 *
 * This class is therefore pure: it reads a header and answers whether the table exists. It needs no
 * database to test, and {@see Tests\Unit\Commerce\ChannelWebhookDeliveryKeyTest} tests it without
 * one.
 */
final class ChannelWebhookDelivery
{
    public const TABLE = 'channel_webhook_deliveries';

    /** The channel code written to {@see TABLE} for a Zid delivery. */
    public const ZID = 'zid';

    /**
     * The headers that may carry a provider's identifier for THIS DELIVERY, in precedence order.
     *
     * ONE ENTRY, AND NOT A GUESS ABOUT ZID — see the class docblock for the three that were
     * rejected and why. `Idempotency-Key` is read because its definition IS delivery identity: a
     * client retrying a request sends the same value.
     *
     * @var list<string>
     */
    public const DELIVERY_KEY_HEADERS = [
        'Idempotency-Key',
    ];

    /**
     * The longest key {@see TABLE} can hold faithfully, matching `delivery_key`'s own varchar(191).
     */
    public const MAX_KEY_LENGTH = 191;

    /**
     * The widths of the two FORENSIC columns, matching their own `varchar` declarations.
     */
    public const MAX_EVENT_LENGTH = 191;
    public const MAX_STORE_ID_LENGTH = 255;

    /**
     * The delivery key this request carries, and the header name that carried it.
     *
     * `[null, null]` when no declared header is present, which is every Zid delivery until Zid's
     * own header is established. A NULL key collides with nothing — both engines permit any number
     * of NULLs in a unique index — so a keyless delivery is recorded and never deduplicated, which
     * is the behaviour this endpoint has today.
     *
     * **A KEY TOO LONG TO STORE FAITHFULLY IS TREATED AS NO KEY, NOT TRUNCATED.** Truncating would
     * map two distinct deliveries onto one stored value, and the consequence of that collision is a
     * real provider event DROPPED — the one outcome this whole class is shaped to avoid. Recording
     * the event is the safe direction, so an over-long key fails to it.
     *
     * @return array{0: ?string, 1: ?string} the key, and the header it came from
     */
    public static function keyFrom(Request $request): array
    {
        foreach (self::DELIVERY_KEY_HEADERS as $header) {
            $value = trim((string) $request->header($header, ''));

            if ($value === '' || mb_strlen($value) > self::MAX_KEY_LENGTH) {
                continue;
            }

            return [$value, $header];
        }

        return [null, null];
    }

    /**
     * Whether the delivery ledger exists on this connection.
     *
     * THE CALLER MUST FAIL **OPEN** ON FALSE, and the migration's header says why: the table is
     * development-and-test only until an owner decides otherwise, so in an environment that has not
     * run the migration it is absent. A handler that refused there would answer 500 to every Zid
     * delivery and record nothing at all, which trades a duplicated audit row for a dead webhook.
     * `ZidWebhookDeliveryIdempotencyTest::test_the_event_is_still_recorded_when_the_delivery_ledger_is_absent`
     * drops the table and drives the route to pin that direction.
     */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * A caller-supplied value reduced to something the ledger's FORENSIC columns can hold, or NULL.
     *
     * `event` and `channel_store_id` are a RECORD of what arrived. Nothing is keyed on either and
     * nothing compares either, so losing precision in one costs a reader some context and costs the
     * control nothing. **THE KEY IS THE OPPOSITE: {@see keyFrom} REFUSES an over-long key rather
     * than truncating it**, because a truncated key maps two distinct deliveries onto one stored
     * value and that collision DROPS a real provider event. The asymmetry is the whole reason this
     * is a second rule and not a shared one, and
     * {@see \Tests\Unit\Commerce\ChannelWebhookDeliveryKeyTest} asserts both halves on ONE input.
     *
     * WHY IT EXISTS — found by review over the diff, not by a test, and both halves are narrow:
     *
     *   * `$request->input('store_id')` is caller-supplied and can be an ARRAY (`store_id[]=x`).
     *     `(string)` on one raises `Array to string conversion`, which the framework's error
     *     handler turns into an `ErrorException` — caught by the caller and reported as *"the
     *     delivery ledger could not be written"*, blaming the ledger for a malformed request. The
     *     delivery still answers 500 either way, on the untouched `zid_events` insert; what this
     *     buys is a log line that is true.
     *
     *   * **AN OVER-LONG `X-Zid-Event` IS THE HALF THAT MATTERS, AND SQLITE CANNOT SEE IT.** MySQL
     *     in strict mode ERRORS on a value wider than its column rather than truncating, so a long
     *     event name would fail the claim, be caught, and SILENTLY DISABLE the duplicate check for
     *     that delivery — on production only. SQLite enforces no width, so no Feature test in this
     *     repository can fail for it. CLAUDE.md names exactly that blindness as how P01-SEC-13
     *     survived, which is why this is fixed here rather than left to a test that cannot run.
     */
    public static function recordable(mixed $value, int $limit): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $limit);
    }
}
