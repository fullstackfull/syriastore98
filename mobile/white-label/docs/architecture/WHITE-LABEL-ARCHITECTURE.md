# White-Label Architecture

Status: PROPOSED target architecture; sections marked IMPLEMENTED exist on this branch. Companion documents: `CONFIGURATION-CONTRACT.md` (the data), `BUILD-AND-RELEASE-STRATEGY.md` (the pipeline), `FEATURE-CAPABILITIES.md` (gating), `docs/integration/*` (Store Syria).

## Product vision in one paragraph

Store Syria (multi-tenant SaaS) lets each merchant generate an Android/iOS customer app from **one** Flutter code base: own name, icon, splash, identifiers, Firebase project, languages, theme, enabled capabilities, catalogue and commerce data, and release lifecycle. The Flutter app must therefore be *configured*, never *forked*.

## Layers

```mermaid
flowchart TB
  subgraph Studio["Store Syria App Studio (future, backend side)"]
    M[Merchant settings] --> G[Build config generator]
    M --> R[Runtime config publisher]
  end
  subgraph Build["Build time (per merchant)"]
    G --> D["white_label/<merchant>.json  (--dart-define)"]
    G --> N["native identity files: applicationId, bundle id, names, schemes, Firebase files, icons/splash"]
    D --> B[AppBuildConfig / PlatformConfiguration]
  end
  subgraph App["Flutter core app (this repo)"]
    B --> S[Startup]
    S --> RES["MerchantConfigResolver: remote -> cached -> bundled -> build fallback"]
    R -. "GET per-store app config (not yet available)" .-> RES
    RES --> MRC[MerchantRuntimeConfig]
    MRC --> TH[Theme tokens / locale / currency]
    MRC --> FC[FeatureCapabilities]
    S --> CFG["Legacy shop config (GET /api/v1/config) — still authoritative today"]
    FC --> UI[Features & navigation]
    CFG --> UI
    UI --> ADP{Backend adapter}
    ADP --> L6["Legacy 6Valley-style API (current)"]
    ADP -. later .-> SS["Store Syria customer API (when EXISTS_COMPATIBLE)"]
  end
```

### 1. Core app (this repository) — IMPLEMENTED (as is)
Feature-first Flutter app, provider + get_it, dio, go_router, server-driven home (dynamic theme engine), ~47 feature modules. Nothing merchant-specific may be a literal here (D-023): a hashed denylist scan enforces it in CI and in every generated tree.

### 2. Build-time identity — IMPLEMENTED (defines, native templates, generator) / PROPOSED (the Store Syria side that feeds it)
`lib/core/config/app_build_config.dart` reads `--dart-define`s whose defaults are the synthetic **template identity** (`template_identity.dart`), never a merchant's; `PlatformConfiguration` validates native identity values and every release gate refuses the template identity. The native projects are **data-driven templates** (`TEMPLATE-CONTRACT.md`): Android reads `android/merchant.properties` and three manifest marker pairs, iOS layers `Template.xcconfig` under a generated `Merchant.xcconfig`. The **generator** (`tool/merchant_generator/`, `SOURCE-GENERATION-AND-EXPORT.md`) turns a validated merchant manifest (`MERCHANT-MANIFEST.md`) and an asset bundle into a complete, deterministic, merchant-specific source tree and ZIP; the template is never modified. Nothing has been built on Android or iOS here (no SDK, no macOS).

### 3. Runtime merchant configuration — IMPLEMENTED (model, validation, resolver, bundled source, resolved once at startup) / DEFERRED (remote source, caching)
`MerchantRuntimeConfig` is the typed contract; `MerchantConfigResolver` provides ordered sources and the build fallback. `resolveMerchantConfig` (`lib/core/config/merchant_config_bootstrap.dart`) runs it once inside `di.init()` (`lib/di_container.dart`, CFG-2) and registers `MerchantConfigResolution` and `MerchantRuntimeConfig` in get_it; no screen, theme or menu reads them yet. No network source until Store Syria publishes an endpoint.

