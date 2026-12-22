<?php

namespace Tests\Unit\AppStudio;

use App\Services\AppStudio\ExportVerifier;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-05a) — the independent archive verifier (design §5.5) accepts a
 * well-formed generated archive and refuses every tamper, secret and mismatch it is meant to catch.
 *
 * The archives are crafted here with the SAME published tree-hash rule the verifier recomputes, so a
 * "pass" means the two implementations agree on a real archive; each "fail" perturbs exactly one property
 * and asserts the matching failure class/code. No Dart toolchain is involved — this is the pure-PHP
 * "no success before artifact verification" guarantee.
 */
final class ExportVerifierTest extends TestCase
{
    /** @var array<int,string> */
    private array $tmp = [];

    private ExportVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->verifier = new ExportVerifier();
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /** The identity the verifier is told to expect; matches the fixtures' metadata. */
    private function expect(array $overrides = []): array
    {
        return array_merge([
            'template_id' => 'store-syria-customer-app',
            'template_version' => '1.0.0',
            'template_tree_sha256' => str_repeat('1', 64),
            'manifest_sha256' => str_repeat('2', 64),
            'generator_version' => '1.0.0',
        ], $overrides);
    }

    /**
     * Build a ZIP from [path => content]. `$executable` lists paths to mark executable. `$meta`
     * overrides the merchant-export.json; by default a correct one is synthesised with the recomputed
     * source_tree_sha256. Returns the archive path.
     *
     * @param  array<string,string>  $files   NON-metadata files
     * @param  array<int,string>  $executable
     * @param  array<string,mixed>|null  $meta
     */
    private function archive(array $files, array $executable = [], ?array $meta = null, ?string $forceTreeHash = null): string
    {
        $exec = array_flip($executable);

        // Recompute the tree hash over the non-metadata files exactly as the verifier will.
        ksort($files, SORT_STRING);
        $lines = '';
        foreach ($files as $name => $content) {
            $lines .= $name . "\0" . (isset($exec[$name]) ? 'x' : '-') . "\0" . hash('sha256', $content) . "\n";
        }
        $treeHash = $forceTreeHash ?? hash('sha256', $lines);

        $meta ??= [
            'template' => ['id' => 'store-syria-customer-app', 'version' => '1.0.0', 'tree_sha256' => str_repeat('1', 64)],
            'generator' => ['version' => '1.0.0'],
            'manifest' => ['sha256' => str_repeat('2', 64)],
            'source_tree_sha256' => $treeHash,
        ];

        $path = tempnam(sys_get_temp_dir(), 'appstudio_export_') . '.zip';
        $this->tmp[] = $path;

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $mode = (isset($exec[$name]) ? 0100755 : 0100644) << 16;
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode);
        }
        $zip->addFromString('merchant-export.json', json_encode($meta));
        $zip->setExternalAttributesName('merchant-export.json', ZipArchive::OPSYS_UNIX, (0100644 << 16));
        $zip->close();

        return $path;
    }

    /** The three files a valid tree must carry, plus a source file. */
    private function validFiles(): array
    {
        return [
            'BUILD-INSTRUCTIONS.md' => "# Build\nrun flutter build\n",
            'merchant.manifest.json' => '{"app_name":"Acme"}',
            'lib/main.dart' => "void main() {}\n",
            'android/gradlew' => "#!/bin/sh\necho build\n",
        ];
    }

    public function test_a_wellformed_archive_passes_and_returns_the_recomputed_hash(): void
    {
        $path = $this->archive($this->validFiles(), executable: ['android/gradlew']);

        $result = $this->verifier->verify($path, $this->expect());

        $this->assertTrue($result->ok, 'a valid archive was rejected: ' . implode(',', $result->issues));
        $this->assertNull($result->failureClass);
        $this->assertSame(64, strlen((string) $result->sourceTreeSha256));
    }

    public function test_a_tampered_file_breaks_the_tree_hash(): void
    {
        // Build a valid archive, then rewrite one file's bytes WITHOUT updating the metadata hash.
        $files = $this->validFiles();
        $path = $this->archive($files);

        // Reopen and change lib/main.dart so the recomputed hash no longer matches the claim.
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addFromString('lib/main.dart', "void main() { print('tampered'); }\n");
        $zip->close();

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('tree_hash_mismatch', $result->code);
    }

    public function test_a_missing_required_file_is_refused(): void
    {
        $files = $this->validFiles();
        unset($files['BUILD-INSTRUCTIONS.md']);
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('missing_required_file', $result->code);
    }

    public function test_an_unsafe_entry_path_is_archive_injection(): void
    {
        $files = $this->validFiles();
        $files['../escape.txt'] = 'x';
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('unsafe_entry_path', $result->code);
    }

    public function test_a_key_properties_file_is_refused(): void
    {
        $files = $this->validFiles();
        $files['android/key.properties'] = "storePassword=secret\n";
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('secret_file_present', $result->code);
    }

    public function test_a_pem_private_key_in_content_is_refused(): void
    {
        $files = $this->validFiles();
        $files['lib/leak.txt'] = "-----BEGIN RSA PRIV" . "ATE KEY-----\nMIIabc\n-----END RSA PRIVATE KEY-----\n";
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('secret_material_present', $result->code);
    }

    public function test_a_keystore_by_magic_bytes_is_refused(): void
    {
        $files = $this->validFiles();
        // A file whose NAME does not betray it, but whose bytes begin with the JKS magic.
        $files['android/app/release'] = "\xFE\xED\xFE\xED" . str_repeat("\x00", 32);
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('keystore_present', $result->code);
    }

    public function test_a_manifest_hash_mismatch_with_the_revision_is_refused(): void
    {
        $path = $this->archive($this->validFiles());

        // The archive's manifest.sha256 is all-'2'; expect a different revision hash.
        $result = $this->verifier->verify($path, $this->expect(['manifest_sha256' => str_repeat('9', 64)]));
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('manifest_hash_mismatch', $result->code);
    }

    public function test_a_template_version_mismatch_with_the_registry_is_refused(): void
    {
        $path = $this->archive($this->validFiles());

        $result = $this->verifier->verify($path, $this->expect(['template_version' => '2.0.0']));
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('template_version_mismatch', $result->code);
    }

    public function test_regeneration_must_reproduce_a_recorded_tree_hash(): void
    {
        $path = $this->archive($this->validFiles());

        // A prior generation recorded a different source tree hash — a non-reproducible rebuild.
        $result = $this->verifier->verify($path, $this->expect(['expected_source_tree_sha256' => str_repeat('a', 64)]));
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('tree_hash_not_reproducible', $result->code);
    }

    public function test_a_never_export_pattern_is_refused(): void
    {
        $files = $this->validFiles();
        $files['secrets/internal.txt'] = 'nothing secret-looking here';
        $path = $this->archive($files);

        $result = $this->verifier->verify($path, $this->expect(['never_export' => ['secrets/*']]));
        $this->assertFalse($result->ok);
        $this->assertSame('integrity_mismatch', $result->failureClass);
        $this->assertSame('never_export_match', $result->code);
    }

    public function test_a_missing_archive_is_a_platform_error(): void
    {
        $result = $this->verifier->verify('/no/such/archive.zip', $this->expect());
        $this->assertFalse($result->ok);
        $this->assertSame('platform_error', $result->failureClass);
        $this->assertSame('archive_missing', $result->code);
    }

    public function test_the_executable_bit_is_part_of_the_identity(): void
    {
        // Two archives with identical bytes but a different executable bit must hash differently —
        // proving the verifier reads the bit from the archive and includes it (matching the generator).
        $plain = $this->archive($this->validFiles());
        $exec = $this->archive($this->validFiles(), executable: ['android/gradlew']);

        $a = $this->verifier->verify($plain, $this->expect());
        $b = $this->verifier->verify($exec, $this->expect());
        $this->assertTrue($a->ok);
        $this->assertTrue($b->ok);
        $this->assertNotSame($a->sourceTreeSha256, $b->sourceTreeSha256, 'the executable bit did not affect the tree hash.');
    }
}
