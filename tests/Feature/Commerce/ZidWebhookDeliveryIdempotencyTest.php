<?php

namespace Tests\Feature\Commerce;

use App\Support\Channels\ChannelWebhookDelivery;
use App\Support\Database\GateFProductionSchema;
use App\Support\Database\GateFSchemaGuard;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `GAP-925` — DELIVERY-LEVEL IDEMPOTENCY ON THE `/zid/events` WEBHOOK, DRIVEN ON THE REAL ROUTE.
 * =================================================================================================
 *
 * The register row: *"THE `/zid/events` WEBHOOK INSERTS ONE `zid_events` ROW PER DELIVERY WITH NO
 * DELIVERY-LEVEL IDEMPOTENCY … The hazard is any future event type that is not idempotent: a
 * provider redelivery would apply it twice."*
 *
 * THREE CASES CARRY THE CLAIM, AND THE THIRD IS THE ONE THAT CATCHES AN OVER-EAGER KEY:
 *
 *   1. a first delivery is recorded;
 *   2. an identical REDELIVERY — the same delivery key — adds no second row;
 *   3. two genuinely different events are BOTH recorded.
 *
 * Case 3 has two halves, because an over-eager key can be wrong in two different ways. Different
 * events under different keys catches a key that is too coarse; **identical bodies under different
 * keys** catches a key computed from the BODY, which would collapse two legitimately identical
 * events — the same order status reported twice — into one and discard a real provider event.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * EVERY ROW COUNT HERE IS READ RAW
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `DB::table('zid_events')->count()`, never `ZidEvent::count()`. CLAUDE.md records that a model read
 * answers against whichever tenant happens to be resolved and that the model cache serves a
 * pre-write row for the rest of a test under `CACHE_STORE=array`. `ZidEvent` is one of the
 * NON-`Cachable` models, so the second hazard does not arise for it — but the test does not depend
 * on that being true, which is the point of reading the table.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE GATE F TABLE IS LEFT ALONE, AND THAT IS ASSERTED HERE RATHER THAN PROMISED IN A COMMENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `zid_events` is one of GATE F's fifteen, so its structure is a MEASUREMENT OF PRODUCTION and an
 * extra column on it is an incompatibility in both of `GateFSchemaGuard`'s comparison paths. The
 * fix therefore lives in a table this repository owns.
 * {@see test_the_gate_f_inbox_table_is_untouched_by_this_fix} asserts that in both directions — the
 * live table still matches the measurement, AND the guard would have said so if it did not — so a
 * later slice that "simplifies" this onto `zid_events` fails here rather than 35 minutes into the
 * real-server harness.
 */
final class ZidWebhookDeliveryIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private const URI = '/zid/events/v1';

    /** A fixture secret. The configured value is never used in a test. */
    private const SECRET = 'zid-hook-secret-for-tests-only';

    private const HOOK_USER = 'zid-hook-user-for-tests-only';

    /**
     * A ZID MERCHANT ID, not a `stores.id` — deliberately non-numeric for the reason
     * `ZidWebhookSecretTest` gives: on MySQL a varchar compared to an integer binding is coerced to
     * DOUBLE, so `'2abc' = 2` is TRUE and SQLite cannot show it.
     */
    private const ZID_MERCHANT = 'zid-merchant-9f3a';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.zid.hook_pass' => self::SECRET,
            'services.zid.hook_user' => self::HOOK_USER,
        ]);
    }

    /** @return \Illuminate\Database\Query\Builder */
    private function events()
    {
        return DB::table('zid_events');
    }

    /** @return \Illuminate\Database\Query\Builder */
    private function deliveries()
    {
        return DB::table(ChannelWebhookDelivery::TABLE);
    }

    /**
     * One real delivery through the real route, authenticated the way Zid is configured to call.
     *
     * @param  array<string, mixed>  $body
     */
    private function deliver(array $body, ?string $deliveryKey = null): \Illuminate\Testing\TestResponse
    {
        $headers = ['X-Hook-Secret' => self::SECRET];

        if ($deliveryKey !== null) {
            $headers['Idempotency-Key'] = $deliveryKey;
        }

        return $this->postJson(self::URI, $body, $headers);
    }

    /** @return array<string, mixed> */
    private function orderEvent(int $zidOrderId, string $statusCode = 'ready'): array
    {
        return [
            'store_id' => self::ZID_MERCHANT,
            'event' => 'order.status.update',
            'id' => $zidOrderId,
            'order_status' => ['code' => $statusCode],
        ];
    }

    // ---- CASE 1: A FIRST DELIVERY IS RECORDED ----------------------------------------------- //

    public function test_a_first_delivery_is_recorded(): void
    {
        $this->assertSame(0, $this->events()->count(), 'premise: nothing recorded yet');

        $this->deliver($this->orderEvent(8001), 'delivery-aaa')->assertOk();

        $this->assertSame(1, $this->events()->count(), 'the first delivery was not recorded at all');
        $this->assertSame(
            1,
            $this->events()->where('store_id', self::ZID_MERCHANT)->where('event', 'order.status.update')->count(),
            'the row was written but does not carry the delivery it came from'
        );

        // The claim is recorded too, with the header that supplied it NAMED -- so a reader can tell
        // "no key was sent" from "a key arrived under this name".
        $this->assertSame(1, $this->deliveries()->count());
        $this->assertSame('delivery-aaa', $this->deliveries()->value('delivery_key'));
        $this->assertSame('Idempotency-Key', $this->deliveries()->value('delivery_key_source'));
        $this->assertSame(ChannelWebhookDelivery::ZID, $this->deliveries()->value('channel_code'));
    }

    // ---- CASE 2: A REDELIVERY ADDS NOTHING --------------------------------------------------- //

    public function test_an_identical_redelivery_adds_no_second_row(): void
    {
        $this->deliver($this->orderEvent(8002), 'delivery-bbb')->assertOk();
        $this->assertSame(1, $this->events()->count(), 'premise: the first delivery was recorded');

        // Byte-identical redelivery, the same delivery key, as a provider retry would send it.
        $this->deliver($this->orderEvent(8002), 'delivery-bbb')->assertOk();

        $this->assertSame(
            1,
            $this->events()->count(),
            'the redelivery was recorded a second time: there is no delivery-level idempotency'
        );
        $this->assertSame(
            1,
            $this->deliveries()->count(),
            'the delivery ledger took a second row for one delivery key, so the unique index is not doing the work'
        );
    }

    /** A redelivery is still answered 200: a provider must not be told to retry for ever. */
    public function test_a_redelivery_is_still_answered_ok(): void
    {
        $this->deliver($this->orderEvent(8003), 'delivery-ccc')->assertOk();

        $response = $this->deliver($this->orderEvent(8003), 'delivery-ccc');

        $response->assertOk();
        $this->assertTrue((bool) $response->json('ok'), 'the handler did not answer ok to a redelivery');
    }

    // ---- CASE 3: TWO GENUINELY DIFFERENT EVENTS ARE BOTH RECORDED ---------------------------- //

    public function test_two_genuinely_different_events_are_both_recorded(): void
    {
        $this->deliver($this->orderEvent(8004, 'ready'), 'delivery-ddd')->assertOk();
        $this->deliver($this->orderEvent(8004, 'delivered'), 'delivery-eee')->assertOk();

        $this->assertSame(
            2,
            $this->events()->count(),
            'the delivery key is too coarse: two real events about one order were collapsed into one row'
        );
        $this->assertSame(2, $this->deliveries()->count());
    }

    /**
     * THE CONTROL AGAINST A CONTENT HASH. Identical bodies, different delivery keys.
     *
     * Two legitimately identical events -- the same order status reported twice, an idempotent ping
     * repeated -- are the case a body hash cannot tell from a redelivery. If anybody ever keys this
     * on the payload, this is the case that reddens, and the failure it prevents is a real provider
     * event silently DISCARDED.
     */
    public function test_two_identical_bodies_under_different_delivery_keys_are_both_recorded(): void
    {
        $body = $this->orderEvent(8005, 'ready');

        $this->deliver($body, 'delivery-fff')->assertOk();
        $this->deliver($body, 'delivery-ggg')->assertOk();

        $this->assertSame(
            2,
            $this->events()->count(),
            'two identical bodies under DIFFERENT delivery keys were deduplicated, so the key is '
            . 'computed from the body. That discards real provider events.'
        );
    }

    // ---- THE KEYLESS CASE, WHICH IS EVERY ZID DELIVERY TODAY --------------------------------- //

    /**
     * No declared header, so no key -- and nothing is deduplicated. Today's behaviour exactly.
     *
     * This is the case that would break if `delivery_key` were NOT NULL, or if NULLs collided in the
     * unique index: the fix would start dropping real events instead of duplicating idempotent ones.
     */
    public function test_two_deliveries_with_no_delivery_key_are_both_recorded(): void
    {
        $this->deliver($this->orderEvent(8006, 'ready'))->assertOk();
        $this->deliver($this->orderEvent(8006, 'ready'))->assertOk();

        $this->assertSame(
            2,
            $this->events()->count(),
            'a delivery carrying NO key was deduplicated against another. Nothing identifies those '
            . 'two as the same delivery, so one real event has been dropped.'
        );

        $this->assertSame(2, $this->deliveries()->count());
        $this->assertSame(
            2,
            $this->deliveries()->whereNull('delivery_key')->count(),
            'a key was invented for a delivery that carried none'
        );
        $this->assertSame(
            2,
            $this->deliveries()->whereNull('delivery_key_source')->count(),
            'a header was named as the source of a key that no header supplied'
        );
    }

    // ---- THE GUARANTEE IS THE ENGINE'S, SO THE ENGINE IS ASKED -------------------------------- //

    /**
     * THE UNIQUE INDEX, ASKED OF THE ENGINE rather than read off the migration.
     *
     * CLAUDE.md: *"the migrations are not the schema"*. A test that only drove two deliveries would
     * still pass with the index dropped and the `insertOrIgnore` left in place -- `insertOrIgnore`
     * on an unconstrained table inserts both rows -- so the constraint is asserted by making the
     * database refuse the duplicate.
     */
    public function test_the_delivery_key_is_unique_at_the_schema_level(): void
    {
        $this->deliver($this->orderEvent(8007), 'delivery-hhh')->assertOk();

        $row = (array) $this->deliveries()->first();
        unset($row['id']);

        $this->expectException(QueryException::class);

        $this->deliveries()->insert($row);
    }

    /**
     * MULTIPLE NULLS ARE PERMITTED BY THAT SAME INDEX -- asked of the engine, not assumed.
     *
     * This is the premise the keyless case rests on, and it is a property of the ENGINE rather than
     * of this repository, so it is measured on each. SQLite's half is here; MySQL's is already
     * measured in this repository by
     * `tests/Support/Security/bin/verify-chan004-import-idempotence-on-mysql.php` §[2], which
     * recorded 5 of 5 NULL rows accepted in a unique index, and
     * `ExternalOrderImport`'s own header cites that measurement for the same reason.
     */
    public function test_multiple_null_delivery_keys_are_permitted_by_the_unique_index(): void
    {
        foreach (range(1, 3) as $n) {
            $this->deliveries()->insert([
                'channel_code' => ChannelWebhookDelivery::ZID,
                'delivery_key' => null,
                'delivery_key_source' => null,
                'event' => 'order.create',
                'channel_store_id' => self::ZID_MERCHANT,
                'received_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(
            3,
            $this->deliveries()->whereNull('delivery_key')->count(),
            'this engine does NOT permit multiple NULLs in a unique index, so a nullable delivery '
            . 'key cannot be the shape of this fix on it'
        );
    }

    // ---- THE GATE GATES WORK, NOT ONLY THE AUDIT ROW ----------------------------------------- //

    /**
     * A REDELIVERY DOES NOT REPEAT THE DOWNSTREAM ACTION.
     *
     * The uninstall unlink is the only action this handler takes beyond recording, and it is
     * idempotent -- deleting an absent row is a no-op -- so this case cannot show harm today. It
     * shows that the gate stops the WORK and not merely the inbox row, which is the whole of what
     * protects a future event type that is not idempotent. The `zid_stores` row is re-planted
     * between the two deliveries precisely so the second delete would be visible if it ran.
     *
     * The trigger condition itself is untouched by this slice: `str_contains` on the resolved event
     * name, case-sensitive, exactly as `NEW-ZID-UNINSTALL-SUBSTRING-01` left it.
     */
    public function test_a_redelivery_does_not_repeat_the_uninstall_unlink(): void
    {
        $this->linkZidMerchant(self::ZID_MERCHANT);

        $uninstall = ['store_id' => self::ZID_MERCHANT, 'event' => 'application.uninstall'];

        $this->deliver($uninstall, 'delivery-iii')->assertOk();

        $this->assertFalse($this->zidMerchantIsLinked(self::ZID_MERCHANT),
            'premise: a first uninstall delivery DOES unlink the named Zid merchant');

        // Re-plant the row, then redeliver the SAME delivery. A second unlink would remove it again.
        $this->linkZidMerchant(self::ZID_MERCHANT);

        $this->deliver($uninstall, 'delivery-iii')->assertOk();

        $this->assertTrue(
            $this->zidMerchantIsLinked(self::ZID_MERCHANT),
            'the redelivery ran the unlink a second time, so the delivery key gates the audit row '
            . 'but not the work it is there to protect'
        );
        $this->assertSame(1, $this->events()->count(), 'the redelivery was also recorded again');
    }

    // ---- FAILING SAFE: NEITHER A MISSING LEDGER NOR A FAILED WRITE LOSES AN EVENT ------------- //

    /**
     * THE LEDGER IS ABSENT -- the event is still recorded, and the webhook still answers 200.
     *
     * The migration is development-and-test only until an owner decides otherwise, so in an
     * environment that has not run it the table does not exist. Refusing there would answer 500 to
     * every Zid delivery and record NOTHING, trading a duplicated audit row for a dead webhook. The
     * same posture `ZidExternalOrderImportTest::test_a_ledger_failure_does_not_stop_an_order_import`
     * pins for the order-import ledger.
     */
    public function test_the_event_is_still_recorded_when_the_delivery_ledger_is_absent(): void
    {
        Schema::drop(ChannelWebhookDelivery::TABLE);
        $this->assertFalse(ChannelWebhookDelivery::available(), 'premise: the ledger is gone');

        $this->deliver($this->orderEvent(8008), 'delivery-jjj')->assertOk();

        $this->assertSame(
            1,
            $this->events()->count(),
            'with the delivery ledger absent the webhook recorded nothing, so an environment that '
            . 'has not run the migration has a DEAD webhook rather than a duplicating one'
        );
    }

    /**
     * A CLAIM IS NEVER COMMITTED WITHOUT THE EVENT IT AUTHORISES.
     *
     * This is the arm that makes the fix safe rather than merely correct. Without a transaction the
     * sequence is: claim committed, then the `zid_events` insert fails -- and the retry is then
     * answered "already handled" and the event is DROPPED FOR EVER, turning a loud repeated failure
     * into a silent loss. (That insert really can fail on its own: production's `zid_events` carries
     * a `json_valid(payload)` CHECK, and `json_encode` answers `false` for malformed UTF-8.)
     *
     * Driven by removing the inbox table, which is the only way to make that one insert fail while
     * the claim succeeds.
     */
    public function test_a_failed_event_insert_does_not_strand_the_delivery_claim(): void
    {
        Schema::drop('zid_events');

        $this->deliver($this->orderEvent(8009), 'delivery-kkk')->assertStatus(500);

        $this->assertSame(
            0,
            $this->deliveries()->count(),
            'the delivery claim was committed while the event it authorises was not. A retry will '
            . 'now be answered "already handled" and the event is lost.'
        );
    }

    // ---- THE SUBSTRATE, AND THE GATE F TABLE THIS DELIBERATELY DOES NOT TOUCH ----------------- //

    public function test_the_delivery_ledger_has_the_columns_this_depends_on(): void
    {
        $this->assertTrue(Schema::hasTable(ChannelWebhookDelivery::TABLE));

        foreach ([
            'channel_code',
            'delivery_key',
            'delivery_key_source',
            'event',
            'channel_store_id',
            'received_at',
        ] as $column) {
            $this->assertTrue(
                Schema::hasColumn(ChannelWebhookDelivery::TABLE, $column),
                "`" . ChannelWebhookDelivery::TABLE . ".{$column}` is missing"
            );
        }
    }

    /**
     * THE GATE F INBOX IS BYTE-FOR-BYTE WHAT THE MEASUREMENT SAYS, AND THE GUARD WOULD HAVE SPOKEN.
     *
     * Both directions, because the first assertion alone is satisfied by a guard that has stopped
     * looking. The second doctors the measured DDL with exactly the column this fix did NOT add and
     * asserts the guard reports it -- so "no differences" is a measurement rather than a silence.
     */
    public function test_the_gate_f_inbox_table_is_untouched_by_this_fix(): void
    {
        $this->assertFalse(
            Schema::hasColumn('zid_events', 'delivery_key'),
            'a delivery key was added to `zid_events`, which is a GATE F table whose structure is a '
            . 'MEASUREMENT OF PRODUCTION. An extra column there reddens '
            . 'verify-gate-f-migrations-on-mysql.php check A and cannot be reconciled from this '
            . 'repository -- see the migration header for the measurement.'
        );

        $this->assertSame(
            [],
            GateFSchemaGuard::differences('zid_events'),
            'the live `zid_events` no longer matches the measured production structure'
        );

        // THE CONTROL: the guard really does see an extra column, so the assertion above is not
        // vacuous.
        $doctored = str_replace(
            '  `processed_at` timestamp NULL DEFAULT NULL,',
            "  `delivery_key` varchar(191) DEFAULT NULL,\n  `processed_at` timestamp NULL DEFAULT NULL,",
            GateFProductionSchema::ddlFor('zid_events')
        );

        $this->assertNotSame(
            $doctored,
            GateFProductionSchema::ddlFor('zid_events'),
            'premise: the doctored DDL really differs from the measured one'
        );

        $this->assertNotSame(
            [],
            GateFSchemaGuard::differencesFrom($doctored, 'zid_events'),
            'the guard did NOT report a column the measured structure does not have, so the '
            . 'assertion above proves nothing'
        );
    }

    // ---- fixtures ---------------------------------------------------------------------------- //

    private function linkZidMerchant(string $zidMerchantId): void
    {
        DB::table('zid_stores')->insert([
            'store_id' => $zidMerchantId,
            'authorization' => 'fixture-authorization',
            'access_token' => 'fixture-access-token',
            'refresh_token' => 'fixture-refresh-token',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function zidMerchantIsLinked(string $zidMerchantId): bool
    {
        return DB::table('zid_stores')->where('store_id', $zidMerchantId)->exists();
    }
}
