<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioExport;
use App\Models\AppStudioProject;
use App\Models\AppStudioTemplateVersion;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\AppStudio\AppStudioProjectService;
use App\Support\AppStudio\AppStudioCommercialActivation;
use App\Support\Control\FeatureControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-06) — the Super Admin App Builder operations doors.
 *
 * Every door is OPERATOR-ONLY and platform-wide: a merchant, shopper or driver principal is refused
 * with HTTP 200 `status:0` (never 401, which force-logs-out the shipped Flutter app). The gate is the
 * existing super-admin role (`UserPolicy::isOperator`, operator-first — `isAbleTo()` alone refuses the
 * operator), so no new commercial permission is invented. The commercial-activation gate is OFF by
 * default and server-enforced: the activation action is refused while the operator-set entitlement flag
 * is off, and only an operator turning the flag ON (through the existing feature-control mechanism) opens
 * it. No pricing, quota or licensing decision is made here.
 *
 * @see \App\Http\Controllers\Api\AppStudioOperatorController
 */
final class AppStudioSuperAdminOpsTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const TEMPLATE_VERSIONS = '/api/admin/app-studio/operator/template-versions';
    private const HEALTH = '/api/admin/app-studio/operator/health';
    private const JOBS = '/api/admin/app-studio/operator/jobs';
    private const ARTIFACTS = '/api/admin/app-studio/operator/artifacts';
    private const AUDIT = '/api/admin/app-studio/operator/audit';
    private const COMMERCIAL = '/api/admin/app-studio/operator/commercial-activation';

    private function bearer(object $owner)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $owner->createToken('auth_token')->plainTextToken);
    }

    /** A merchant token: passes custom.auth into the web guard, but is not an operator. */
    private function merchantToken()
    {
        [$merchant] = $this->makeTenant();

        return $this->bearer(User::find($merchant->id));
    }

    /** A customer token: passes custom.auth into the customers guard, auth('web') null. */
    private function customerToken()
    {
        [, $store] = $this->makeTenant();
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-ops@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);

        return $this->bearer($customer);
    }

    /** A driver token: passes custom.auth into the deliveryboy guard, auth('web') null. */
    private function driverToken()
    {
        [$merchant, $store] = $this->makeTenant();
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ops@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        return $this->bearer($driver);
    }

    private function seedTemplateVersion(string $status = AppStudioTemplateVersion::STATUS_DRAFT, string $version = '1.0.0'): AppStudioTemplateVersion
    {
        return AppStudioTemplateVersion::create([
            'template_id' => (string) config('app_studio.template_id'),
            'version' => $version,
            'status' => $status,
            'tree_sha256' => hash('sha256', 'tree-' . $version),
            'generator_version' => '1.0.0',
            'image_ref' => 'generator@sha256:' . str_repeat('a', 64),
            'released_at' => now(),
            'notes' => 'seed',
        ]);
    }

    /** A project plus one export in a named state, for the health/jobs/artifacts doors. */
    private function seedProjectWithExport(string $state = AppStudioExport::STATE_QUEUED, array $extra = []): AppStudioExport
    {
        [$owner, $store] = $this->makeTenant();
        $project = (new AppStudioProjectService())->createForStore((int) $store->id, (int) $owner->id);

        $export = new AppStudioExport();
        $export->project_id = (int) $project->id;
        $export->revision_id = 1;
        $export->template_version = '1.0.0';
        $export->generator_version = '1.0.0';
        $export->state = $state;
        $export->attempts = 0;
        $export->deliver_after = now();
        $export->forceFill($extra);
        $export->save();

        return $export;
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Authorization — every door refuses a non-operator 200 status:0 (never 401).
     * ------------------------------------------------------------------------------------------
     */

    public static function doorProvider(): array
    {
        return [
            'template-versions' => ['GET', self::TEMPLATE_VERSIONS],
            'health' => ['GET', self::HEALTH],
            'jobs' => ['GET', self::JOBS],
            'artifacts' => ['GET', self::ARTIFACTS],
            'audit' => ['GET', self::AUDIT],
            'commercial-get' => ['GET', self::COMMERCIAL],
            'commercial-post' => ['POST', self::COMMERCIAL],
        ];
    }

    /** @dataProvider doorProvider */
    public function test_a_merchant_is_refused_every_operator_door(string $method, string $path): void
    {
        $r = $this->merchantToken()->json($method, $path);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    /** @dataProvider doorProvider */
    public function test_a_shopper_is_refused_every_operator_door(string $method, string $path): void
    {
        $r = $this->customerToken()->json($method, $path);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    /** @dataProvider doorProvider */
    public function test_a_driver_is_refused_every_operator_door(string $method, string $path): void
    {
        $r = $this->driverToken()->json($method, $path);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Template version management.
     * ------------------------------------------------------------------------------------------
     */

    public function test_an_operator_lists_template_versions_with_status(): void
    {
        $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_SUPPORTED, '1.0.0');
        $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_DRAFT, '1.1.0');
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::TEMPLATE_VERSIONS);
        $r->assertOk()->assertJsonPath('status', 1);
        $versions = $r->json('data.versions');
        $this->assertCount(2, $versions);
        $this->assertArrayHasKey('status', $versions[0]);
        $this->assertArrayHasKey('usable', $versions[0]);
        // Secret-free: no image build secrets beyond the public ref/hash; no manifest content.
        $this->assertArrayNotHasKey('manifest_json', $versions[0]);
    }

    public function test_an_operator_marks_a_draft_version_supported(): void
    {
        $version = $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_DRAFT, '1.0.0');
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/' . $version->id, [
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
        ]);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.outcome', 'updated')
            ->assertJsonPath('data.version.status', AppStudioTemplateVersion::STATUS_SUPPORTED);

        $this->assertSame(
            AppStudioTemplateVersion::STATUS_SUPPORTED,
            AppStudioTemplateVersion::find($version->id)->status
        );
    }

    public function test_an_operator_deprecates_a_supported_version(): void
    {
        $version = $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_SUPPORTED, '1.0.0');
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/' . $version->id, [
            'status' => AppStudioTemplateVersion::STATUS_DEPRECATED,
        ]);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.version.status', AppStudioTemplateVersion::STATUS_DEPRECATED);
    }

    public function test_marking_a_version_backward_is_refused_not_a_500(): void
    {
        $version = $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_DEPRECATED, '1.0.0');
        $operator = $this->makePlatformAdmin();

        // deprecated -> supported is a backward move; the model guard (I-6) forbids it.
        $r = $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/' . $version->id, [
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
        ]);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'rejected');
        $this->assertSame(
            AppStudioTemplateVersion::STATUS_DEPRECATED,
            AppStudioTemplateVersion::find($version->id)->status
        );
    }

    public function test_an_unknown_status_is_refused(): void
    {
        $version = $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_DRAFT, '1.0.0');
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/' . $version->id, [
            'status' => 'banana',
        ]);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'rejected');
    }

    public function test_a_missing_version_is_a_not_found_refusal(): void
    {
        $operator = $this->makePlatformAdmin();
        $r = $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/99999', [
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
        ]);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_found');
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Generator health + queue/worker monitoring.
     * ------------------------------------------------------------------------------------------
     */

    public function test_the_health_door_reports_queue_depth_and_in_flight(): void
    {
        $this->seedProjectWithExport(AppStudioExport::STATE_QUEUED);
        $this->seedProjectWithExport(AppStudioExport::STATE_RUNNING, [
            'claimed_by' => 42, 'lease_expires_at' => now()->addMinutes(5), 'started_at' => now(),
        ]);
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::HEALTH);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.queue.depth', 1)
            ->assertJsonPath('data.queue.in_flight', 1);
        $this->assertArrayHasKey('generator_configured', $r->json('data'));
        $this->assertArrayHasKey('exports_by_state', $r->json('data'));
        $this->assertIsArray($r->json('data.in_flight_detail'));
    }

    public function test_the_health_door_flags_an_expired_lease(): void
    {
        $this->seedProjectWithExport(AppStudioExport::STATE_RUNNING, [
            'claimed_by' => 7, 'lease_expires_at' => now()->subMinutes(5), 'started_at' => now()->subMinutes(20), 'attempts' => 1,
        ]);
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::HEALTH);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.queue.stuck_leases', 1);
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Job history + failure diagnostics.
     * ------------------------------------------------------------------------------------------
     */

    public function test_the_jobs_door_reports_failure_class_without_leaking_internals(): void
    {
        $this->seedProjectWithExport(AppStudioExport::STATE_FAILED, [
            'failure_class' => 'platform_error', 'last_error' => 'lease_exhausted', 'finished_at' => now(), 'attempts' => 3,
        ]);
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::JOBS);
        $r->assertOk()->assertJsonPath('status', 1);
        $jobs = $r->json('data.jobs');
        $this->assertNotEmpty($jobs);
        $this->assertSame('platform_error', $jobs[0]['failure_class']);
        // Never a stored archive path or a signing secret to the client.
        $this->assertArrayNotHasKey('archive_path', $jobs[0]);
        $this->assertArrayNotHasKey('dedupe_key', $jobs[0]);
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Artifact lifecycle (retention / prune status).
     * ------------------------------------------------------------------------------------------
     */

    public function test_the_artifacts_door_reports_retention_and_counts(): void
    {
        $this->seedProjectWithExport(AppStudioExport::STATE_SUCCEEDED, [
            'archive_path' => 'exports/1/app.zip', 'archive_sha256' => hash('sha256', 'a'),
            'finished_at' => now(), 'expires_at' => now()->addDays(30),
        ]);
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::ARTIFACTS);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.succeeded', 1)
            ->assertJsonPath('data.with_archive', 1);
        $this->assertSame((int) config('app_studio.export_retention_days'), $r->json('data.retention_days'));
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Audit history — the template-status change is recorded and read back.
     * ------------------------------------------------------------------------------------------
     */

    public function test_a_template_status_change_appears_in_the_audit_history(): void
    {
        $version = $this->seedTemplateVersion(AppStudioTemplateVersion::STATUS_DRAFT, '1.0.0');
        $operator = $this->makePlatformAdmin();

        $this->bearer($operator->fresh())->postJson(self::TEMPLATE_VERSIONS . '/' . $version->id, [
            'status' => AppStudioTemplateVersion::STATUS_SUPPORTED,
        ])->assertJsonPath('status', 1);

        $r = $this->bearer($operator->fresh())->getJson(self::AUDIT);
        $r->assertOk()->assertJsonPath('status', 1);
        $entries = $r->json('data.entries');
        $this->assertNotEmpty($entries);
        $this->assertStringContainsString('app_studio', $entries[0]['action']);
    }

    /*
     * ------------------------------------------------------------------------------------------
     * Commercial activation gate — OFF by default, server-enforced.
     * ------------------------------------------------------------------------------------------
     */

    public function test_commercial_activation_is_off_by_default(): void
    {
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::COMMERCIAL);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.activated', false);

        // The service-level gate is the enforcement truth, independent of the door.
        $this->assertFalse(app(AppStudioCommercialActivation::class)->isActivated());
    }

    public function test_an_activation_attempt_is_refused_while_the_flag_is_off(): void
    {
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->postJson(self::COMMERCIAL, []);
        $r->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.outcome', 'commercial_activation_disabled')
            ->assertJsonPath('data.activated', false);
    }

    public function test_the_activation_gate_opens_only_when_an_operator_sets_the_flag_on(): void
    {
        $operator = $this->makePlatformAdmin();

        // The operator-set entitlement flag, through the existing feature-control mechanism.
        FeatureControl::releaseFully(AppStudioCommercialActivation::FLAG, $operator);

        $this->assertTrue(app(AppStudioCommercialActivation::class)->isActivated());

        $r = $this->bearer($operator->fresh())->postJson(self::COMMERCIAL, []);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.outcome', 'activation_permitted')
            ->assertJsonPath('data.activated', true);
    }

    public function test_the_shipped_default_declares_no_commercial_activation_flag_target(): void
    {
        // Nothing in shipped code turns the flag on: with no seeded flag it resolves OFF.
        $this->assertFalse(FeatureControl::enabled(AppStudioCommercialActivation::FLAG, null, false));
    }
}
