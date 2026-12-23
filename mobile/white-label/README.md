# Store Syria white-label customer app (Flutter)

Flutter customer application core that Store Syria will configure per merchant
(own name, identifiers, Firebase project, languages, theme and capabilities)
instead of forking. The core carries no merchant identity: `API_BASE_URL`
defaults to the inert `https://api.template.invalid` (it never resolves) and
each merchant's value comes from the merchant manifest through the generator
(`docs/architecture/SOURCE-GENERATION-AND-EXPORT.md`). The API paths it calls
are the legacy 6Valley-style catalogue; Store Syria integration is specified
but intentionally not wired (see `docs/integration/`).

The Dart package is named `syriapharmacy` for historical reasons and is not the
customer-facing identity.

## Toolchain
- Flutter **3.47.7** stable / Dart 3.13.5 (`pubspec.lock` is committed; use `--enforce-lockfile`).
- Android builds need the Android SDK (compileSdk 36, NDK 28.2.13676358, JDK 21); iOS needs macOS/Xcode.

## Everyday commands
```bash
flutter pub get --enforce-lockfile
flutter analyze            # 0 errors required
flutter test               # full suite
flutter run --dart-define-from-file=white_label/dev.json
```
Merchant/production builds add `--dart-define-from-file=white_label/<merchant>.json`
and `--dart-define=APP_ENV=production` (strict TLS, no insecure overrides).
Release builds require `android/key.properties`; without it Gradle fails on purpose
(`-PallowDebugSignedRelease=true` allows a local, non-distributable build).

## Project memory
Everything a new contributor or Claude Code session needs is in the repository:
start with [`CLAUDE.md`](CLAUDE.md), then `docs/project/PROJECT-STATE.md` and
`docs/project/SESSION-HANDOFF.md`. Architecture and the configuration contract are
under `docs/architecture/`, discovery reports under `docs/discovery/`.
