<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioCheck;
use App\Services\AppStudio\AppStudioBuildService;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2c-i) — draft `--check` results are tenant-isolated,
 * frozen once finished, and carry only code/field/severity.
 *
 * The enforcement under test is the build service's explicit 403 (authorising the project first), the
 * check model's immutable-once-finished guard, and the issue sanitiser. The scope is never the only
 * check (`null_tenant => 'open'`).
 */
final class AppStudioCheckTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private AppStudioBuildService $build;
    private AppStudioProjectService $projects;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projects = new AppStudioProjectService();
        $this->build = new AppStudioBuildService($this->projects);
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return 0;
    }

    public function test_a_check_opens_pending_then_finishes_with_sanitised_issues(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);

        $check = $this->build->openCheck((int) $project->id, (int) $store->id, str_repeat('a', 64), 'v1', 'g1', (int) $merchant->id);
        $this->assertSame(AppStudioCheck::STATE_PENDING, $check->state);
        $this->assertNull($check->finished_at);

        $finished = $this->build->finishCheck((int) $project->id, (int) $store->id, (int) $check->id, AppStudioCheck::STATE_FAILED, [
            ['code' => 'icon_too_small', 'field' => 'app_icon', 'severity' => 'error', 'secret_note' => 'LEAK ME'],
        ]);

        $this->assertSame(AppStudioCheck::STATE_FAILED, $finished->state);
        $this->assertNotNull($finished->finished_at);
        // Only code/field/severity survive — any extra free text is dropped.
        $this->assertSame([['code' => 'icon_too_small', 'field' => 'app_icon', 'severity' => 'error']], $finished->issues_json);
        $this->assertStringNotContainsString('LEAK ME', json_encode($finished->issues_json));
    }

    public function test_an_unknown_check_state_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $check = $this->build->openCheck((int) $project->id, (int) $store->id, str_repeat('f', 64), null, null, (int) $merchant->id);

        // An arbitrary verdict string is refused before it can be persisted (and truncated on MySQL).
        $this->assertSame(422, $this->statusOf(fn () => $this->build->finishCheck((int) $project->id, (int) $store->id, (int) $check->id, 'not-a-real-state')));
        $this->assertSame(AppStudioCheck::STATE_PENDING, AppStudioCheck::find($check->id)->state);
    }

    public function test_a_finished_check_cannot_be_rewritten(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->projects->createForStore((int) $store->id, (int) $merchant->id);
        $check = $this->build->openCheck((int) $project->id, (int) $store->id, str_repeat('b', 64), null, null, (int) $merchant->id);
        $this->build->finishCheck((int) $project->id, (int) $store->id, (int) $check->id, AppStudioCheck::STATE_PASSED);

        $threw = false;
        try {
            $this->build->finishCheck((int) $project->id, (int) $store->id, (int) $check->id, AppStudioCheck::STATE_FAILED);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a finished check was rewritten.');
        $this->assertSame(AppStudioCheck::STATE_PASSED, AppStudioCheck::find($check->id)->state);
    }

    public function test_a_store_cannot_open_finish_or_list_checks_in_another_stores_project(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $projectA = $this->projects->createForStore((int) $storeA->id, (int) $merchantA->id);
        $checkA = $this->build->openCheck((int) $projectA->id, (int) $storeA->id, str_repeat('c', 64), null, null, (int) $merchantA->id);

        $this->assertSame(403, $this->statusOf(fn () => $this->build->openCheck((int) $projectA->id, (int) $storeB->id, str_repeat('d', 64))));
        $this->assertSame(403, $this->statusOf(fn () => $this->build->finishCheck((int) $projectA->id, (int) $storeB->id, (int) $checkA->id, AppStudioCheck::STATE_PASSED)));
        $this->assertSame(403, $this->statusOf(fn () => $this->build->checksForStore((int) $projectA->id, (int) $storeB->id)));
        $this->assertSame(403, $this->statusOf(fn () => $this->build->latestCheckForStore((int) $projectA->id, (int) $storeB->id)));

        // The owner reads exactly its own one check.
        $this->assertCount(1, $this->build->checksForStore((int) $projectA->id, (int) $storeA->id));
    }

    public function test_a_check_id_from_another_project_is_a_404_not_a_cross_project_write(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();
        $projectA = $this->projects->createForStore((int) $storeA->id, (int) $merchantA->id);
        $checkA = $this->build->openCheck((int) $projectA->id, (int) $storeA->id, str_repeat('e', 64), null, null, (int) $merchantA->id);
        $projectB = $this->projects->createForStore((int) $storeB->id, (int) $merchantB->id);

        // Store B, under its own project, names store A's check id — scoped lookup makes it a 404.
        $this->assertSame(404, $this->statusOf(fn () => $this->build->finishCheck((int) $projectB->id, (int) $storeB->id, (int) $checkA->id, AppStudioCheck::STATE_PASSED)));
        // And store A's check is untouched.
        $this->assertSame(AppStudioCheck::STATE_PENDING, AppStudioCheck::find($checkA->id)->state);
    }
}
