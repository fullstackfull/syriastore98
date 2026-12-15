<?php

namespace Tests\Unit\Commerce;

use App\Models\Product;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelOutboundSync;
use App\Support\Channels\ChannelSyncLedger;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ChannelSyncRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 2 — WHAT SYNCED, WHEN, WHAT FAILED AND WHY, AND WHO ASKED.
 * =================================================================================================
 *
 * §04-G's second bullet asks for sync to be «محكومة» — GOVERNED. The engine that does the governing
 * shipped on 2026-12-02 with **no caller at all** (no route, no command, no listener) and **no
 * record of any outcome** beyond two `Log::warning` lines, and `P04-CH-01`'s row says so in its own
 * words: the two things left were *"who triggers a push (`J292`)"* and *"the retry policy for a
 * half-sent one (`J291`)"*. Those are product decisions, not engineering, and they are decided and
 * recorded on `ChannelSyncRunner` and `ChannelOutboundSync`. This file is the evidence for the
 * machinery they needed.
 *
 * **WHAT A MERCHANT COULD NOT DO OR SEE BEFORE, and each is a case below:** send their catalogue to
 * a channel at all; see which products are in step with it; read WHY one was held back, in their own
 * language; tell a failure they should retry from a refusal that will never move; or walk a large
 * catalogue forward in capped runs instead of losing the work to a request timeout.
 *
 * -------------------------------------------------------------------------------------------------
 * NO OUTBOUND CALL LEAVES THIS CONTAINER FROM THIS FILE, AND THAT IS NOT AN ACCIDENT
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"THIS CONTAINER HAS OUTBOUND EGRESS, AND A DOCUMENT SAYING OTHERWISE SENT A FABRICATED
 * BEARER TOKEN TO A LIVE PAYMENT PROVIDER."* So every case here either (a) passes a fake transport
 * that records what it was handed and returns a canned string, or (b) drives a path that refuses
 * BEFORE any transport is consulted. The one thing a fake transport cannot establish — that the
 * DEFAULT is the real client — is already asserted from source by
 * `ChannelOutboundSyncTest::test_the_default_transport_is_the_real_shopify_client`, and is not
 * re-asserted here, because a second copy of a figure or a claim is this project's standing hazard.
 *
 * The fixture credential is `shpat_fixture`, which is not a token: it is never sent anywhere, since
 * the transport is ours and the only assertion made about it is that the door handed it on rather
 * than logging it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MAP IS DRIVEN OVER THE ENGINE'S WHOLE VOCABULARY BY REFLECTION, NOT OVER A COPY OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * `ChannelSyncReason::OUTCOMES` must be TOTAL over `ChannelOutboundSync`'s outcome constants, and a
 * second hand-written list of those constants here would be the duplicated-figure hazard: the copy
 * that is short stops catching things and still passes. So the vocabulary is read off the engine
 * class itself. An outcome added to the engine and not classified fails this file, which is the
 * safe-set direction CLAUDE.md asks for — *"enumerate the safe set instead"* — with the engine as
 * the authority on what the set is.
 */
