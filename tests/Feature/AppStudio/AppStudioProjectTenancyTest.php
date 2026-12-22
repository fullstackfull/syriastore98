<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioProject;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-03) — the App Studio project/draft persistence isolates
 * tenants.
 *
 * This is the AB-REQ-03 cross-tenant denial proof at the persistence layer: two independent stores,
 * and store B can neither read nor mutate store A's project or its draft. The enforcement under test
 * is the SERVICE's explicit 403 (the mandatory check, because `null_tenant => 'open'` means the scope
 * alone is not a guarantee), plus the `scoped_models` scope as defence in depth.
 */
final class AppStudioProjectTenancyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function service(): AppStudioProjectService
    {
        return new AppStudioProjectService();
    }

    /** Run $fn and return the HTTP status it aborts with, or 0 if it does not abort. */
    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return 0;
    }

    public function test_create_is_one_project_per_store_with_a_stable_opaque_store_key(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $first = $this->service()->createForStore((int) $store->id, (int) $merchant->id);
        $again = $this->service()->createForStore((int) $store->id, (int) $merchant->id);

        $this->assertSame($first->id, $again->id, 'a store must have exactly one project.');
        $this->assertSame($first->store_key, $again->store_key, 'the store key must never be regenerated.');
        $this->assertStringStartsWith('st_', (string) $first->store_key);
        $this->assertSame(29, strlen((string) $first->store_key), 'store_key is `st_` + a 26-char ULID.');
        $this->assertSame(AppStudioProject::STATE_ACTIVE, $first->state);
        $this->assertSame(1, AppStudioProject::withoutGlobalScopes()->where('store_id', $store->id)->count());
    }

    public function test_a_store_cannot_resolve_another_stores_project(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);

        // The owner resolves it.
        $this->assertSame(
            $projectA->id,
            $this->service()->findForStore((int) $projectA->id, (int) $storeA->id)->id
        );

        // Store B is refused with a 403, not given store A's project.
        $this->assertSame(
            403,
            $this->statusOf(fn () => $this->service()->findForStore((int) $projectA->id, (int) $storeB->id)),
            'store B resolved store A\'s project — a cross-tenant read.'
        );
    }

    public function test_a_store_cannot_save_or_read_a_draft_in_another_stores_project(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);

        // Owner saves and reads its own draft.
        $draft = $this->service()->saveDraft((int) $projectA->id, (int) $storeA->id, ['app_name' => 'Acme'], null, (int) $merchantA->id);
        $this->assertNotNull($draft->id);
        $this->assertStringContainsString('Acme', (string) $this->service()->draftForStore((int) $projectA->id, (int) $storeA->id)->form_json);

        // Store B can neither write nor read it.
        $this->assertSame(
            403,
            $this->statusOf(fn () => $this->service()->saveDraft((int) $projectA->id, (int) $storeB->id, ['app_name' => 'Hijack'])),
            'store B wrote into store A\'s draft.'
        );
        $this->assertSame(
            403,
            $this->statusOf(fn () => $this->service()->draftForStore((int) $projectA->id, (int) $storeB->id)),
            'store B read store A\'s draft.'
        );

        // And store A's draft was not mutated by B's attempt.
        $this->assertStringNotContainsString('Hijack', (string) $this->service()->draftForStore((int) $projectA->id, (int) $storeA->id)->form_json);
    }

    public function test_a_stale_draft_row_version_is_refused(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);

        $v1 = $this->service()->saveDraft((int) $projectA->id, (int) $storeA->id, ['app_name' => 'One'], null, (int) $merchantA->id);
        $this->assertSame(1, (int) $v1->row_version);

        $v2 = $this->service()->saveDraft((int) $projectA->id, (int) $storeA->id, ['app_name' => 'Two'], 1, (int) $merchantA->id);
        $this->assertSame(2, (int) $v2->row_version);

        // A second save carrying the now-stale version 1 is refused.
        $this->assertSame(
            409,
            $this->statusOf(fn () => $this->service()->saveDraft((int) $projectA->id, (int) $storeA->id, ['app_name' => 'Stale'], 1, (int) $merchantA->id))
        );
    }

    public function test_the_store_scope_hides_a_foreign_project_from_a_scoped_query(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();

        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);
        $projectB = $this->service()->createForStore((int) $storeB->id, (int) $merchantB->id);

        // Defence in depth: a store-scoped query returns only that store's project.
        $this->assertSame($projectA->id, AppStudioProject::forStore($storeA->id)->find($projectA->id)?->id);
        $this->assertNull(AppStudioProject::forStore($storeA->id)->find($projectB->id),
            'the scope let store A reach store B\'s project.');
    }
}
