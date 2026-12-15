<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-G-03` — AN EVIDENCE DIRECTORY MUST RECORD EVERY SURFACE IT VOUCHES FOR.
 * =================================================================================================
 *
 * The requirement is that **"0 findings" is evidenced, not attested**. The row that tracks it
 * discusses one directory: `web-closure-frag-2026-11-10`, where filtered re-runs overwrote the
 * earlier surfaces' findings so the file on disk records ONE surface against the 29 it vouches for.
 *
 * MEASURED 2026-12-01 OVER ALL NINETY-FOUR, which nobody had done: that directory is one of
 * **four**, and the other three had never been identified. The larger population is directories
 * with **no machine-readable record at all** — 81 of 94. Only **9** satisfy the requirement.
 *
 * WHAT THIS TEST DOES AND DOES NOT CLAIM. It does not assert the 85 are acceptable; their
 * disposition is the phase's, and the exact totals are in the row. It asserts that the 85 are
 * **exactly the historical set**, so a directory added from now on cannot join them silently —
 * which is the only part of this that engineering can guarantee. The renders behind the 85 are
 * gone; re-running them would describe different pages, which is why the known directory's own
 * record was deliberately left alone rather than overwritten.
 *
 * BOTH DIRECTIONS. A new under-recording or record-less directory fails; so does a declared one
 * that has since been FIXED, because a grandfather list nobody prunes is how an exemption outlives
 * its reason. The reader is `tests/Support/bin/census-evidence-record-completeness.php`, which
 * documents the two traps that gave it a wrong answer first — the record has several shapes and the
 * captures have two naming schemes.
 */
final class EvidenceDirectoriesRecordWhatTheyVouchForTest extends TestCase
{
    /** Vouches for more surfaces than its own `measurements.json` holds. Four, measured. */
    private const UNDER_RECORDING = [
        'web-closure-frag-2026-11-10',
        'web-components-2026-11-10',
        'web-fragments-2026-11-10',
        'web-modals2-2026-11-10',
    ];

    /**
     * No `measurements.json` at all. Mostly harnesses that never wrote one — the Flutter captures
     * come from the second repository's tooling, and the older `wave-*` and `pkg-*` directories
     * predate the record being written at all.
     */
    private const NO_RECORD = [
        'consolidated',
        'ds-gallery-2026-11-09',
        'finance-arabic-coverage',
        'flutter-account-2026-11-09',
        'flutter-auth-2026-11-09',
        'flutter-components-2026-11-09',
        'flutter-components2-2026-11-10',
        'flutter-coupon-detail-2026-11-10',
        'flutter-create-order-2026-11-10',
        'flutter-detail-2026-11-09',
        'flutter-editors-2026-11-10',
        'flutter-feedback-2026-11-10',
        'flutter-harness-2026-11-09',
        'flutter-home-2026-11-09',
        'flutter-invoice-2026-11-10',
        'flutter-my-plan-2026-11-10',
        'flutter-ops-2026-11-09',
        'flutter-order-detail-2026-11-10',
        'flutter-orders-2026-11-09',
        'flutter-payment-methods-2026-11-10',
        'flutter-product-detail-2026-11-10',
        'flutter-route-1',
        'flutter-settings-2026-11-09',
        'flutter-sheets-2026-11-10',
        'flutter-shell-2026-11-09',
        'flutter-shell-tablet-2026-11-10',
        'flutter-stats-2026-11-09',
        'flutter-stats-charts-2026-11-10',
        'flutter-store-settings-2026-11-09',
        'live-2026-11-04',
        'ord-repair-2026-11-09',
        'owner-review-2026-11-12',
        'p2-5-a-01',
        'p2-5-a-03',
        'p2-5-b-01',
        'package-a',
        'pkg-a-09',
        'pkg-a-10',
        'pkg-b-modals',
        'pkg-b-pages',
        'pkg-c-abandoned',
        'pkg-c-customer-grid',
        'pkg-c-order-grid',
        'pkg-e-customer-write',
        'pkg-g-slice1',
        'pkg-g-slice2',
        'pkg-g-slice3',
        'pkg-g-slice4',
        'pkg-g-slice5',
        'pkg-h-timeline',
        'pkg-i-customer-area',
        'pkg-m-orders',
        'r06-customer-filter',
        'wave-1',
        'wave-10',
        'wave-11',
        'wave-12',
        'wave-13',
        'wave-15',
        'wave-16',
        'wave-16b',
        'wave-16c',
        'wave-17a',
        'wave-18',
        'wave-2',
        'wave-20',
        'wave-21',
        'wave-3',
        'wave-33',
        'wave-3b',
        'wave-4a-shell',
        'wave-6',
        'wave-6a',
        'wave-7',
        'web-blocked-2026-11-10',
        'web-closure-email-2026-11-10',
        'web-closure-receipt-2026-11-10',
        'web-p25-final-2026-11-09',
        'web-param-routes-2026-11-10',
        'web-refund-label-2026-11-10',
        'web-sweep-2026-11-10',
    ];

    /** @return array{complete: array, under: array, noRecord: array, unreadable: array} */
    private function census(): array
    {
        $script = base_path('tests/Support/bin/census-evidence-record-completeness.php');

        $this->assertFileExists($script);

        $raw = shell_exec('php ' . escapeshellarg($script) . ' --json');
        $decoded = json_decode((string) $raw, true);

        $this->assertIsArray($decoded, 'The census did not return JSON, so every assertion below '
            . 'would be vacuous.');

        return $decoded;
    }

    /**
     * THE PREMISE. Every assertion below compares against a list read out of a shell command, and
     * a census that found nothing would satisfy the "no new offenders" direction perfectly.
     */
    #[Test]
    public function test_premise_the_census_still_reads_the_evidence_base(): void
    {
        $census = $this->census();

        $this->assertGreaterThanOrEqual(94, $census['total'],
            'The census found fewer than the 94 capture-holding evidence directories measured on '
            . '2026-12-01. Either directories were removed or the reader has stopped recognising '
            . 'them, and in the second case this file is guarding nothing.');

        $this->assertSame([], array_keys($census['unreadable']),
            'A record shape the census cannot read is a finding about the CENSUS, not the '
            . 'directory: it would be counted as zero and the directory would read as '
            . 'under-recording. Add the shape to the reader.');

        $this->assertNotEmpty($census['complete'],
            'No directory reads as complete, which means the completeness test itself is broken.');
    }

    #[Test]
    public function test_no_new_directory_under_records_or_lacks_a_record(): void
    {
        $census = $this->census();

        $newUnder = array_values(array_diff(array_keys($census['under']), self::UNDER_RECORDING));
        $newNone = array_values(array_diff(array_keys($census['noRecord']), self::NO_RECORD));

        sort($newUnder);
        sort($newNone);

        $this->assertSame([], $newUnder, implode("\n", array_merge(
            ['An evidence directory vouches for more surfaces than its own measurements.json '
                . 'records. That is the defect P2.5-G-03 exists for: "0 findings" attested rather '
                . 'than evidenced. Re-run the harness UNFILTERED for that directory rather than '
                . 'declaring it here — a filtered re-run is what caused the original:'],
            $newUnder
        )));

        $this->assertSame([], $newNone, implode("\n", array_merge(
            ['An evidence directory holds captures and no machine-readable record at all, so its '
                . 'findings can only be attested. Write the record in the same run as the '
                . 'captures:'],
            $newNone
        )));
    }

    /**
     * A GRANDFATHER LIST NOBODY PRUNES IS HOW AN EXEMPTION OUTLIVES ITS REASON, so a declared
     * directory that has since been fixed fails too and has to be removed from the list.
     */
    #[Test]
    public function test_every_declared_directory_still_has_the_defect_it_was_declared_for(): void
    {
        $census = $this->census();

        $fixedUnder = array_values(array_diff(self::UNDER_RECORDING, array_keys($census['under'])));
        $fixedNone = array_values(array_diff(self::NO_RECORD, array_keys($census['noRecord'])));

        sort($fixedUnder);
        sort($fixedNone);

        $this->assertSame([], $fixedUnder,
            'These are declared as under-recording and no longer are. Delete them from '
            . 'UNDER_RECORDING: ' . implode(', ', $fixedUnder));

        $this->assertSame([], $fixedNone,
            'These are declared as having no record and now have one. Delete them from NO_RECORD: '
            . implode(', ', $fixedNone));
    }

    /**
     * THE RECORD READ IS THE DIRECTORY'S OWN, NOT WHICHEVER NESTED ONE THE FILESYSTEM YIELDS FIRST.
     *
     * `frag-unfiltered-2026-12-01` holds a complete top-level `measurements.json` (27 surfaces) and
     * a nested `before/measurements.json` snapshot (26). The census used to `break` on the first
     * `measurements.json` a `RecursiveDirectoryIterator` reached, so it read 27 on one machine and
     * 26 on another — the SAME committed directory was complete locally and under-recording in CI
     * (`P2.5-G-03`, 2026-12-07; CI job 147038782246). This builds that exact shape on disk and
     * asserts the directory reads as COMPLETE: the shallowest (top-level) record wins, regardless of
     * iteration order. A revert to first-match would read the nested 26 and call it under-recording.
     */
    #[Test]
    public function test_a_directorys_own_record_is_read_not_a_nested_snapshot(): void
    {
        $base = sys_get_temp_dir() . '/evidence-census-' . uniqid('', true);
        $dir = $base . '/sample-dir';
        @mkdir($dir . '/before', 0777, true);

        // Top-level record vouches for two surfaces and records both — complete.
        file_put_contents($dir . '/alpha__en_ltr_light.png', 'x');
        file_put_contents($dir . '/beta__en_ltr_light.png', 'x');
        file_put_contents($dir . '/measurements.json', json_encode([
            'surfaces' => [['alpha', []], ['beta', []]],
        ]));

        // A nested before/ snapshot records only ONE surface. If the census read this as the
        // directory's record, two captured surfaces against one recorded entry would read as
        // under-recording. It must not win.
        file_put_contents($dir . '/before/alpha__en_ltr_light.png', 'x');
        file_put_contents($dir . '/before/measurements.json', json_encode([
            'surfaces' => [['alpha', []]],
        ]));

        try {
            $script = base_path('tests/Support/bin/census-evidence-record-completeness.php');
            $raw = shell_exec(
                'php ' . escapeshellarg($script) . ' --root ' . escapeshellarg($base) . ' --json'
            );
            $census = json_decode((string) $raw, true);

            $this->assertIsArray($census, 'census returned no JSON for the fixture tree');
            $this->assertArrayHasKey('sample-dir', $census['complete'],
                'The directory\'s own top-level record (2 surfaces) must be the one read, so the '
                . 'directory is complete. It was classified as: '
                . (isset($census['under']['sample-dir']) ? 'under-recording (the nested before/ '
                    . 'record was read instead — the order-dependent bug this guards)' : 'neither '
                    . 'complete nor under, which means the fixture or reader changed shape'));
            $this->assertArrayNotHasKey('sample-dir', $census['under'],
                'A nested before/ snapshot was read as the directory\'s record.');
        } finally {
            array_map('unlink', glob($dir . '/before/*') ?: []);
            array_map('unlink', glob($dir . '/*.png') ?: []);
            @unlink($dir . '/measurements.json');
            @rmdir($dir . '/before');
            @rmdir($dir);
            @rmdir($base);
        }
    }
}