final class ChannelSyncLedgerTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE_A = 41;

    private const STORE_B = 42;

    /** @var array<int, array{shop: ?string, path: string, token: ?string, method: string, body: array}> */
    private array $sent = [];

    private function ledger(): ChannelSyncLedger
    {
        return new ChannelSyncLedger(DB::connection());
    }

    private function runner(): ChannelSyncRunner
    {
        return new ChannelSyncRunner(
            new ChannelOutboundSync(DB::connection()),
            new ChannelCatalogue(DB::connection()),
            $this->ledger()
        );
    }

    private function transport(bool $succeeds = true): callable
    {
        return function (?string $shop, string $path, ?string $token, string $method, array $body) use ($succeeds) {
            $this->sent[] = compact('shop', 'path', 'token', 'method', 'body');

            return $succeeds ? '{"product":{"id":1}}' : false;
        };
    }

    private function product(int $storeId, float $price = 100.0, int $stock = 0, int $tracks = 0): int
    {
        return (int) Product::forceCreate([
            'name' => 'Sync fixture', 'slug' => 'sync-' . uniqid(),
            'price' => $price, 'sale_price' => 0, 'status' => 1,
            'product_stock' => $stock, 'track_stock' => $tracks, 'variant_product' => 0,
            'store_id' => $storeId, 'created_by' => 1,
        ])->id;
    }

    private function readyShopifyChannel(int $storeId, string $authority = ChannelDataOwnership::PLATFORM): int
    {
        $catalogue = new ChannelCatalogue(DB::connection());

        $id = (int) $catalogue->registerChannel($storeId, [
            'code' => 'shopify', 'name' => 'Shopify', 'is_ready' => true,
        ]);
        $catalogue->setCatalogueAuthority($storeId, $id, $authority);

        return $id;
    }

    private function credential(int $storeId): void
    {
        foreach (['shopify_store_url' => 'mystore', 'shopify_access_token' => 'shpat_fixture'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => 1,
                'store_id' => $storeId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function mapping(int $storeId, int $productId, int $shopifyId = 7101): void
    {
        DB::table('shopify_conections')->insert([
            'store_id' => $storeId, 'module' => 'product',
            'shopify_id' => $shopifyId, 'original_id' => $productId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function publish(int $storeId, int $channelId, int $productId): void
    {
        $this->assertSame(
            ChannelCatalogue::SAVED,
            (new ChannelCatalogue(DB::connection()))->setRule(
                $storeId,
                $channelId,
                $productId,
                ['publication_state' => ChannelCatalogue::PUBLISHED]
            )
        );
    }

    /** A store, channel, credential, mapping and ONE published product: the whole happy path. */
    private function pushableProduct(int $storeId, int $stock = 0, int $tracks = 0): array
    {
        $channel = $this->readyShopifyChannel($storeId);
        $product = $this->product($storeId, 100.0, $stock, $tracks);
        $this->publish($storeId, $channel, $product);
        $this->credential($storeId);
        $this->mapping($storeId, $product, 7100 + $product);

        return [$channel, $product];
    }

    // ---- THE MAP IS TOTAL OVER THE ENGINE'S VOCABULARY ------------------------------------- //

    /**
     * EVERY OUTCOME THE ENGINE CAN ANSWER HAS A STATE AND A SENTENCE.
     *
     * The vocabulary is read off `ChannelOutboundSync` by reflection rather than copied, so an
     * engine outcome added without a classification fails HERE instead of silently rendering as
     * "we do not know" on a merchant's screen. That is the omission a `match` with a `default` arm
     * would have absorbed.
     */
    public function test_every_engine_outcome_has_a_state_and_a_sentence(): void
    {
        $outcomes = [];

        foreach ((new ReflectionClass(ChannelOutboundSync::class))->getConstants() as $name => $value) {
            if ($name === 'PUSHED' || str_starts_with($name, 'REFUSED_')) {
                $outcomes[$name] = $value;
            }
        }

        $this->assertGreaterThanOrEqual(9, count($outcomes),
            'premise: the engine really declares an outcome vocabulary, so this is not vacuous');

        $unclassified = [];

        foreach ($outcomes as $name => $value) {
            if (ChannelSyncReason::stateFor((string) $value) === ChannelSyncReason::UNRECOGNISED) {
                $unclassified[] = $name;
            }
        }

        $this->assertSame([], $unclassified,
            'THESE ENGINE OUTCOMES HAVE NO MERCHANT MEANING. ChannelSyncReason::OUTCOMES must be '
            . 'total over ChannelOutboundSync\'s vocabulary: an unclassified outcome renders as '
            . '"this platform does not recognise the answer" on a merchant screen, which is a '
            . 'silent failure in the obligation that forbids them: ' . implode(', ', $unclassified));
    }

    /**
     * AND THE INSTRUMENT CAN FAIL. An outcome nobody classified IS reported unrecognised, which is
     * what makes the assertion above meaningful rather than a tautology over a map it reads itself.
     */
    public function test_an_outcome_nobody_classified_is_named_as_unrecognised_rather_than_guessed(): void
    {
        $this->assertSame(
            ChannelSyncReason::UNRECOGNISED,
            ChannelSyncReason::stateFor('refused_something_invented_in_2027')
        );

        $this->assertFalse(ChannelSyncReason::isWorthRetrying('refused_something_invented_in_2027'));
    }

    /**
     * EXACTLY ONE OUTCOME IS WORTH RETRYING, AND IT IS THE ONE THAT REACHED THE PROVIDER.
     *
     * The whole vocabulary is driven, so a new refusal cannot default into "press it again" — which
     * is the shape `ExternalOrderImport::isDuplicate()` was given for the same reason. Flashing a
     * permanent refusal as retryable teaches a merchant to press a button that will never work.
     */
    public function test_only_a_provider_call_that_failed_is_worth_retrying(): void
    {
        $retryable = [];

        foreach (array_keys(ChannelSyncReason::OUTCOMES) as $outcome) {
            if (ChannelSyncReason::isWorthRetrying((string) $outcome)) {
                $retryable[] = $outcome;
            }
        }

        $this->assertSame([ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED], $retryable);
    }

    /**
     * THE SENTENCE IS RESOLVED AT RENDER TIME, SO ONE STORED ROW READS IN BOTH LANGUAGES.
     *
     * This is the reason `channel_sync_states` stores the engine's CONSTANT and never a sentence. A
     * row written while the merchant's session was English would otherwise read English for ever,
     * including on the Arabic screen — and this product ships in two languages.
     */
    public function test_the_same_outcome_reads_in_the_readers_own_language(): void
    {
        $outcome = ChannelOutboundSync::REFUSED_NO_CREDENTIAL;

        app()->setLocale('en');
        $english = ChannelSyncReason::sentenceFor($outcome);

        app()->setLocale('ar');
        $arabic = ChannelSyncReason::sentenceFor($outcome);

        app()->setLocale('en');

        $this->assertNotSame('', trim($english));
        $this->assertNotSame('', trim($arabic));
        $this->assertNotSame($english, $arabic,
            'the Arabic sentence is missing from resources/lang/ar.json, so an Arabic-speaking '
            . 'merchant reads the English one — which is the defect the key-not-sentence design '
            . 'exists to prevent');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic);
    }

    /** Every sentence in the map is really translated, not just the one above. */
    public function test_every_sentence_in_the_map_has_an_arabic_translation(): void
    {
        app()->setLocale('ar');

        $untranslated = [];

        foreach (ChannelSyncReason::OUTCOMES as $outcome => $entry) {
            if (! preg_match('/\p{Arabic}/u', ChannelSyncReason::sentenceFor((string) $outcome))) {
                $untranslated[] = $outcome;
            }
        }

        app()->setLocale('en');

        $this->assertSame([], $untranslated,
            'these refusals read in English on the Arabic screen: ' . implode(', ', $untranslated));
    }

    // ---- THE LEDGER ------------------------------------------------------------------------- //

    /** NULL IS "NEVER ATTEMPTED" and is a different fact from every stored state. */
    public function test_nothing_is_recorded_until_something_is_attempted(): void
    {
        $this->assertTrue($this->ledger()->available(), 'premise: the ledger table is migrated');
        $this->assertNull($this->ledger()->stateFor(self::STORE_A, 1, 1));
        $this->assertSame(
            ['synced' => 0, 'failed' => 0, 'refused' => 0],
            $this->ledger()->summaryForChannel(self::STORE_A, 1)
        );
    }

    public function test_a_first_outcome_is_inserted_and_a_second_updates_the_same_row(): void
    {
        $ledger = $this->ledger();

        /*
         * THE CLOCK IS MOVED BETWEEN THE TWO WRITES, AND WITHOUT IT THIS CASE PROVED NOTHING ABOUT
         * `last_success_at`.
         *
         * Measured: the mutant that sets `last_success_at` on EVERY write — the one this case's own
         * closing assertion exists to catch — SURVIVED. Both writes resolve `now()` inside the same
         * second, so the preserved value and the overwritten value are the same string and
         * `assertSame` holds either way. CLAUDE.md's trap 9 exactly: *"the test cannot tell the two
         * readings apart … ask what input would make the two behaviours disagree"*. Two seconds of
         * travel is that input, and the mutant is killed with it.
         */
        $this->travelTo(now()->startOfSecond());

        $this->assertSame(
            ChannelSyncLedger::RECORDED,
            $ledger->record(self::STORE_A, 9, 'shopify', 55, ChannelOutboundSync::PUSHED, '')
        );

        $first = $ledger->stateFor(self::STORE_A, 9, 55);
        $this->assertSame(ChannelSyncReason::SYNCED, $first['state']);
        $this->assertSame(1, (int) $first['attempts']);
        $this->assertNotNull($first['last_success_at']);

        $this->travel(2)->seconds();

        $this->assertSame(
            ChannelSyncLedger::RECORDED,
            $ledger->record(self::STORE_A, 9, 'shopify', 55, ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED, 'the provider said no')
        );

        $second = $ledger->stateFor(self::STORE_A, 9, 55);

        $this->assertSame(ChannelSyncReason::FAILED, $second['state']);
        $this->assertSame(2, (int) $second['attempts'], 'attempts is incremented in SQL, not overwritten');
        $this->assertSame('the provider said no', $second['detail']);

        /*
         * THE HALF A RESET WOULD DESTROY. *"It last reached the channel on Tuesday and has failed
         * since"* is the sentence a merchant needs, so a later failure must not clear
         * `last_success_at` — and only one row in the table can say whether it did.
         */
        $this->assertSame($first['last_success_at'], $second['last_success_at'],
            'a later failure moved last_success_at, so the merchant can no longer tell a channel '
            . 'that has never worked from one that worked and then broke');

        // AND THE PREMISE THAT MAKES THE ASSERTION ABOVE CAPABLE OF FAILING: the clock really did
        // move, so an overwritten value WOULD read differently from the preserved one.
        $this->assertNotSame($first['last_attempt_at'], $second['last_attempt_at'],
            'the clock did not move between the two writes, so the assertion above cannot tell a '
            . 'preserved timestamp from an overwritten one and passes for the wrong reason');

        $this->travelBack();

        $this->assertSame(1, DB::table(ChannelSyncLedger::TABLE)->count(),
            'one row per (store, channel, product) — the unique index, not two rows');
    }

    /** One store cannot read, summarise or overwrite another's sync state. */
    public function test_the_ledger_is_scoped_to_the_store_it_was_written_for(): void
    {
        $ledger = $this->ledger();

        $ledger->record(self::STORE_A, 9, 'shopify', 55, ChannelOutboundSync::PUSHED, '');
        $ledger->record(self::STORE_B, 9, 'shopify', 55, ChannelOutboundSync::REFUSED_NO_CREDENTIAL, 'no token');

        $this->assertSame(ChannelSyncReason::SYNCED, $ledger->stateFor(self::STORE_A, 9, 55)['state']);
        $this->assertSame(ChannelSyncReason::REFUSED, $ledger->stateFor(self::STORE_B, 9, 55)['state']);

        $this->assertSame(['synced' => 1, 'failed' => 0, 'refused' => 0], $ledger->summaryForChannel(self::STORE_A, 9));
        $this->assertSame(['synced' => 0, 'failed' => 0, 'refused' => 1], $ledger->summaryForChannel(self::STORE_B, 9));

        $this->assertSame([55], array_keys($ledger->statesForChannel(self::STORE_A, 9)));

        // THE RAW TABLE, not the service's own reader: two rows, each naming its own tenant. The
        // same channel id and the same product id in two stores must not be one row.
        $this->assertSame(2, DB::table(ChannelSyncLedger::TABLE)->count());
    }

    /**
     * A WRITE REFUSED BY SOMETHING THAT IS NOT THE KEY IS **NOT** REPORTED AS RECORDED.
     *
     * `ExternalOrderImport::claim()` shipped with an unconditional `catch (QueryException)` and
     * answered `already_imported` for every database error — a silently dropped external order,
     * which the row calls *"the worse of the two, because a duplicate is visible"*. The same
     * mistake here would tell a merchant their result was saved when no row exists, so the catch
     * asks *is the row really there* and anything else is `NOT_RECORDED`.
     *
     * THE INSTRUMENT, since the natural provocations (a data-too-long value, a deadlock) are
     * invisible on SQLite: a SECOND unique index on `product_id` alone makes the INSERT fail for a
     * reason that is NOT the key this ledger is keyed on — two different channels' rows for one
     * product have different key tuples, so neither is a repeat by the index that decides.
     */
    public function test_a_refusal_the_key_did_not_cause_is_not_reported_as_recorded(): void
    {
        $ledger = $this->ledger();

        $this->assertSame(
            ChannelSyncLedger::RECORDED,
            $ledger->record(self::STORE_A, 9, 'shopify', 55, ChannelOutboundSync::PUSHED, '')
        );

        DB::statement('CREATE UNIQUE INDEX channel_sync_states_foreign_probe ON channel_sync_states (product_id)');

        try {
            // A DIFFERENT channel, so the real key is not violated — only the probe index is.
            $answer = $ledger->record(self::STORE_A, 10, 'shopify', 55, ChannelOutboundSync::PUSHED, '');
        } finally {
            DB::statement('DROP INDEX channel_sync_states_foreign_probe');
        }

        $this->assertSame(ChannelSyncLedger::NOT_RECORDED, $answer,
            'a write refused by something other than the ledger key was reported as recorded, so a '
            . 'merchant would be told a result was saved when no row exists');

        $this->assertNull($ledger->stateFor(self::STORE_A, 10, 55),
            'and the premise holds: nothing was written, which is why the answer must not be RECORDED');

        // AND THE OTHER DIRECTION, which a single-direction test would have missed: a real repeat
        // of the SAME key still updates rather than being reported as a failure.
        $this->assertSame(
            ChannelSyncLedger::RECORDED,
            $ledger->record(self::STORE_A, 9, 'shopify', 55, ChannelOutboundSync::PUSHED, '')
        );
        $this->assertSame(2, (int) $ledger->stateFor(self::STORE_A, 9, 55)['attempts']);
    }

    // ---- THE RUNNER: WHO ASKS, HOW MANY, AND THAT THE ANSWER IS WRITTEN DOWN --------------- //

    public function test_a_merchants_push_reaches_the_provider_and_is_recorded(): void
    {
        [$channel, $product] = $this->pushableProduct(self::STORE_A);

        $answer = $this->runner()->syncProduct(self::STORE_A, $channel, $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::PUSHED, $answer['outcome']);
        $this->assertSame(ChannelSyncReason::SYNCED, $answer['state']);
        $this->assertSame(ChannelSyncLedger::RECORDED, $answer['recorded']);

        $this->assertCount(1, $this->sent, 'exactly ONE attempt — J291: never an automatic retry');
        $this->assertSame('PUT', $this->sent[0]['method']);

        $row = $this->ledger()->stateFor(self::STORE_A, $channel, $product);
        $this->assertSame(ChannelSyncReason::SYNCED, $row['state']);
        $this->assertSame('shopify', $row['channel_code']);
    }

    /**
     * A REFUSAL IS RECORDED WITH ITS REASON AND NOTHING IS SENT — the obligation's own requirement
     * that a sync which cannot reach its channel fails VISIBLY rather than silently.
     *
     * The credential is deliberately absent, which is the refusal that happens BEFORE any transport
     * is consulted. So this case also proves there is no egress on the refusal path: a transport is
     * passed and the recorder asserts it was never called.
     */
    public function test_a_refused_push_sends_nothing_and_records_the_reason(): void
    {
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $product = $this->product(self::STORE_A);
        $this->publish(self::STORE_A, $channel, $product);
        $this->mapping(self::STORE_A, $product);

        $answer = $this->runner()->syncProduct(self::STORE_A, $channel, $product, $this->transport());

        $this->assertSame(ChannelOutboundSync::REFUSED_NO_CREDENTIAL, $answer['outcome']);
        $this->assertSame(ChannelSyncReason::REFUSED, $answer['state']);
        $this->assertSame([], $this->sent, 'the refusal happened before anything was dialled');

        $row = $this->ledger()->stateFor(self::STORE_A, $channel, $product);
        $this->assertSame(ChannelSyncReason::REFUSED, $row['state']);
        $this->assertSame(ChannelOutboundSync::REFUSED_NO_CREDENTIAL, $row['outcome']);

        // The operator's own `missing` field is kept, and names WHAT is absent rather than a value.
        $this->assertStringContainsString('shopify_access_token', (string) $row['detail']);
        $this->assertStringNotContainsString('shpat_', (string) $row['detail'],
            'a credential VALUE must never reach the ledger');
    }

    /**
     * A CHANNEL THIS STORE DOES NOT OWN IS NOT SENT TO **AND NOT RECORDED**.
     *
     * A ledger row carries `store_id` and `channel_id` together, so writing one for a foreign
     * channel id would be this store making a record about somebody else's channel — and the row
     * would then appear on this merchant's own screen. `$channelId` arrives from a URL, which is
     * exactly the caller-supplied input CLAUDE.md records four defects from.
     */
    public function test_a_foreign_channel_is_neither_pushed_to_nor_recorded(): void
    {
        [$foreignChannel, $foreignProduct] = $this->pushableProduct(self::STORE_B);

        $answer = $this->runner()->syncProduct(self::STORE_A, $foreignChannel, $foreignProduct, $this->transport());

        $this->assertSame(ChannelSyncRunner::NOT_THIS_STORES_CHANNEL, $answer['outcome']);
        $this->assertSame([], $this->sent);
        $this->assertSame(0, DB::table(ChannelSyncLedger::TABLE)->count(),
            'store A wrote a sync row keyed on store B\'s channel');

        // AND THE PREMISE: the channel really is pushable — for the store that owns it. Without
        // this the case would pass against a channel that was simply broken.
        $control = $this->runner()->syncProduct(self::STORE_B, $foreignChannel, $foreignProduct, $this->transport());
        $this->assertSame(ChannelOutboundSync::PUSHED, $control['outcome']);
    }

    /**
     * A RUN STOPS ON THE FIRST REFUSAL THAT IS ABOUT THE **CHANNEL**, and records the one row that
     * says why — rather than making fifty identical passes and writing fifty identical rows.
     */
    public function test_a_channel_wide_refusal_stops_the_run_after_one_attempt(): void
    {
        $channel = $this->readyShopifyChannel(self::STORE_A);

        foreach (range(1, 3) as $i) {
            $product = $this->product(self::STORE_A);
            $this->publish(self::STORE_A, $channel, $product);
            $this->mapping(self::STORE_A, $product, 7300 + $product);
        }

        // No credential: every product would answer refused_no_verified_credential identically.
        $result = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport());

        $this->assertSame(1, $result['attempted'], 'the run carried on past a channel-wide refusal');
        $this->assertSame(ChannelOutboundSync::REFUSED_NO_CREDENTIAL, $result['stopped_on']);
        $this->assertSame(2, $result['remaining']);
        $this->assertSame([], $this->sent);
        $this->assertSame(1, DB::table(ChannelSyncLedger::TABLE)->count());
    }

    /**
     * AND THE OTHER DIRECTION, which is the half that makes the stop list a SAFE set rather than a
     * list of everything: a PER-PRODUCT refusal must not stop a run over a catalogue that is
     * otherwise publishable, and neither must a one-off provider failure.
     */
    public function test_a_per_product_failure_does_not_stop_the_run(): void
    {
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->credential(self::STORE_A);

        $products = [];

        foreach (range(1, 3) as $i) {
            $product = $this->product(self::STORE_A);
            $this->publish(self::STORE_A, $channel, $product);
            $this->mapping(self::STORE_A, $product, 7400 + $product);
            $products[] = $product;
        }

        // Every provider call fails: `refused_provider_call_failed` is NOT a channel-wide refusal,
        // because one hiccup on one product is not evidence about the next one.
        $result = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport(succeeds: false));

        $this->assertSame(3, $result['attempted']);
        $this->assertSame(3, $result['failed']);
        $this->assertSame(0, $result['synced']);
        $this->assertSame('', $result['stopped_on']);
        $this->assertSame(0, $result['remaining']);
        $this->assertCount(3, $this->sent);

        foreach ($products as $product) {
            $this->assertSame(
                ChannelSyncReason::FAILED,
                $this->ledger()->stateFor(self::STORE_A, $channel, $product)['state']
            );
        }
    }

    /**
     * A SECOND RUN MAKES PROGRESS INSTEAD OF RE-PUSHING WHAT IS ALREADY IN STEP.
     *
     * The cap exists so a large catalogue cannot kill the request (`ChannelSyncRunner`'s header),
     * and a cap with no skipping would push the same first N products for ever — the merchant would
     * press repeatedly and never reach the rest. Both halves are driven: skipping by default, and
     * `includeAlreadySynced` re-publishing everything, which is the bulk-price-change case.
     */
    public function test_a_second_run_skips_what_is_in_step_unless_everything_is_asked_for(): void
    {
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->credential(self::STORE_A);

        foreach (range(1, 2) as $i) {
            $product = $this->product(self::STORE_A);
            $this->publish(self::STORE_A, $channel, $product);
            $this->mapping(self::STORE_A, $product, 7500 + $product);
        }

        $first = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport());
        $this->assertSame(2, $first['synced']);

        $this->sent = [];
        $second = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport());

        $this->assertSame(0, $second['attempted'], 'a product already in step was pushed again');
        $this->assertSame([], $this->sent);

        $this->sent = [];
        $third = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport(), includeAlreadySynced: true);

        $this->assertSame(2, $third['attempted']);
        $this->assertCount(2, $this->sent);
    }

    /**
     * THE CAP IS REAL AND THE REMAINDER IS REPORTED.
     *
     * The figure is read from the constant rather than written out again — a second copy of a figure
     * is this project's standing hazard — and the catalogue is built one product past it, which is
     * the smallest fixture that can tell "capped" from "ran out of products".
     */
    public function test_a_run_is_capped_and_says_how_many_are_left(): void
    {
        $channel = $this->readyShopifyChannel(self::STORE_A);
        $this->credential(self::STORE_A);

        $wanted = ChannelSyncRunner::MAX_PER_RUN + 1;

        foreach (range(1, $wanted) as $i) {
            $product = $this->product(self::STORE_A);
            $this->publish(self::STORE_A, $channel, $product);
            $this->mapping(self::STORE_A, $product, 7600 + $product);
        }

        $result = $this->runner()->syncChannel(self::STORE_A, $channel, $this->transport());

        $this->assertSame(ChannelSyncRunner::MAX_PER_RUN, $result['attempted']);
        $this->assertSame(1, $result['remaining'],
            'the merchant was not told that work was left, so the remainder reads as lost');
        $this->assertCount(ChannelSyncRunner::MAX_PER_RUN, $this->sent);
    }

    // ---- THE STOCK HALF OF THE PAYLOAD ------------------------------------------------------ //

    /**
     * STOCK GOES OUT UNDER THE SAME DECLARATION AS PRICE, AND ONLY FOR A PRODUCT WHOSE STOCK IS
     * MAINTAINED.
     *
     * `ChannelOutboundSync`'s header reserved this (*"an oversell decision"*) and the premise is
     * what changed: the push already requires `ChannelDataOwnership::authorityFor()` to answer
     * `PLATFORM`, which IS the merchant declaring that this platform's figures are authoritative for
     * that channel. Sending the price under that declaration and withholding the stock honours half
     * of it and leaves the channel selling at our price out of its own stock figure.
     *
     * THE SECOND CONDITION IS THE ONE THAT WOULD HAVE DONE REAL HARM. A store with
     * `stock_management` off carries `product_stock = 0` on every simple product with no merchant
     * decision behind it (`OrderController::store()` records that measurement), so publishing those
     * zeroes would withdraw the merchant's whole catalogue from sale on the channel. An untracked
     * product therefore sends NO stock key at all — omitted rather than null, because a provider
     * reading null as zero is the same withdrawal by another route.
     */
    public function test_a_tracked_products_stock_is_published_and_an_untracked_products_is_not(): void
    {
        [$trackedChannel, $tracked] = $this->pushableProduct(self::STORE_A, stock: 7, tracks: 1);

        $this->assertSame(
            ChannelOutboundSync::PUSHED,
            $this->runner()->syncProduct(self::STORE_A, $trackedChannel, $tracked, $this->transport())['outcome']
        );

        $this->assertArrayHasKey('inventory_quantity', $this->sent[0]['body']['product']);
        $this->assertSame(7, $this->sent[0]['body']['product']['inventory_quantity']);

        // The same channel, a product whose stock nobody is counting.
        $untracked = $this->product(self::STORE_A, 100.0, 0, 0);
        $this->publish(self::STORE_A, $trackedChannel, $untracked);
        $this->mapping(self::STORE_A, $untracked, 7800 + $untracked);

        $this->sent = [];

        $this->assertSame(
            ChannelOutboundSync::PUSHED,
            $this->runner()->syncProduct(self::STORE_A, $trackedChannel, $untracked, $this->transport())['outcome']
        );

        $this->assertArrayNotHasKey('inventory_quantity', $this->sent[0]['body']['product'],
            'a zero from a store that does not count stock would withdraw the whole catalogue from '
            . 'sale on the channel');
        $this->assertArrayHasKey('price', $this->sent[0]['body']['product'],
            'and the price still goes out: an untracked product is publishable, it just has no '
            . 'stock figure worth publishing');
    }

    // ---- THE RUNNER IS THE ONLY TRIGGER, AND THAT IS ASSERTED RATHER THAN DESCRIBED -------- //

    /**
     * `ChannelOutboundSync::push()` IS CALLED FROM EXACTLY ONE PLACE IN `app/`.
     *
     * `J292` is *"who triggers a push"* and the answer is "the merchant, through
     * `ChannelSyncRunner`". A second caller — a scheduled command, a model observer, a queue job —
     * would answer that question again by implication and without a decision, and it would also
     * bypass the ledger, since the runner is what joins the push to its record. So the census is
     * over the SAFE set: one file may call it, and that file is named.
     *
     * Comments are stripped, because this file's own subject is discussed in prose all over the
     * namespace and a census that reads its own commentary has produced three false readings in
     * this project.
     */
    public function test_the_runner_is_the_only_caller_of_the_push_door(): void
    {
        $callers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file), '/');
            $source = $this->sourceWithoutComments($relative);

            if (preg_match('/->\s*push\s*\(/', $source) === 1) {
                $callers[] = $relative;
            }
        }

        $this->assertSame(['app/Support/Channels/ChannelSyncRunner.php'], $callers,
            'J292 — who triggers an outbound push — is answered by ChannelSyncRunner and by nothing '
            . 'else. A second caller answers it again by implication, and bypasses the ledger that '
            . 'makes a refusal visible to the merchant.');
    }

    /** @return array<int, string> */
    private function phpFilesUnder(string $dir): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        ) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
