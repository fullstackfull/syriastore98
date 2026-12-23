<?php

namespace App\Services\AppStudio;

use ZipArchive;

/**
 * Phase 07 App Builder (Amendment 04, AB-05a) — INDEPENDENT verification of a generated source archive
 * before an export is ever marked `succeeded` (design §5.5). "No success before artifact verification"
 * is the whole point: the generator runs untrusted-input code in `mobile/white-label`, and this PHP side re-derives
 * the archive's identity and scans it for anything that must never ship, trusting nothing the generator
 * reported about itself.
 *
 * WHAT IT CHECKS (§5.5), in order, first failure wins:
 *   1. The archive opens, is within the entry-count and byte limits (§5.6), and every entry name is a
 *      safe relative POSIX path (no absolute, no `..`, no backslash) — an unsafe name is archive
 *      injection.
 *   2. `merchant-export.json` parses and its `template.{id,version,tree_sha256}`, `manifest.sha256`
 *      (I-7) and `generator.version` equal the registry/revision values the platform expects.
 *   3. The source-tree hash is RECOMPUTED here from the archive entries with the generator's published
 *      rule — SHA-256 over sorted lines `path NUL (x|-) NUL sha256hex(content) LF`, excluding
 *      `merchant-export.json` — and must equal the `source_tree_sha256` the archive claims (and, when the
 *      caller passes one from a prior generation, that too — regeneration must reproduce it, §5.4).
 *   4. No entry is a platform secret (a PEM private-key block, a service-account JSON field, a
 *      `key.properties`, or a keystore by magic bytes), nor matches a template `never_export` pattern.
 *   5. The required files exist: `BUILD-INSTRUCTIONS.md`, `merchant.manifest.json`, `merchant-export.json`.
 *
 * The executable bit is read from the ZIP external attributes (the archive's own record), matching the
 * generator's `FileTree.contentHash`. Byte-for-byte agreement with the Dart generator's hash is proven
 * only by a shared-fixture test (GAP-160); this re-implements the published rule and is internally
 * exact. It never logs or returns archive content, a secret, or a stack trace (§5.7) — only short codes.
 */
class ExportVerifier
{
    private const META_ENTRY = 'merchant-export.json';
    private const REQUIRED = ['BUILD-INSTRUCTIONS.md', 'merchant.manifest.json', 'merchant-export.json'];

    private const MAX_ENTRIES = 20000;
    private const MAX_TOTAL_BYTES = 300 * 1024 * 1024;

    /** Only entries up to this size are scanned for text secret markers (a bound, §5.6-style). */
    private const SECRET_SCAN_MAX_BYTES = 1024 * 1024;

    /**
     * @param  array{template_id?:string,template_version?:string,template_tree_sha256?:string,manifest_sha256?:string,generator_version?:string,expected_source_tree_sha256?:?string,never_export?:array<int,string>}  $expect
     */
    public function verify(string $archivePath, array $expect): ExportVerification
    {
        if (! is_file($archivePath)) {
            return ExportVerification::fail('platform_error', 'archive_missing');
        }

        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            return ExportVerification::fail('platform_error', 'archive_unreadable');
        }

        try {
            return $this->inspect($zip, $expect);
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string,mixed>  $expect
     */
    private function inspect(ZipArchive $zip, array $expect): ExportVerification
    {
        $count = $zip->numFiles;
        if ($count === 0) {
            return ExportVerification::fail('platform_error', 'archive_empty');
        }
        if ($count > self::MAX_ENTRIES) {
            return ExportVerification::fail('platform_error', 'too_many_entries');
        }

        // Pass 1: names, safety, total declared size, directory membership.
        $names = [];
        $total = 0;
        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                return ExportVerification::fail('platform_error', 'entry_unreadable');
            }
            $name = (string) $stat['name'];

            // Directory entries (trailing slash) carry no content and are not part of the tree hash.
            if (str_ends_with($name, '/')) {
                continue;
            }

            if (! $this->isSafePath($name)) {
                return ExportVerification::fail('integrity_mismatch', 'unsafe_entry_path');
            }

            $total += (int) $stat['size'];
            if ($total > self::MAX_TOTAL_BYTES) {
                return ExportVerification::fail('platform_error', 'archive_too_large');
            }

            $names[$i] = $name;
        }

