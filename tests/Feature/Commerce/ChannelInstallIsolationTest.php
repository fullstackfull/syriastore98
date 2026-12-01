<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `P04-CH-01` OBLIGATION 5 — `عزل التكاملات غير الجاهزة حتى لا توقف المتجر`.
 * =================================================================================================
 *
 * "Isolate integrations that are not ready, so they do not stop the store." Read from source:
 * `DECISION-ID-REGISTER.md` §04-G, fifth bullet.
 *
 * WHERE THE STORE-FACING SURFACES STAND, MEASURED BEFORE ANYTHING WAS CHANGED. A tokenizer census of
 * every `Http::` call site in `app/Http/Controllers/` and `app/Services/` — 24 sites, each judged by
 * whether it sits inside a `try` block — reported the channel integrations as **already isolated
 * where they face a shopper**: both Delivery Syria paths are wrapped, and `ZidProcessEvents` catches
 * per event AND per order, so one bad payload or one unreachable courier stops neither the batch nor
 * the store. **That census was keyed on a spelling twice before it was right** — `try {` missed
 * `try{`, and counting the `Http` token alone counted the `use` statement — so the first two
 * readings were wrong in opposite directions. The population is four unisolated channel sites, all
 * in the Zid OAuth install, and three of them are the subject here.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE PLACE A NOT-READY INTEGRATION IS LEFT HALF-CONNECTED
 * -------------------------------------------------------------------------------------------------
 *
 * `ZidOAuthController::callback()` is the install flow. In order it: exchanges the OAuth code,
 * fetches the merchant's profile, **writes `zid_stores`** — and only THEN subscribes three webhooks
 * in a `foreach`:
 *
 *     $events = ['order.create', 'order.status.update', 'order.payment_status.update'];
 *     foreach ($events as $event) {
 *         $r = Http::withHeaders($headers)->post('.../managers/webhooks', [...]);
 *         Log::info("Zid subscribe $event", ['status' => $r->status(), ...]);
 *     }
 *
 * A `ConnectionException` from the FIRST subscription aborts the loop. The `zid_stores` row is
 * already committed, so the integration is **recorded as connected while receiving only some of its
 * events, or none** — and because the throw happens before `Log::info`, there is no record of which
 * subscriptions are missing. `ZidProcessEvents` then has nothing to process for that store, so
 * orders never reach Delivery Syria and the installation looks healthy from every screen.
 *
 * That is the obligation's own failure mode: an integration that is not ready, left in a state that
 * quietly stops working. The isolation is per EVENT, because the events are independent
 * subscriptions and two of three is strictly better than none.
 *
 * WHAT IS DELIBERATELY NOT CHANGED, because it is the owner's and not a one-line reader change:
 *   - whether a partial install should be ROLLED BACK (deleting `zid_stores` is destroying a
 *     merchant's stored credentials on a transient network error);
 *   - whether it should be RETRIED, and on what schedule;
 *   - whether the merchant should be shown an error instead of the success redirect.
 * All three change what a merchant's integration does. This slice makes the state **visible and
 * non-fatal** instead of silent and partial, which is what "isolate" asks for.
 */
final class ChannelInstallIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = 'https://api.zid.sa/v1/managers/account/profile';

    private const WEBHOOKS = 'https://api.zid.sa/v1/managers/webhooks';

    /** The install flow reaches the webhook loop only with a code, a session link and two good calls. */
    private function arriveAtTheWebhookLoop(): void
    {
        $this->withSession(['ds_link' => ['merchant_id' => 'M1', 'secret' => 'S1']]);
    }

    /**
     * @param  callable|array  $webhookAnswer
     */
    private function fakeZid($webhookAnswer): void
    {
        Http::fake([
            'oauth.zid.sa/oauth/token' => Http::response([
                'authorization' => 'auth-token',
                'access_token' => 'manager-token',
                'refresh_token' => 'refresh-token',
                'expires_in' => 3600,
            ], 200),
            self::PROFILE => Http::response(['user' => ['store' => ['id' => 'zid-store-77']]], 200),
            self::WEBHOOKS => $webhookAnswer,
        ]);
    }

    // ------------------------------------------------------------------ the premise

    /**
     * PREMISE: the happy path really does reach the loop and subscribe all three.
     *
     * Without this, every assertion below could pass because the flow aborted earlier — the shape
     * where a test proves the absence of something it never reached.
     */
    public function test_premise_a_clean_install_subscribes_all_three_events_and_records_the_store(): void
    {
        $this->arriveAtTheWebhookLoop();
        $this->fakeZid(Http::response(['ok' => true], 200));

        $this->get('/zid/oauth/callback?code=abc');

        $this->assertSame(
            1,
            DB::table('zid_stores')->where('store_id', 'zid-store-77')->count(),
            'the install did not record the store, so this test never reached the webhook loop'
        );

        $subscribed = 0;
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'managers/webhooks')) {
                $subscribed++;
            }
        }

        $this->assertSame(3, $subscribed, 'a clean install must subscribe all three order events');
    }

    // ------------------------------------------------------------------ the isolation

    /**
     * THE FINDING: ONE UNREACHABLE SUBSCRIPTION MUST NOT ABORT THE OTHER TWO.
     *
     * The first `order.create` POST throws; the two after it must still be attempted. Before the
     * fix the loop aborted on the throw, leaving a committed `zid_stores` row subscribed to nothing.
     */
    public function test_one_unreachable_subscription_does_not_abandon_the_others(): void
    {
        $this->arriveAtTheWebhookLoop();

        $calls = 0;
        $this->fakeZid(function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(['ok' => true], 200);
        });

        $this->get('/zid/oauth/callback?code=abc');

        $this->assertSame(
            3,
            $calls,
            'A ConnectionException on the first subscription abandoned the remaining events. The '
            . '`zid_stores` row is already committed at this point, so the integration is recorded '
            . 'as connected while receiving only some of its events -- or none.'
        );
    }

    /**
     * AND THE WHOLE INSTALL MUST NOT 500 WHEN EVERY SUBSCRIPTION IS UNREACHABLE.
     *
     * A throw out of the loop reaches Laravel's handler, so the merchant sees a server error on a
     * flow whose earlier failures are deliberately expressed as `abort(400, ...)` with a readable
     * Arabic message. An unreachable third party must not present as a broken store.
     */
    public function test_a_wholly_unreachable_webhook_endpoint_does_not_break_the_install_response(): void
    {
        $this->arriveAtTheWebhookLoop();
        $this->fakeZid(fn () => throw new ConnectionException('Connection refused'));

        $response = $this->get('/zid/oauth/callback?code=abc');

        $this->assertNotSame(
            500,
            $response->getStatusCode(),
            'an unreachable Zid webhook endpoint answered the merchant with a server error'
        );
        $this->assertSame(
            1,
            DB::table('zid_stores')->where('store_id', 'zid-store-77')->count(),
            'the credentials the merchant just granted must still be stored: discarding them on a '
            . 'transient network error is a worse outcome, and rolling back is the owner\'s call'
        );
    }

    /**
     * A FAILED SUBSCRIPTION MUST LEAVE A RECORD, or the half-connected state is silent.
     *
     * `Log::info` sits AFTER the POST, so a throw produced no line at all: the state was not merely
     * partial, it was unobservable. This asserts a warning names the event that could not be
     * subscribed -- the minimum an operator needs to tell "connected" from "connected and deaf".
     */
    public function test_a_subscription_that_could_not_be_attempted_is_logged_as_a_warning(): void
    {
        $this->arriveAtTheWebhookLoop();
        $this->fakeZid(fn () => throw new ConnectionException('Connection refused'));

        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->level . ': ' . $message->message . ' ' . json_encode($message->context);
        });

        $this->get('/zid/oauth/callback?code=abc');

        $warnings = array_values(array_filter($logged, fn ($l) => str_starts_with($l, 'warning')));

        $this->assertNotEmpty(
            $warnings,
            'No warning was logged for a subscription that could not be attempted, so a store '
            . 'recorded as connected and receiving no events leaves no trace anywhere.'
        );

        foreach (['order.create', 'order.status.update', 'order.payment_status.update'] as $event) {
            $this->assertNotEmpty(
                array_filter($warnings, fn ($l) => str_contains($l, $event)),
                "the warning does not name `{$event}`, so an operator cannot tell which "
                . 'subscriptions are missing'
            );
        }
    }
}
