<?php

namespace Tests\Contract;

use App\Models\Store;
use App\Models\StoreNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * LANE N — A 404 FROM THE NOTIFICATION READ DOORS MUST CARRY THIS API'S OWN ENVELOPE.
 * =================================================================================================
 *
 * THIS IS A CROSS-REPO REQUIREMENT THAT THE CLIENT CREATED BY FIXING ITS OWN HALF, and it is pinned
 * here because nothing on the server states it. Read from the shipped admin app
 * (`StoreSyria_app98`, read-only) on 2026-12-06:
 *
 *   `NotificationReadState.supportAfterFailure(current, reason, {required carriedApiEnvelope})`
 *   latches `NotificationReadSupport.deviceOnly` — "this server does not have the endpoint", after
 *   which the app makes NO further read-state request for the rest of the session — when
 *   `reason == FailureReason.notFound` **and `carriedApiEnvelope` is false**.
 *
 *   `carriedApiEnvelope` is set by the network layer from `apiEnvelopePresent(body)`
 *   (`lib/network/result.dart`), which whitelists a recognised `status` or `success` key and treats
 *   EVERYTHING ELSE as a routing answer by default — an unparseable body, an empty body, a proxy's
 *   HTML page, a JSON array, and Laravel's own `{"message":"The route … could not be found."}`.
 *
 * SO THE DISTINCTION THE CLIENT NOW DRAWS IS THE BODY, NOT THE STATUS CODE. A handler 404 that
 * carries the envelope is read as "that row is gone" and costs one notification; a 404 without it
 * is read as "this build is talking to an old server" and costs the whole session's server-backed
 * read state, silently.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WOULD BREAK IT, AND WHY A STATUS-CODE ASSERTION WOULD NOT SAY SO
 * -------------------------------------------------------------------------------------------------
 *
 * `MerchantNotificationController::apiMarkRead()` answers its 404 through
 * `ApiResponser::error(..., 404)`, which emits `{status: 0, …}`. An `abort(404)` or a
 * `response()->noContent(404)` in its place would be the same status code, the same "refused" in
 * every existing status assertion, and a session-wide regression in the shipped app. That is the
 * CLAUDE.md rule arriving on a wire format: key the assertion on the REASON, not on the code.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CLIENT ROW THIS REPLACES
 * -------------------------------------------------------------------------------------------------
 *
 * `MerchantNotificationController::apiMarkRead()`'s docblock reported the client as latching
 * `deviceOnly` on **404 alone**, which was true when it was measured and is no longer: the app has
 * since taken `carriedApiEnvelope`. That docblock is corrected in the same commit as this file, and
 * `docs/development/phase-2/LANE-N-CLIENT-SIDE-FINDINGS-FOR-LANE-J.md` carries the cross-repo entry
 * for `LANE-J-BACKEND-CONTRACT-REQUESTS.md`, which lives in the app repository this lane may read
 * but must not write.
 */
class NotificationRefusalCarriesTheApiEnvelopeContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MARK_ONE = '/api/admin/notification/mark-as-read';

    /**
     * The three refusals this door can answer, each asserted to carry the envelope.
     *
     * A STATUS KEY THE CLIENT RECOGNISES, not merely a non-empty body: `apiEnvelopePresent()`
     * requires `status` (or `success`) to be present AND to be a value it reads — an explicit null
     * or an unrecognised value is "no answer" there, so this asserts the parsed integer.
     */
    public function test_every_404_from_the_single_mark_door_carries_a_status_the_client_recognises(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);
        $absent = (int) DB::table('store_notifications')->max('id') + 1000;

        /* A real row of ANOTHER tenant: refused by the read predicate rather than by its absence,
           which is the third way this door reaches 404. */
        [, $otherStore] = $this->makeTenant();
        $foreign = $this->notificationIn($otherStore);

        foreach ([
            'an absent row' => $absent,
            'an unparseable id' => $notification->id . 'abc',
            'another tenant\'s row' => $foreign->id,
        ] as $why => $posted) {
            $response = $this->asUser($merchant)->postJson(self::MARK_ONE, [
                'store_id' => (string) $store->id,
                'notification_id' => $posted,
            ]);

            $this->assertSame(404, $response->getStatusCode(),
                $why . ' no longer answers 404, so this file is measuring the wrong shape');

            $body = $response->json();

            $this->assertIsArray($body, $why . ' answered a body the client cannot parse as a map, '
                . 'which it reads as a ROUTING failure and which turns server-backed read state '
                . 'off for the whole session');

            $this->assertArrayHasKey('status', $body, $why . ' answered a 404 with no `status` '
                . 'key. `apiEnvelopePresent()` whitelists the envelope and treats every other '
                . 'shape as "this server does not have the endpoint" — so the shipped app would '
                . 'stop writing read state for the rest of the session, silently.');

            $this->assertSame(0, (int) $body['status'], $why . ' answered a status the client does '
                . 'not read as a refusal');

            /* AND NO COUNT ON A REFUSAL: the client reads an absent `unread_count` as "keep what
               you have", so a `0` meaning "unknown" would clear the merchant's badge. */
            $this->assertNull($response->json('data.unread_count'),
                $why . ' carried a count the client would adopt as the truth');

            $this->assertFalse(
                (bool) DB::table('store_notifications')->where('id', $notification->id)->value('is_read'),
                $why . ' marked the merchant\'s own unrelated row'
            );
        }
    }

    /**
     * THE POSITIVE CONTROL. Without it every assertion above is also satisfied by a door that
     * refuses everybody — and a 404 for a row the merchant really may mark would be the same
     * session-wide client regression by a different route.
     */
    public function test_the_same_door_still_marks_a_row_the_merchant_may_mark(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $notification = $this->notificationIn($store);

        $response = $this->asUser($merchant)->postJson(self::MARK_ONE, [
            'store_id' => (string) $store->id,
            'notification_id' => $notification->id,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $response->json('status'));
        $this->assertTrue(
            (bool) DB::table('store_notifications')->where('id', $notification->id)->value('is_read')
        );
    }

    /** @return array{0: User, 1: Store} */
    private function permittedTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()`. `order_created` is the type `Manage Order` makes readable. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Order');

        return [User::findOrFail($merchant->id), $store];
    }

    private function notificationIn(Store $store, string $type = 'order_created'): StoreNotification
    {
        return StoreNotification::forceCreate([
            'store_id' => $store->id,
            'type' => $type,
            'title' => 'LANE-N ' . $type,
            'message' => 'LANE-N message for ' . $type,
            'is_read' => false,
        ]);
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $user->createToken('auth_token')->plainTextToken
        );
    }
}
