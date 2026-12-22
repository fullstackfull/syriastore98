# Manifest fixtures

Two fictional merchants ("Acme Shop", "Bravo Mart"; no real data, no secret) as stored manifests, with the **canonical JSON** the generator derives from them and its SHA-256:

| File | Content |
|---|---|
| `<name>.manifest.json` | the manifest as a producer would store it (any key order, four-space indent) |
| `<name>.canonical.json` | `canonicalJson(manifest)`: keys sorted at every depth, two-space indent, LF, one trailing newline, non-ASCII text unescaped |
| `<name>.canonical.sha256` | SHA-256 of the canonical bytes |

A second implementation of the canonical form (the Store Syria platform is PHP) must reproduce `*.canonical.json` and `*.canonical.sha256` byte for byte from `*.manifest.json`; the recorded `manifest.sha256` in `merchant-export.json` is this hash. `test/generator/manifest_fixtures_test.dart` keeps the files in step with the synthetic merchants in code.
