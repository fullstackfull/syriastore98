# Canonical-JSON parity corpus (P3-7)

Store Syria's platform will write merchant manifests in **PHP**, and the export's tree hash is computed over the canonical bytes. So "nearly the same JSON" is not a cosmetic difference: it is a merchant download that fails verification for a reason nobody can see. A document describing the rules cannot be asserted against; this corpus can.

`index.json` lists every case with its input, its expected canonical file, the byte length and the SHA-256. Paths are relative to this directory. The two merchant cases point into `../manifests/`, which **owns** those bytes (`<name>.canonical.json`, guarded by `test/generator/manifest_fixtures_test.dart`) — a second copy here would be a second source of truth and the two would drift. `canonical/edge-shapes.json` is this directory's own: one value per documented rule, with the input's keys deliberately out of order.

A second implementation passes when, for every case, it reads `input`, canonicalises it and produces the expected bytes exactly — not an equal JSON document, the same bytes.

The rules are in `index.json` (`rules`) and, in full, on `canonicalJson` in `tool/merchant_generator/generator.dart`. For a PHP encoder the practical shape is: sort object keys at every depth by UTF-16 code unit, encode with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT`, convert PHP's four-space indent to two, use LF, end with exactly one newline, and refuse any number that is not an integer of magnitude ≤ 2^53 rather than printing it.

Two traps this corpus makes visible:

- **`edge-shapes` includes a `\u0001` and a `\u001f`.** The five named escapes (`\b \t \n \f \r`) are named; every other character below U+0020 is `\u00xx` with **lower-case** hex. PHP's `json_encode` already does this; a hand-rolled encoder usually does not.
- **`integers` includes ±2^53.** Beyond that there is no portable spelling (a PHP float or a JavaScript number cannot hold it exactly), so this implementation refuses the value instead of rewriting it, and the manifest parser refuses it earlier still with `manifest_number_unsupported` and the field path.

The other half of the contract — the **export tree hash** — is per template version and is not fixtured here: it changes whenever an exported file changes. Every export carries its own `source_tree_sha256` in `merchant-export.json`, and `tool/verify_merchant_export.dart` recomputes it (`--expected-tree-sha256` pins an expected value for a release).

## The consumption contract (what the platform side must do)

Written down so the PHP implementation can be built against it without reading Dart:

1. **Read `index.json`.** `canonical_json_version` is the contract version; a consumer that does not recognise it must refuse rather than guess. Every path in `cases[]` is relative to this directory.
2. **For each case:** read `input`, canonicalise it with the rules in `rules[]`, and compare with the file at `canonical`. The comparison is **bytes**, not a JSON equality check — `sha256` and `bytes` are given so a failure can be localised (a digest mismatch with a matching length is content; a length mismatch is usually escaping or indentation).
3. **`bytes` is the UTF-8 byte length** of the canonical file — what PHP's `strlen()` returns, not a character count. (This field was wrong once, in the opposite direction, and only a cross-language check found it: Dart's `String.length` counts UTF-16 code units, so every case with Arabic text or an em dash read smaller than the file on disk.)
4. **What the platform owes the generator**, beyond byte equality: the manifest it stores must be the one it sends, because the digest recorded in `merchant-export.json` is taken over these bytes. Canonicalise once, store the canonical form, and hash that.
5. **What is deliberately *not* here:** the export **tree hash**. It is per template version, it changes whenever an exported file changes, and it travels inside each export (`merchant-export.json` → `source_tree_sha256`), checkable with `dart run tool/verify_merchant_export.dart <dir>` and pinnable for a release with `--expected-tree-sha256`. A fixture for it would be stale on the next commit.
6. **When the contract changes:** bump `canonical_json_version`, regenerate, and say so in the commit. The Dart side fails first — `test/generator/parity_fixtures_test.dart` compares the committed bytes, the digest and the UTF-8 length on every run — so the platform team learns from a red build here, not from a merchant's failed download.

Verified on 2026-10-28 (Session 8): the Dart checker reports the corpus current on two consecutive runs, and an independent reader in another language (python) reproduces every digest and every byte count from the committed files.

Refresh deliberately, and only with a reason recorded in the commit:

```bash
dart run tool/generate_parity_fixtures.dart            # check; changes nothing
dart run tool/generate_parity_fixtures.dart --write    # refresh
```
