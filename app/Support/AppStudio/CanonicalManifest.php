<?php

namespace App\Support\AppStudio;

/**
 * Phase 07 App Builder (Amendment 04, AB-03) — the canonical text a revision's `manifest_sha256` is
 * computed over (design §4.2 I-7).
 *
 * The canonical form: keys sorted ascending (byte order) at EVERY level, two-space indent, LF line
 * endings, exactly one trailing newline, list order preserved, non-ASCII kept readable (not `\uXXXX`),
 * and `/` not escaped. This mirrors the generator's Dart `canonicalJson` (`app-unlock` `generator.dart`).
 *
 * BYTE-FOR-BYTE EQUALITY WITH THE DART SIDE IS NOT YET PROVEN (design I-7 / GAP-160): a shared-fixture
 * test that feeds one manifest to both implementations and compares the text is the only thing that can
 * establish it, and it belongs with the export-integrity slice (I-7 fails an export as
 * `integrity_mismatch` on a digest disagreement). Until then this is the PLATFORM's canonical form,
 * internally consistent and deterministic, used to give a revision a stable identity — it is NOT a claim
 * that it equals the generator's output.
 *
 * A dedicated encoder (not `json_encode(..., JSON_PRETTY_PRINT)`) because PHP's pretty printer emits a
 * four-space indent with no option to change it, and the indent width is part of the canonical text the
 * digest is taken over.
 */
final class CanonicalManifest
{
    /** Canonical UTF-8 text for a decoded manifest array, with one trailing newline. */
    public static function encode(array $data): string
    {
        return self::value($data, 0) . "\n";
    }

    /** The SHA-256 of the canonical text — a revision's content identity. */
    public static function sha256(array $data): string
    {
        return hash('sha256', self::encode($data));
    }

    private static function value(mixed $value, int $depth): string
    {
        if (is_array($value)) {
            return self::isList($value) ? self::list($value, $depth) : self::object($value, $depth);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_int($value) || is_float($value)) {
            return self::scalarJson($value);
        }

        // string
        return self::scalarJson((string) $value);
    }

    private static function object(array $data, int $depth): string
    {
        if ($data === []) {
            return '{}';
        }

        $keys = array_keys($data);
        sort($keys, SORT_STRING);

        $inner = str_repeat('  ', $depth + 1);
        $lines = [];
        foreach ($keys as $key) {
            $lines[] = $inner . self::scalarJson((string) $key) . ': ' . self::value($data[$key], $depth + 1);
        }

        return "{\n" . implode(",\n", $lines) . "\n" . str_repeat('  ', $depth) . '}';
    }

    private static function list(array $data, int $depth): string
    {
        if ($data === []) {
            return '[]';
        }

        $inner = str_repeat('  ', $depth + 1);
        $lines = [];
        foreach ($data as $item) {
            $lines[] = $inner . self::value($item, $depth + 1);
        }

        return "[\n" . implode(",\n", $lines) . "\n" . str_repeat('  ', $depth) . ']';
    }

    /** A single scalar, encoded with readable unicode and unescaped slashes. */
    private static function scalarJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** A zero-indexed, contiguous array is a JSON list; anything else is an object. */
    private static function isList(array $data): bool
    {
        return array_is_list($data);
    }
}
