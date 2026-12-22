<?php

namespace Tests\Unit\AppStudio;

use App\Support\AppStudio\CanonicalManifest;
use PHPUnit\Framework\TestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-03 slice 2a) — the canonical manifest text (design §4.2 I-7)
 * is the thing a revision's `manifest_sha256` is taken over, so its exact byte form is pinned here. Keys
 * sorted at every level, two-space indent, LF, one trailing newline, list order preserved, non-ASCII
 * readable, `/` unescaped.
 *
 * This does NOT assert equality with the generator's Dart `canonicalJson` — that is GAP-160, a shared
 * fixture test for the export-integrity slice. It pins the PLATFORM form so the digest cannot change
 * silently.
 */
final class CanonicalManifestTest extends TestCase
{
    public function test_keys_are_sorted_at_every_level_with_two_space_indent_and_a_trailing_newline(): void
    {
        $text = CanonicalManifest::encode([
            'b' => 1,
            'a' => ['z' => true, 'y' => 'x'],
        ]);

        $expected = "{\n  \"a\": {\n    \"y\": \"x\",\n    \"z\": true\n  },\n  \"b\": 1\n}\n";
        $this->assertSame($expected, $text);
        $this->assertStringEndsWith("\n", $text);
        $this->assertStringNotContainsString("\r", $text);
    }

    public function test_list_order_is_preserved_and_empty_containers_are_compact(): void
    {
        $text = CanonicalManifest::encode([
            'items' => ['c', 'a', 'b'],
            'empty_list' => [],
            'empty_obj' => (array) null,
        ]);

        // list order kept; sibling object keys sorted
        $this->assertStringContainsString("\"items\": [\n    \"c\",\n    \"a\",\n    \"b\"\n  ]", $text);
        $this->assertStringContainsString('"empty_list": []', $text);
        $this->assertStringContainsString('"empty_obj": []', $text);
    }

    public function test_non_ascii_is_readable_and_slashes_are_not_escaped(): void
    {
        $text = CanonicalManifest::encode(['name' => 'متجري', 'path' => 'a/b']);

        $this->assertStringContainsString('متجري', $text, 'unicode must not be escaped to \\uXXXX.');
        $this->assertStringContainsString('"a/b"', $text, 'the forward slash must not be escaped.');
    }

    public function test_the_digest_is_order_independent_for_object_keys_and_stable(): void
    {
        $a = CanonicalManifest::sha256(['x' => 1, 'y' => 2]);
        $b = CanonicalManifest::sha256(['y' => 2, 'x' => 1]);
        $this->assertSame($a, $b, 'object-key order must not change the digest.');

        // but list order DOES matter — two orderings are different configurations
        $this->assertNotSame(
            CanonicalManifest::sha256(['l' => [1, 2]]),
            CanonicalManifest::sha256(['l' => [2, 1]])
        );
    }
}
