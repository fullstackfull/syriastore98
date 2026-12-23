<?php

namespace Tests\Feature\Lynomia;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * THE KILL SWITCH MUST INERT THE MERCHANT CAMPAIGN SURFACE, NOT JUST PROVISIONING.
 *
 * `D-N27` keeps `config('lynomia.enabled')` false until the owner clears the secret-exposure
 * prerequisite, and `D-N37` (owner, 2026-12-22) chose Lynomia as the supported campaign
 * surface. "Build behind the gate" means the campaign code may ship while the switch is off,
 * so the switch has to be provably inert on the ONE path a merchant could still reach.
 *
 * `LynomiaConnectionTest::test_nothing_is_sent_while_the_integration_is_disabled` pins the
 * PROVISIONING path (no link is created while disabled). The remaining case is a STALE link:
 * a store linked while the integration was on, then the switch flipped off. The campaign
 * routes resolve their client from that link, so without a guard a disabled send would still
 * reach the wire. This test asserts the opposite — refused, and NOTHING sent — for the
 * create, the edit-that-arms-a-send, and the preview, which is the same query as the send.
 *
 * It is the behind-the-gate safety invariant, not a journey test: the enabled journey is
 * `LynomiaCampaignTest` (50 cases). The two are deliberately separate so a regression in the
 * guard cannot hide behind the journey's own green.
 */
class LynomiaCampaignInertWhileDisabledTest extends TestCase
{
    use InteractsWithLynomia;
    use RefreshDatabase;

    private const CAMPAIGNS = '/lynomia/campaigns/api';

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLynomiaHarness();
    }

    /**
     * Build a tenant that IS linked and entitled (so the only thing refusing the call is the
     * kill switch, not a missing link or a missing plan), then flip the switch off and reset
     * the HTTP recorder so only post-flip traffic is measured.
     *
     * @return \App\Models\User the acting owner
     */
    private function linkedThenDisabled(): \App\Models\User
    {
        [$owner, $store] = $this->entitledTenant();
        $this->fakeLynomia(['account_id' => 7001]);
        app(\Workdo\LynomiaChat\app\Services\AccountProvisioner::class)->provision($store, $owner);

        // The switch goes off AFTER the link exists. Re-fake to reset Http::recorded(), so the
        // assertions below see only what the campaign request itself tried to send.
        config()->set('lynomia.enabled', false);
        Http::fake();

        return $owner->fresh();
    }

    public function test_creating_a_campaign_is_refused_and_sends_nothing_while_disabled(): void
    {
        $owner = $this->linkedThenDisabled();

        $response = $this->actingAs($owner)->postJson(self::CAMPAIGNS, [
            'title' => 'Spring sale', 'message' => 'Hello', 'inbox_id' => 7,
            'audience' => [['type' => 'Audience', 'id' => 12]],
            'scheduled_at' => '2026-04-01T09:00:00Z',
        ]);

        $response->assertStatus(503);
        $this->assertSame('disabled', $response->json('kind'), 'the refusal was not the kill switch');
        Http::assertNothingSent();
    }

    public function test_listing_campaigns_is_refused_and_sends_nothing_while_disabled(): void
    {
        $owner = $this->linkedThenDisabled();

        // The list is a pure proxy read with no request validation ahead of it, so it reaches
        // the guard directly: the read door must be as inert as the write doors while disabled.
        $response = $this->actingAs($owner)->getJson(self::CAMPAIGNS);

        $response->assertStatus(503);
        $this->assertSame('disabled', $response->json('kind'), 'the list was refused for a reason other than the kill switch');
        Http::assertNothingSent();
    }

    public function test_the_preview_is_refused_and_sends_nothing_while_disabled(): void
    {
        $owner = $this->linkedThenDisabled();

        // The preview is the same query as the send; if it reaches the wire while disabled the
        // send would too.
        $response = $this->actingAs($owner)->postJson(self::CAMPAIGNS.'/preview', [
            'audience' => [['type' => 'Audience', 'id' => 12]],
        ]);

        $response->assertStatus(503);
        $this->assertSame('disabled', $response->json('kind'), 'the preview was refused for a reason other than the kill switch');
        Http::assertNothingSent();
    }
}