        // Required files present.
        $present = array_flip(array_values($names));
        foreach (self::REQUIRED as $required) {
            if (! isset($present[$required])) {
                return ExportVerification::fail('integrity_mismatch', 'missing_required_file');
            }
        }

        // merchant-export.json parses and matches the expected identity.
        $metaRaw = $this->readEntryByName($zip, self::META_ENTRY);
        if ($metaRaw === null) {
            return ExportVerification::fail('integrity_mismatch', 'metadata_missing');
        }
        $meta = json_decode($metaRaw, true);
        if (! is_array($meta)) {
            return ExportVerification::fail('integrity_mismatch', 'metadata_unreadable');
        }

        $identityFailure = $this->checkIdentity($meta, $expect);
        if ($identityFailure !== null) {
            return $identityFailure;
        }

        // Pass 2: per-entry content — secret scan + tree-hash lines (excluding the metadata entry).
        $lines = '';
        foreach ($names as $index => $name) {
            $secret = $this->scanEntryForSecret($zip, $index, $name, $expect['never_export'] ?? []);
            if ($secret !== null) {
                return $secret;
            }

            if ($name === self::META_ENTRY) {
                continue; // excluded from the tree hash (it carries the hash itself)
            }

            $contentHash = $this->hashEntry($zip, $index);
            if ($contentHash === null) {
                return ExportVerification::fail('platform_error', 'entry_unreadable');
            }
            $lines .= $name . "\0" . ($this->isExecutable($zip, $index) ? 'x' : '-') . "\0" . $contentHash . "\n";
        }

        $treeHash = hash('sha256', $lines);

        // The archive's own claim must match the recomputation (I-7/§5.5.3).
        $claimed = isset($meta['source_tree_sha256']) ? strtolower(trim((string) $meta['source_tree_sha256'])) : '';
        if ($claimed !== $treeHash) {
            return ExportVerification::fail('integrity_mismatch', 'tree_hash_mismatch');
        }

        // Regeneration after expiry must reproduce the recorded identity (§5.4).
        $expectedTree = $expect['expected_source_tree_sha256'] ?? null;
        if ($expectedTree !== null && strtolower(trim((string) $expectedTree)) !== $treeHash) {
            return ExportVerification::fail('integrity_mismatch', 'tree_hash_not_reproducible');
        }

