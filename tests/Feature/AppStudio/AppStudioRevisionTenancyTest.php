<?php

namespace Tests\Feature\AppStudio;

use App\Models\AppStudioDraft;
use App\Models\AppStudioRevision;
use App\Services\AppStudio\AppStudioProjectService;
use App\Support\AppStudio\CanonicalManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\AppStudio\ConfiguresAnApp;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2a) — freezing a draft into an immutable revision
 * isolates tenants and holds the append-only invariant.
 *
 * Proven here: a store freezes only its OWN project's draft; store B can neither freeze nor read store
 * A's revision (403); revision numbers are allocated per project with the previous as parent; the
 * digest is stable over the canonical manifest; and a frozen revision refuses mutation and deletion
 * (§4.2 I-1). The enforcement under test is the service's explicit 403 — the scope is never the only
 * check (`null_tenant => 'open'`).
 */
final class AppStudioRevisionTenancyTest extends SecurityTestCase
{
    use ConfiguresAnApp;
    use RefreshDatabase;

    private function service(): AppStudioProjectService
    {
        return new AppStudioProjectService();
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

    public function test_freezing_a_configured_draft_mints_a_numbered_immutable_revision(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->service()->createForStore((int) $store->id, (int) $merchant->id);
        $uploads = $this->configureApp($project, (int) $store->id);

        $rev = $this->service()->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id, 'first cut');

        $this->assertSame(1, (int) $rev->revision_no);
        $this->assertNull($rev->parent_revision_id);
        $this->assertSame(64, strlen((string) $rev->manifest_sha256));
        $this->assertSame('first cut', $rev->note);
        // The digest is exactly the canonical text's SHA-256 — a stable content identity.
        $this->assertSame(hash('sha256', $rev->manifest_json), $rev->manifest_sha256);
        $this->assertSame(CanonicalManifest::sha256(json_decode($rev->manifest_json, true)), $rev->manifest_sha256);

        // The draft now points its base at the new revision (set by property, never mass assigned).
        $draft = AppStudioDraft::where('project_id', $project->id)->first();
        $this->assertSame((int) $rev->id, (int) $draft->base_revision_id);

        // A second freeze chains: revision 2's parent is revision 1.
        $this->service()->saveDraft((int) $project->id, (int) $store->id, $this->completeForm(['app_name' => 'Acme 2', 'assets' => ['app_logo' => (int) $uploads['app_logo']->id]]), 1, (int) $merchant->id);
        $rev2 = $this->service()->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id);
        $this->assertSame(2, (int) $rev2->revision_no);
        $this->assertSame((int) $rev->id, (int) $rev2->parent_revision_id);
    }

    public function test_an_empty_draft_cannot_be_frozen(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->service()->createForStore((int) $store->id, (int) $merchant->id);

        // No draft at all.
        $this->assertSame(422, $this->statusOf(fn () => $this->service()->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id)));

        // An empty configuration is also refused — nothing to build.
        $this->service()->saveDraft((int) $project->id, (int) $store->id, [], null, (int) $merchant->id);
        $this->assertSame(422, $this->statusOf(fn () => $this->service()->freezeRevisionForStore((int) $project->id, (int) $store->id, (int) $merchant->id)));

        $this->assertSame(0, AppStudioRevision::where('project_id', $project->id)->count());
    }

    public function test_a_store_cannot_freeze_or_read_another_stores_revision(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);
        $this->configureApp($projectA, (int) $storeA->id, ['app_name' => 'Acme']);
        $revA = $this->service()->freezeRevisionForStore((int) $projectA->id, (int) $storeA->id, (int) $merchantA->id);

        // Store B cannot freeze a revision in store A's project.
        $this->assertSame(403, $this->statusOf(fn () => $this->service()->freezeRevisionForStore((int) $projectA->id, (int) $storeB->id)));
        // Store B cannot read store A's revision by id.
        $this->assertSame(403, $this->statusOf(fn () => $this->service()->revisionForStore((int) $projectA->id, (int) $storeB->id, (int) $revA->id)));
        // Store B cannot list store A's revisions.
        $this->assertSame(403, $this->statusOf(fn () => $this->service()->revisionsForStore((int) $projectA->id, (int) $storeB->id)));

        // The owner reads it; no revision leaked to B.
        $this->assertSame((int) $revA->id, (int) $this->service()->revisionForStore((int) $projectA->id, (int) $storeA->id, (int) $revA->id)->id);
        $this->assertCount(1, $this->service()->revisionsForStore((int) $projectA->id, (int) $storeA->id));
    }

    public function test_a_revision_id_from_another_project_of_the_same_store_is_not_confused(): void
    {
        // A revision id that is real but belongs to a DIFFERENT project must not resolve under this one.
        [$merchantA, $storeA] = $this->makeTenant();
        [$merchantB, $storeB] = $this->makeTenant();

        $projectA = $this->service()->createForStore((int) $storeA->id, (int) $merchantA->id);
        $this->configureApp($projectA, (int) $storeA->id, ['app_name' => 'A']);
        $revA = $this->service()->freezeRevisionForStore((int) $projectA->id, (int) $storeA->id);

        $projectB = $this->service()->createForStore((int) $storeB->id, (int) $merchantB->id);

        // Store B asks for revision A's id under project B — a cross-project pointer. The lookup is
        // scoped to project B, so it is a 404 (not a 403): the existence of A's revision id is not
        // disclosed to B. Either way B never receives A's revision.
        $this->assertSame(404, $this->statusOf(fn () => $this->service()->revisionForStore((int) $projectB->id, (int) $storeB->id, (int) $revA->id)));
    }

    public function test_a_frozen_revision_refuses_mutation_and_deletion(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $project = $this->service()->createForStore((int) $store->id, (int) $merchant->id);
        $this->configureApp($project, (int) $store->id, ['app_name' => 'Acme']);
        $rev = $this->service()->freezeRevisionForStore((int) $project->id, (int) $store->id);

        $reloaded = AppStudioRevision::find($rev->id);
        $reloaded->note = 'tampered';
        $threwOnUpdate = false;
        try {
            $reloaded->save();
        } catch (RuntimeException $e) {
            $threwOnUpdate = true;
        }
        $this->assertTrue($threwOnUpdate, 'a revision accepted an update (I-1 violated).');

        $threwOnDelete = false;
        try {
            AppStudioRevision::find($rev->id)->delete();
        } catch (RuntimeException $e) {
            $threwOnDelete = true;
        }
        $this->assertTrue($threwOnDelete, 'a revision accepted a delete (I-1 violated).');

        // The note on disk is unchanged.
        $this->assertNull(AppStudioRevision::find($rev->id)->note);
    }
}
