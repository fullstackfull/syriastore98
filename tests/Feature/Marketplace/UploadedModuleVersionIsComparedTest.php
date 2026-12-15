<?php

namespace Tests\Feature\Marketplace;

use App\Models\ModuleReviewRecord;
use App\Support\Modules\ModuleVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use ZipArchive;

/**
 * MARKET-002 — AN UPLOAD IS AN UPGRADE, A DOWNGRADE OR THE SAME, AND THE REVIEWER IS TOLD WHICH.
 *
 * `UploadedPackageIsRecordedAndNotLiveTest` proves the install door records what a package declares
 * about itself, `declared_version` included. That is one version. A COMPARISON needs two, and the
 * second one is destroyed by the install itself: `ModuleController::install()` deletes
 * `packages/workdo/<name>` and writes the new bytes, and `ModuleTrust::recordUpload()` runs
 * afterwards — so by the time anything could read it, the version being replaced is gone from disk
 * and no column held it. `add_on_managers` has no version column either (measured: `module`,
 * `name`, `monthly_price`, `yearly_price`, `image`, `is_enable`, `package_name`, `is_display`).
 *
 * So the replaced version is captured in the one window where it still exists — the block in
 * `install()` that already reads the installed manifest to refuse an upload that would overwrite a
 * DIFFERENT add-on — and stored on the review row beside the declared one.
 *
 * WHAT A REVIEWER IS TOLD, AND WHAT NOBODY IS TOLD. The screen states the direction. It does not
 * refuse: whether a downgrade should be blocked, warned about or confirmed is a business rule
 * nobody has stated, `J34` is open, and `MARKET-002`'s own row records that it must not be
 * invented. A DOWNGRADE IS THE INTERESTING CASE precisely because the platform cannot undo it —
 * the newer version's migrations have already run — which is a fact worth putting in front of a
 * person and not a licence to decide for them.
 */
class UploadedModuleVersionIsComparedTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const UPLOAD = 'zz9evermod';

    private array $baseline = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseline = array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']);
        $this->assertNotEmpty($this->baseline, 'premise');
    }

    protected function tearDown(): void
    {
        if ($this->baseline !== []) {
            foreach (array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']) as $entry) {
                if (! in_array($entry, $this->baseline, true)) {
                    $this->rmrf(base_path('packages/workdo/' . $entry));
                }
            }
        }

        parent::tearDown();
    }

    private function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->rmrf($path . '/' . $entry);
        }

        @rmdir($path);
    }

    /** An archive declaring one version, uploaded through the real install door. */
    private function upload(float|string $version): \Illuminate\Testing\TestResponse
    {
        $file = tempnam(sys_get_temp_dir(), 'ss-lane-e-') . '.zip';

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'premise');
        $zip->addFromString(self::UPLOAD . '/module.json', json_encode([
            'name' => self::UPLOAD,
            'alias' => 'Version probe',
            'version' => $version,
            'package_name' => 'version-probe',
        ]));
        $zip->close();

        return $this->actingAs($this->makePlatformAdmin())->post('/install-modules', [
            'file' => new UploadedFile($file, self::UPLOAD . '.zip', 'application/zip', null, true),
        ]);
    }

    private function record(): ?ModuleReviewRecord
    {
        return ModuleReviewRecord::where('subject_type', ModuleReviewRecord::TYPE_MODULE)
            ->where('subject', self::UPLOAD)
            ->first();
    }

    #[Test]
    public function test_a_first_install_has_no_version_to_compare_against(): void
    {
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise: the install must have succeeded.');

        $record = $this->record();

        $this->assertNotNull($record, 'premise');
        $this->assertSame('1.6', $record->declared_version);
        $this->assertNull($record->replaced_version);
        $this->assertSame(ModuleVersion::FIRST_INSTALL, $record->versionVerdict());
    }

    #[Test]
    public function test_replacing_a_package_with_a_newer_one_is_recorded_as_an_upgrade(): void
    {
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');
        $this->assertSame('success', $this->upload(1.7)->json('status'), 'premise');

        $record = $this->record();

        $this->assertSame('1.7', $record->declared_version);
        $this->assertSame('1.6', $record->replaced_version, 'The version on disk before the overwrite must be captured.');
        $this->assertSame(ModuleVersion::UPGRADE, $record->versionVerdict());
    }

    /**
     * THE CASE THE PLATFORM COULD NOT SEE. A re-upload resets `review_state` to `pending`, so the
     * reviewer is looking at this screen again — and until now nothing on it distinguished a newer
     * archive from an older one.
     */
    #[Test]
    public function test_replacing_a_package_with_an_older_one_is_recorded_as_a_downgrade(): void
    {
        $this->assertSame('success', $this->upload(1.7)->json('status'), 'premise');
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');

        $record = $this->record();

        $this->assertSame('1.6', $record->declared_version);
        $this->assertSame('1.7', $record->replaced_version);
        $this->assertSame(ModuleVersion::DOWNGRADE, $record->versionVerdict());
    }

    #[Test]
    public function test_re_uploading_the_same_version_is_recorded_as_the_same(): void
    {
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');

        $record = $this->record();

        $this->assertSame('1.6', $record->declared_version);
        $this->assertSame('1.6', $record->replaced_version);
        $this->assertSame(ModuleVersion::SAME, $record->versionVerdict());
    }

    /**
     * THE FLOAT-STRINGIFICATION TRAP, END TO END THROUGH THE REAL DOOR.
     *
     * `"version":1.0` in a manifest is a JSON number, `declaredVersion()` stores
     * `(string) (float) 1.0` which is `'1'`, and `version_compare('1','1.0')` is `-1`. So a
     * re-upload of the identical archive would be reported as an UPGRADE by the stdlib function.
     * Driven through the install door because that is where the float really comes from.
     */
    #[Test]
    public function test_a_manifest_declaring_one_point_zero_is_not_an_upgrade_over_itself(): void
    {
        $this->assertSame('success', $this->upload(1.0)->json('status'), 'premise');

        $this->assertSame('1', $this->record()->declared_version, 'premise: the float stringifies to "1".');

        $this->assertSame('success', $this->upload('1.0.0')->json('status'), 'premise');

        $record = $this->record();

        $this->assertSame('1.0.0', $record->declared_version);
        $this->assertSame('1', $record->replaced_version);
        $this->assertSame(
            ModuleVersion::SAME,
            $record->versionVerdict(),
            'version_compare() calls this an upgrade; it is the same version written two ways.'
        );
    }

    /** A label nobody can order is reported as unknown, not as a direction. */
    #[Test]
    public function test_an_unorderable_label_is_reported_as_not_comparable(): void
    {
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');
        $this->assertSame('success', $this->upload('2.0.1-beta')->json('status'), 'premise');

        $record = $this->record();

        $this->assertSame('2.0.1-beta', $record->declared_version);
        $this->assertSame('1.6', $record->replaced_version);
        $this->assertSame(ModuleVersion::NOT_COMPARABLE, $record->versionVerdict());
    }

    /**
     * THE REVIEWER'S SCREEN SAYS IT IN WORDS, and the detail screen is the one a person reads
     * before recording a decision. Driven over HTTP because the route and the Gate are the subject
     * here, and `module.review.show` is reachable: `ModuleReviewRegisterDoorTest` already drives it.
     */
    #[Test]
    public function test_the_review_screen_states_the_direction_and_does_not_refuse_the_upload(): void
    {
        $this->assertSame('success', $this->upload(1.7)->json('status'), 'premise');
        $this->assertSame('success', $this->upload(1.6)->json('status'), 'premise');

        $response = $this->actingAs($this->makePlatformAdmin())
            ->get(route('module.review.show', ['subject_type' => ModuleReviewRecord::TYPE_MODULE, 'subject' => self::UPLOAD]));

        $response->assertOk();
        $response->assertSee('1.6', false);
        $response->assertSee('1.7', false);
        $response->assertSee(ModuleVersion::describe(ModuleVersion::DOWNGRADE), false);

        // The upload itself was NOT refused: recording the direction is not a policy.
        $this->assertSame(ModuleReviewRecord::STATE_PENDING, $this->record()->review_state);
        $this->assertDirectoryExists(base_path('packages/workdo/' . self::UPLOAD));
    }

    /**
     * THE DEPENDENCY STATES ARE RESOLVED LIVE ON THAT SCREEN, which is the compatibility half of
     * this requirement arriving where a reviewer can use it: a name in `declared_dependencies` looks
     * identical whether the add-on is installed, switched off, or imaginary.
     */
    #[Test]
    public function test_the_review_screen_resolves_each_declared_dependency_against_the_platform(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ss-lane-e-') . '.zip';
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(self::UPLOAD . '/module.json', json_encode([
            'name' => self::UPLOAD,
            'version' => 1.0,
            'parent_module' => ['Api', 'zz9everimaginary'],
        ]));
        $zip->close();

        $this->actingAs($this->makePlatformAdmin())->post('/install-modules', [
            'file' => new UploadedFile($file, self::UPLOAD . '.zip', 'application/zip', null, true),
        ]);

        $this->assertSame('Api,zz9everimaginary', $this->record()->declared_dependencies, 'premise');

        $response = $this->actingAs($this->makePlatformAdmin())
            ->get(route('module.review.show', ['subject_type' => ModuleReviewRecord::TYPE_MODULE, 'subject' => self::UPLOAD]));

        $response->assertOk();
        $response->assertSee('zz9everimaginary', false);
        $response->assertSee(
            \App\Support\Modules\ModuleCompatibility::describe(\App\Support\Modules\ModuleCompatibility::STATE_NOT_INSTALLED),
            false
        );
    }
}