        return ExportVerification::pass($treeHash);
    }

    /**
     * @param  array<string,mixed>  $meta
     * @param  array<string,mixed>  $expect
     */
    private function checkIdentity(array $meta, array $expect): ?ExportVerification
    {
        $template = is_array($meta['template'] ?? null) ? $meta['template'] : [];
        $generator = is_array($meta['generator'] ?? null) ? $meta['generator'] : [];
        $manifest = is_array($meta['manifest'] ?? null) ? $meta['manifest'] : [];

        $pairs = [
            ['template_id', (string) ($template['id'] ?? ''), 'template_id_mismatch'],
            ['template_version', (string) ($template['version'] ?? ''), 'template_version_mismatch'],
            ['template_tree_sha256', strtolower((string) ($template['tree_sha256'] ?? '')), 'template_tree_mismatch'],
            ['manifest_sha256', strtolower((string) ($manifest['sha256'] ?? '')), 'manifest_hash_mismatch'],
            ['generator_version', (string) ($generator['version'] ?? ''), 'generator_version_mismatch'],
        ];

        foreach ($pairs as [$key, $actual, $code]) {
            if (! array_key_exists($key, $expect)) {
                continue; // the caller did not pin this field
            }
            $expected = $key === 'template_tree_sha256' || $key === 'manifest_sha256'
                ? strtolower(trim((string) $expect[$key]))
                : (string) $expect[$key];
            if ($expected !== $actual) {
                return ExportVerification::fail('integrity_mismatch', $code);
            }
        }

        return null;
    }

    /**
     * A platform secret, or a template `never_export` match, in one entry — or null if clean.
     *
     * @param  array<int,string>  $neverExport
     */
    private function scanEntryForSecret(ZipArchive $zip, int $index, string $name, array $neverExport): ?ExportVerification
    {
        $base = basename($name);

        // Names that must never ship, whatever their content.
        if ($base === 'key.properties' || preg_match('/\.(jks|keystore|p12|pfx|bcfks)$/i', $base) === 1) {
            return ExportVerification::fail('integrity_mismatch', 'secret_file_present');
        }
        foreach ($neverExport as $pattern) {
            if ($pattern !== '' && fnmatch($pattern, $name)) {
                return ExportVerification::fail('integrity_mismatch', 'never_export_match');
            }
        }

        $stat = $zip->statIndex($index);
        $size = $stat === false ? 0 : (int) $stat['size'];

        // Keystore magic bytes (JKS/BKS begin FE ED FE ED) — read only the first few bytes.
        $head = $this->readEntryHead($zip, $index, 4);
        if ($head !== null && str_starts_with($head, "\xFE\xED\xFE\xED")) {
            return ExportVerification::fail('integrity_mismatch', 'keystore_present');
        }

        // Text secret markers — only within a bounded size (a huge binary is not scanned as text).
        if ($size > 0 && $size <= self::SECRET_SCAN_MAX_BYTES) {
            $content = $this->readEntryByIndex($zip, $index);
            if ($content !== null && $this->looksLikeSecret($content)) {
                return ExportVerification::fail('integrity_mismatch', 'secret_material_present');
            }
        }

        return null;
    }

    /** PEM private-key blocks and service-account JSON fields (§5.5.4 / §5.7). Never echoes a match. */
    private function looksLikeSecret(string $text): bool
    {
        $pattern = '/-----BEGIN [A-Z ]*PRIVATE KEY-----'
            . '|"type"\s*:\s*"service_account"'
            . '|"private_key(_id)?"\s*:'
            . '|"client_secret"\s*:/';

        return preg_match($pattern, $text) === 1;
    }

    /** A relative POSIX path with no empty, `.` or `..` segment and no backslash (mirrors the generator). */
    private function isSafePath(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** True if the entry's ZIP external attributes carry a unix executable bit. */
    private function isExecutable(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        if (! $zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return false;
        }
        if ($opsys !== ZipArchive::OPSYS_UNIX) {
            return false;
        }
        $mode = ($attr >> 16) & 0xFFFF;

        return ($mode & 0o111) !== 0;
    }

    /** SHA-256 hex of an entry's content, streamed so a large file is not held whole in memory. */
    private function hashEntry(ZipArchive $zip, int $index): ?string
    {
        $stat = $zip->statIndex($index);
        if ($stat === false) {
            return null;
        }
        $stream = $zip->getStream((string) $stat['name']);
        if ($stream === false) {
            return null;
        }
        $ctx = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 1 << 16);
            if ($chunk === false) {
                fclose($stream);

                return null;
            }
            hash_update($ctx, $chunk);
        }
        fclose($stream);

        return hash_final($ctx);
    }

    private function readEntryHead(ZipArchive $zip, int $index, int $bytes): ?string
    {
        $stat = $zip->statIndex($index);
        if ($stat === false) {
            return null;
        }
        $stream = $zip->getStream((string) $stat['name']);
        if ($stream === false) {
            return null;
        }
        $head = fread($stream, $bytes);
        fclose($stream);

        return $head === false ? null : $head;
    }

    private function readEntryByIndex(ZipArchive $zip, int $index): ?string
    {
        $content = $zip->getFromIndex($index);

        return $content === false ? null : $content;
    }

    private function readEntryByName(ZipArchive $zip, string $name): ?string
    {
        $content = $zip->getFromName($name);

        return $content === false ? null : $content;
    }
}