### 4. Backend adapters — PROPOSED (Store Syria adapters) / IMPLEMENTED (legacy catalogue and transport boundary)
Each feature already has `*_repository_interface.dart` / `*_service_interface.dart`. A Store Syria adapter is a second implementation per interface, chosen by configuration (`apiBaseUrl` + a `backendFlavor` define when needed), with response mapping isolated from transport. First steps, both done: API-1 moved the endpoint catalogue out of `AppConstants` into a typed catalogue (`LegacyEndpoints`, `lib/core/network/legacy_endpoints.dart`; `AppConstants.*` forwards under the same names; the goldens pin it), and API-2 sent the five repositories that bypassed `DioClient` through it and extracted `ApiResponseCache`. Residuals: OI-043..OI-046.

### 5. Feature capabilities — IMPLEMENTED (register) / PROPOSED (UI gating)
`AppFeature` names every capability; `FeatureCapabilities` defaults to all-on. Gating navigation/menus by capability is a later increment and must never hide a feature the merchant has not disabled.

### 6. Store Syria platform responsibilities — PROPOSED (design only; nothing implemented in Store Syria)
Store, version and validate a merchant manifest per app; run the generator in an isolated worker; host the export and serve it through short-lived signed downloads; keep every export reproducible by its hashes; publish the runtime config with `schema_version`, `revision`, `min_app_version` and a stable `store.key`; never hold or expose signing secrets or Firebase Admin credentials in an export. Full design: `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`; backend gaps `GAP-160..172` in `docs/integration/BACKEND-GAP-REGISTER.md`. The merchant owns and publishes the resulting app.

## Startup sequence (target)

1. `AppBuildConfig.current` (compile-time) → `AppEnvironment` decides TLS/logging policy. *(IMPLEMENTED)*
2. `MerchantConfigResolver.resolve()` → `MerchantRuntimeConfig` or fallback; diagnostics recorded. *(IMPLEMENTED and invoked at startup: `resolveMerchantConfig` inside `di.init()`, CFG-2; the result is registered but nothing reads it yet)*
3. Apply brand tokens, default locale/currency, capabilities. *(PROPOSED — today `ThemeController`/`LocalizationController` read the legacy shop config)*
4. Fetch legacy `/api/v1/config` as today; fields migrate to the merchant config one by one. *(current behaviour. CFG-3 added `mergeLegacyShopConfig`, a tested read-through adapter from the legacy `ConfigModel` to `MerchantRuntimeConfig` that no application code calls yet; the groups it cannot map are CFG-4, PROPOSED)*
5. Theme engine syncs the published home page. *(IMPLEMENTED, existing)*

## Invariants

- A plain `flutter run` with no defines must behave exactly like the historical app (regression protection: `test/core/config/app_build_config_test.dart`).
- Production builds never trust invalid certificates and never log credentials.
- Bad merchant data degrades to the fallback; it never crashes startup.
- Store identity (`store.key`) ≠ public app identity (name/bundle id); both are explicit.
- Store Syria is read-only for this project; gaps are documented, not worked around in the app.

## Migration path (increments, each reversible)

| # | Increment | Status |
|---|---|---|
| 1 | Identity via defines, environment profile, config models + tests | IMPLEMENTED (this branch) |
| 2 | Invoke the resolver at startup with a bundled `white_label/<merchant>.json`; surface diagnostics in debug | IMPLEMENTED (CFG-2) |
| 3 | Apply brand tokens/locale/currency from `MerchantRuntimeConfig` when present | PARTIAL: the legacy `ConfigModel` is mapped onto `MerchantRuntimeConfig` (CFG-3, IMPLEMENTED and tested as `mergeLegacyShopConfig`, but not called by application code yet); applying the tokens to theme, locale and currency is PROPOSED (BR-3/BR-4 in THEME-ENGINE.md, CFG-4) |
| 4 | Typed legacy endpoint catalogue; transport/mapping separation | IMPLEMENTED (API-1/API-2; residuals OI-043..OI-046) |
| 5 | Capability-based gating of menus/routes | PROPOSED (CAP-1) |
| 6 | Native identity generator + CI build matrix | PROPOSED (BLD-1); the release-configuration validator (BLD-2) is IMPLEMENTED |
| 7 | Store Syria adapters once endpoints are `EXISTS_COMPATIBLE` | DEFERRED |
