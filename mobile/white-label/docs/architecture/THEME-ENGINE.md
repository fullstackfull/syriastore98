# Theme Engine: server-driven home, theme tokens and merchant-branding seams

| | |
|---|---|
| Status | Reference for the **existing** engine (IMPLEMENTED, inherited) plus **PROPOSED** white-label seams. Nothing marked PROPOSED or DEFERRED exists in code. |
| Date and lineage | 2026-10-21 · audited baseline `9b4206c0d2fded6249a7e23be4da537e27e04d8e` · code audited at `28340be`; branch head at review `edead79`, and `git diff 28340be HEAD -- lib test` touches no file in the scope below (only auth, checkout, profile and tracking files plus one new remember-me test), so every `path:line` here holds at `edead79`, except the render-matrix and catalogue rows of section 6 and the `BrandingTokens`/DI-wiring references of sections 0 and 7, which were re-measured at `4bd3b48` · Store Syria snapshot `1eebc721` (read-only; [STORE-SYRIA-SNAPSHOT](../integration/STORE-SYRIA-SNAPSHOT.md)) |
| Scope | `lib/features/dynamic_theme/**`, `lib/theme/**`, theme wiring in `lib/main.dart`, `test/dynamic_theme_*`, `test/theme_action_resolver_test.dart`, `test/section_variant_coverage_test.dart` |
| Labels | VERIFIED (read in code at the cited line) · INFERRED · PROPOSED · IMPLEMENTED · TESTED (a named test asserts it; results are the recorded baseline in [08-TEST-BASELINE](../discovery/08-TEST-BASELINE.md), 134/134 at `2b8bc09`, **not re-run for this document**) · BLOCKED · DEFERRED. A row without its own label is VERIFIED. |
| Evidence | [theme_system](../discovery/evidence/architecture/theme_system.md) · [reader_platform_theme_settings](../integration/evidence/reader_platform_theme_settings.md) · [matrix_config_theme_seller_misc](../integration/evidence/matrix_config_theme_seller_misc.md) · [API-CONTRACT-MATRIX](../integration/API-CONTRACT-MATRIX.md). Disagreements with them are listed in section 9. |

**Contents:** [0 Summary](#0-summary) · [1 Sync and render flow](#1-sync-and-render-flow) · [2 Wire contract](#2-wire-contract) (endpoints, payload, revision/ETag, caches, fallback, FCM beacon) · [3 Renderer registry](#3-section-renderer-registry-and-families) · [4 Action resolution](#4-action-resolution) · [5 Tokens and colour sources](#5-theme-tokens-and-colour-sources) · [6 Test coverage](#6-test-coverage-map) · [7 Branding injection points (PROPOSED)](#7-merchant-branding-injection-points-proposed-unless-marked) · [8 Store Syria gap](#8-store-syria-today-versus-what-the-app-endpoints-expect) · [9 Corrections and defects](#9-corrections-to-the-evidence-and-defects-found) · [10 Next increments (PROPOSED)](#10-next-increments-proposed-each-small-and-test-backed-none-started)

## 0. Summary

| # | Finding | Label |
|---|---|---|
| 1 | The published payload replaces only the **body** of the home screen; app bar, search, drawer and bottom nav stay native (`dynamic_home_view.dart:14-23`). 34 section types, 7 renderer classes, one registry (`theme_engine.dart:25-33`). | IMPLEMENTED · TESTED |
| 2 | Both theme endpoints are legacy 6Valley-style (`/api/v1/theme/version`, `/api/v1/theme/home`). Store Syria serves neither (section 8). With no endpoint the app shows its built-in home, silently (section 2.6). | VERIFIED · OLD_BACKEND_DEPENDENT · AWAITING_STORE_SYRIA |
| 3 | Resume and FCM-beacon re-sync cannot see a republish inside a live process, because `DioClient` caches `/api/v1/theme/version` in a map with no expiry (section 2.5). Only pull-to-refresh or a language switch clears it. | VERIFIED (code) · INFERRED (runtime effect, no test) |
| 4 | **SUPERSEDED (Session 4-5).** `light()`/`dark()` honour their parameters and build from `MerchantPalette`; `MaterialApp` is given `darkTheme` and `themeMode`; `MerchantRuntimeConfig.branding` drives the whole chrome palette, the logo and the type family. The original sentence, kept for the trail: Brand colours from the legacy `/config` reach `light()`/`dark()` but those functions never read their parameters, and `MaterialApp` has no `darkTheme`/`themeMode`. `MerchantRuntimeConfig.branding` has **no consumer in the theme or UI code**: the config is resolved at startup (CFG-2) and the CFG-3 adapter can map the legacy colours onto it, but nothing calls the adapter or applies the config to a theme (section 5.3, 7). | VERIFIED |
| 5 | `tokens.typography` and `tokens.branding` are parsed and never consumed; `component_version` and `SectionSource.note` likewise. | VERIFIED |
| 6 | The FCM beacon is handled in the foreground only and has no publisher in Store Syria (section 2.7). | VERIFIED |

## 1. Sync and render flow

```mermaid
flowchart TD
  T1["cold start: DynamicHomeSections.initState<br/>dynamic_home_view.dart:66-76"] --> S
  T2["app resume (WidgetsBindingObserver)<br/>controller:36-39"] --> S
  T3["FCM foreground data beacon<br/>notification_helper.dart:85-94"] --> S
  T4["pull-to-refresh: sync(force: true)<br/>home_screens.dart:66-72, 238-242"] --> P
  S["sync() controller:163"] --> C{"first sync and nothing renderable?"}
  C -- yes --> CACHE["read Drift cache, home + header, render at once :173-182"]
  C -- no --> V
  CACHE --> V["GET /api/v1/theme/version :207<br/>(DioClient-cached, section 2.5)"]
  V -- "revision 0, schema_version > 0" --> DROP["server unpublished: clear memory + disk :209-223"]
  V -- "revision 0, schema_version 0 (offline / 404)" --> KEEP["keep what renders :224-228"]
  V -- "isNewerThan(held)" --> P
  V -- "not newer" --> DONE["nothing to do :230"]
  P["GET /api/v1/theme/home?page=home&device=..<br/>If-None-Match: held checksum :233-238"] -- 304 --> DONE
  P -- "200 renderable" --> COMMIT["cache, commit, then fetch header page :261-286"]
  P -- "200 not renderable" --> DROP2["drop held page, legacy home :250-259"]
  P -- "error / 404" --> ERR["_lastError, keep held page :240-244"]
  COMMIT --> UI["hasPublishedTheme: DynamicHomeSections draws header + home sections"]
```

## 2. Wire contract

### 2.1 Endpoints and headers (VERIFIED)

| Item | Value | Where |
|---|---|---|
| Revision check | `GET /api/v1/theme/version` returns `{revision, checksum, schema_version, engine_version}`; any exception, 404 or non-map becomes `ThemeRevision.none` | `app_constants.dart:51`; `dynamic_theme_repository.dart:64-82` |
| Page | `GET /api/v1/theme/home?page=<home, header or slug>&device=<mobile or tablet>`; status below 400 and 404 are answers, not exceptions; `page` is interpolated unencoded | `app_constants.dart:50`; repository `:85-136` (URL `:96`, `validateStatus` `:101`) |
| Device class | `tablet` when the display's shortest side is 600 dp or more, else `mobile`; read from `PlatformDispatcher`, no `BuildContext` | repository `:51-61` |
| Legacy listing | `/api/v1/theme/sections`: declared, no call site; path pinned by the endpoint golden | `LegacyEndpoints.themeSectionsUri` (`lib/core/network/legacy_endpoints.dart`; was `app_constants.dart:52` before API-1); `test/goldens/legacy_endpoints.txt` |
| Negotiation headers | `X-UI-Components` (the 34 types, comma separated), `X-UI-Engine: 1`, `X-UI-Schema: 1` on both theme calls; **not** on section-data calls | `capability_registry.dart:24-33,89-93`; repository `:68,91` |
| Conditional request | `If-None-Match: "<held payload checksum>"` | repository `:92` |
| Language | default Dio header `lang` (language code); the server folds every section's text to it, so a language switch is a content change the revision cannot see | `dio_client.dart:69`; `app_constants.dart:292`; controller `:352-358` |
| Section data | `source.endpoint` requested verbatim through `dioClient.get`, `guest_id=1` appended when absent | repository `:138-155`; `theme_schema.dart:92-105` |
| Auth | Dio default headers carry `Authorization: Bearer <token>` on every request, including `Bearer null` for guests | `dio_client.dart:62-64` |

### 2.2 `ThemePayload` (`theme_schema.dart:369-441`)

| Field | Parse rule | Notes |
|---|---|---|
| `page` | default `home` | |
| `revision` | int, default 0 | 0 means never published |
| `schema_version`, `engine_version` | int, default 0 | client constants are 1 and 1 |
| `checksum` | string or null | per-client hash; source of the ETag the client sends |
| `content_stamp` | string or null | echo of the **version endpoint's** checksum; makes rollback detection possible (`:392-396`) |
| `published_at` | string or null | diagnostics only |
| `tokens` | `{colors, typography, layout, branding}` maps | section 5.1 |
| `sections[]` | each parsed leniently; entries with empty `type` dropped (`:435`) | section 2.3 |
| `compatibility.withheld` | map type to reason | shown only by `ThemeEngineDiagnostics`, which has no caller |
| `isRenderable` | `revision > 0 && sections.isNotEmpty` (`:419`) | the single gate for "show the server page" |

### 2.3 `ThemeSectionSchema` (`theme_schema.dart:240-329`)

| Field | Rule |
|---|---|
| `uuid` | survives publishes; fallback `section-<id>` (`:305`). Keys all per-section client state. |
| `id` | database row id; used for impressions (`dynamic_home_view.dart:52-57`) |
| `type` | selects the renderer |
| `variant` | `variant`, else `settings.style`, else `settings.layout` (`:310-312`) |
| `component_version` | int, default 1; **no reader** |
| `settings` | `ThemeSettings`: total accessors `string/integer/decimal/flag/action` (`:190-228`) |
| `blocks[]` | `{id, type, settings}`; blocks with empty type dropped (`:318`) |
| `cards[]` | null means "not banner-backed"; card has `image`, `image_mobile`, `image_2/3`, `title`, `subtitle`, `eyebrow`, `button_text`, `badge`, `icon`, `text_color`, `background`, `span`, `banner_id`, `action` (`:143-183`) |
| `source` | `kind` inline, api or none; `endpoint`, `params`, `note` (unread), `deal_ends_at`, `tabs[]` (`:65-121`) |
| `view_all` | server-decided `ThemeAction`; absent on older servers (local guess then applies, `theme_view_all.dart:44-62`) |
| `experiment` | `{key, variant}` becomes `key:variant` and rides on the section impression |

All coercion helpers return null or a fallback and never throw (`:494-531`). TESTED: `dynamic_theme_schema_test.dart:12-95`.

### 2.4 Revision, checksum, ETag, 304, 404

| Situation | Behaviour | Where |
|---|---|---|
| Version call failed, 404, or not a map | `ThemeRevision.none`; cache kept; nothing downloaded | repository `:75-81`; controller `:224-228` |
| `revision == 0` and `schema_version > 0` | server says unpublished: clear section data, pages, memory payloads and the Drift rows | controller `:209-223` |
| `revision > 0` differs from held | refetch | `theme_schema.dart:471` |
| Same revision, held `content_stamp` present | refetch iff version `checksum != content_stamp` (rollback republished under a higher revision is still caught) | `:476` |
| Same revision, no `content_stamp` (older server) | compares two different hash spaces, so effectively always refetch; the ETag then yields a 304 | `:480` |
| `force: true` | skip the version call, still send `If-None-Match` | controller `:206,233-238` |
| 304 | `withSuccess(null)`; held page kept | repository `:105-107`; controller `:246-248` |
| 404 on `loadPage(slug)` | `withError('page_gone')`; stored as `ThemePayload.none`, screen says "no content" | repository `:109-113`; controller `:121-124` |
| 404 on the home `sync` | treated as a failed download: `_lastError` set, held page kept | controller `:240-244` |
| 200 but not renderable while a page is held | held page dropped, legacy home returns | controller `:250-259` |
| 200 with a new `checksum` | clear section data, retry cooldowns, loading flags and held pages; `AnalyticsReporter.resetSectionViews()`; commit; refetch `header` with its own ETag | controller `:261-286` |

TESTED: `dynamic_theme_controller_test.dart:72-277` (12 sync scenarios), `dynamic_theme_schema_test.dart:97-134`. NOT tested: the repository's 304, 404, non-map and cache paths, and `DioClient` caching.

### 2.5 Cache layers

| Layer | Holds | Key | Lifetime | Where |
|---|---|---|---|---|
| A. Drift `cache_response` | raw renderable payload per page; header column holds `{"revision": n}` only (no credentials) | `/api/v1/theme/home::<page>` | replaced on success; deleted when a payload is unrenderable, when the server says unpublished, and on a language switch (`database.clearCacheResponses()`) | repository `:31,36-42,126-130,177-196`; `localization_controller.dart:41-44` |
| B. Controller memory | `_payload`, `_header`, `_pages`, section data by uuid, failure cooldown (30 s) | slug or uuid | process; cleared per section 2.4 | controller `:49-85,305-338` |
| C. `DioClient` memory map | any cacheable GET response | path + sorted query + `#<lang>` | **no expiry**; cleared only by `clearMemoryCache()` (pull-to-refresh, language switch) | `dio_client.dart:92,186-189,358-361`; `home_screens.dart:240` |
| D. `DioClient` SharedPreferences | same, JSON-encoded | `api_cache_<key>` | TTL 300000 ms, replaced by the value of `GET /api/v1/cash` (MISSING in Store Syria) | `dio_client.dart:99-101,192-212` |

`/api/v1/theme/version` is in the cacheable list (`dio_client.dart:126`); `/api/v1/theme/home` is not (`:121-137`). Consequence (INFERRED, no test touches `DioClient`): after the first successful version answer in a process, every later non-forced `sync()` (resume, beacon) gets that same answer from layer C. A republish becomes visible on pull-to-refresh, language switch or the next cold start (layer D's 5 minutes then applies). The evidence says only "5-minute TTL"; the TTL belongs to layer D. Catalogue rails fetched through `source.endpoint` use the same layers for the endpoints in that list.

### 2.6 Fallback home

`hasPublishedTheme` is `payload.isRenderable` (controller `:151`). False on first run offline, on a shop that never published, on a payload this build cannot draw, and after "unpublished". Then `home_screens.dart:185-186` (and `aster_theme_home_screen.dart:180-181`) keep the app's original home widgets; true swaps in `DynamicHomeSections` (`home_screens.dart:546-548`; `aster_theme_home_screen.dart:268-270`) and `HomePage.loadData` skips the legacy rail fetches that only feed the hidden widgets (`home_screens.dart:78,124-144`). With Store Syria today both routes are absent, so the app stays on its built-in home (INFERRED from repository `:75-81`; skeptic S2 in the matrix evidence agrees).

### 2.7 FCM beacon `theme_updates_user_app`

| Aspect | Fact |
|---|---|
| Constants | topic `theme_updates_user_app`, data `type: theme_version_changed` (`app_constants.dart:314-318`) |
| Subscription | only inside `SplashController.initConfig` after a successful legacy `GET /config` (`splash_controller.dart:124-148`); a failed config means no subscription |
| Handler | foreground `FirebaseMessaging.onMessage`: `di.sl<DynamicThemeController>().sync()` then return, no notification shown (`notification_helper.dart:85-94`). The background handler does nothing for it (`:445-456`) and, in debug builds only, dereferences `message.notification!` (INFERRED null-check failure for a data-only message) |
| Publisher | none in Store Syria (`grep` of `app routes packages config database` for the topic and the type: 0 hits); gap GAP-008, GAP-143 |
| Effect | currently ineffective inside a live process because of layer C (section 2.5) |

## 3. Section renderer registry and families

`SectionRendererRegistry` maps type to renderer (`section_renderer_registry.dart:17-41`). A type with no renderer is recorded in `unhandledTypes` and skipped; a renderer may decline via `canRender` or return null; a renderer that throws costs only its section (`:49-73`). Adding a type is three edits: write the renderer, add it to `ThemeEngine.renderers` (`theme_engine.dart:25-33`), add its type to `ThemeCapabilities.components` (`capability_registry.dart:40-86`). TESTED: the two sets must be equal (`dynamic_theme_schema_test.dart:267-277`). The server chooses what to send from the declared list, not from version numbers (`capability_registry.dart:1-17`). Registration: `di_container.dart:543`, `main.dart:195-196`.

| Renderer (family) | Types (34 in total) | `canRender` | Data | Display styles: variant to layout |
|---|---|---|---|---|
| `BannerSectionRenderer` | `hero_banner`, `promotional_banner`, `split_banner`, `banner_mosaic`, `banner_strip`, `store_banner` (`banner_section_renderer.dart:48-55`) | `cards` non-empty (`:60`) | inline `cards` | hero: carousel; strip: strip; split: 2-column grid; mosaic: mosaic, or swipe row when `settings.display == swipe`; store: `grid, mosaic, strip, split, swipe`, default carousel; promotional: `rail, overlap, swipe`, default grid (`:104-129`). `grid` and `rail` both draw the same `_Row` (`:74,79`). |
| `ProductSectionRenderer` | `product_slider`, `featured_deal`, `clearance_sale`, `deal_of_the_day`, `flash_deal`, `category_showcase`, `brand_showcase`, `bundle`, `vendor_showcase` (`product_section_renderer.dart:34-47`) | `source.isApi` (`:51`) | GET `source.endpoint`; `limit` 1-40, default 10 | default group: `grid, list, carousel, spotlight`, default rail; bundle: grid only; vendor: `grid` else rail; flash: `grid`, `banner` (spotlight), else rail; deal of the day: `card` (grid), `banner` (carousel), else spotlight (`:228-251`) |
| `TaxonomySectionRenderer` | `category_grid`, `brand_slider`, `vendor_slider` (`taxonomy_section_renderer.dart:32`) | `source.isApi` (`:35`) | GET `source.endpoint` | category: `cards, tiles, chips`, default circles; brand: `grid, story`, default card rail; vendor: `rail, compact, logos, storefront`, default shop cards (`:61-84`) |
| `ContentSectionRenderer` | `usp_strip`, `stats_bar`, `testimonials`, `faq`, `interest_tiles`, `price_tiles`, `app_download` (`content_section_renderer.dart:24-32`) | blocks non-empty, except `app_download` (`:39-40`) | inline `blocks` | faq: `two_column, cards`, default panel; testimonials: `wall, compact`, default cards; tiles: `circles, rail`, default grid; price tiles: one look; usp/stats/app_download: `plain, dark`, default boxed; `stats_bar` always uses its own panel (`:45,104-129`) |
| `UtilitySectionRenderer` | `product_tabs`, `stories`, `branches`, `before_after`, `shipping_cutoff`, `coupon_strip`, `custom_html` (`utility_section_renderer.dart:36-44`) | per type (`:47-54`): tabs need an API tab, coupons an API source, html needs `content` | tabs and coupons via API; rest inline | tabs: `grid` else rail (`:218-219`); branches: `list` else cards; cutoff: `card` else strip; coupons: `cards, strip`, default tickets (`:98-113`); stories: `bubbles` default, any other variant draws 150x210 cards (`:280-282`); `custom_html` renders merchant HTML with `HtmlWidget` (`:979-996`) |
| `AnnouncementSectionRenderer`, `SpacerSectionRenderer` | `announcement_bar`, `spacer` (`chrome_section_renderer.dart:18,65`) | announcement needs `text` (`:21`) | inline | bar background falls back to `ThemeStyle.primary`; spacer height 0-200, default 24 |

Shared frame (`theme_section_shell.dart`): `title`, `eyebrow`, `subtitle`, `alignment` (start or center), `heading_style` (standard, editorial, compact), `background`, `padding_top`/`padding_bottom` (web pixels x 0.35, clamped 0-48, default 24, `:29-30,60-61`), `view_all` (default true; `theme_view_all.dart:27-36`). `flash_deal` gets a primary-tinted band when no background is set (`:39-42`).

### Error isolation (VERIFIED)

| Layer | Mechanism | Limit |
|---|---|---|
| Parse | total coercion helpers (`theme_schema.dart:494-531`) | none known |
| Construction | `try/catch` around `canRender` and `build`; null becomes `SizedBox.shrink()` (`section_renderer_registry.dart:60-72`; `dynamic_home_view.dart:206`) | TESTED for unknown, declining and throwing types (`dynamic_theme_registry_test.dart:61-108`) |
| Descendant build | `ErrorWidget.builder = (details) => const SizedBox.shrink()` **only when `kReleaseMode`** (`main.dart:105-107`); debug keeps the red screen | global to the whole app, not theme-specific; not covered by a test |
| Data | controller `try/catch`, 30 s retry cooldown per section (`controller:67,184-191,315-333`); `_productsFrom` returns an empty list on any error (`product_section_renderer.dart:212-214`) | one malformed product row hides the whole rail |
| HTML | `onErrorBuilder` returns nothing (`utility_section_renderer.dart:992`) | the renderer's own comment says script-free native `HtmlWidget`, no WebView (`:976-978`); no app-side sanitiser exists, so markup, remote images and link targets stay merchant-controlled (INFERRED for runtime effect) |

## 4. Action resolution

`ThemeAction {type, url, slug, id, query, collection, campaign, label}` is the server's parse of the merchant's storefront URL (`theme_schema.dart:17-62`). `ThemeActionResolver.isNavigable` decides whether a card is tappable at all (`theme_action_resolver.dart:24-41`); `go` navigates (`:44-99`). TESTED only for `isNavigable` (`theme_action_resolver_test.dart`, 5 tests); `go()` has no test.

| Type | Needs | Destination | Gap |
|---|---|---|---|
| `product` | slug or id | product details route | |
| `category`, `brand` | id (slug alone falls back to the external URL) | brand/category list; title = `label`, else local `CategoryController` list (categories only), else slug (`:133-156`) | |
| `vendor` | slug or id | top-seller route | |
| `search` | none | search screen | `query` parsed, ignored |
| `cart`, `wishlist` | none | those screens | |
| `campaign` | id | always the Flash Deals screen | campaign code ignored |
| `collection` | `collection` | `featured, latest, best_selling, top_rated, discounted, all` map to product lists; `clearance`, `featured_deal`, `all_categories`, `all_brands`, `all_vendors` have routes; anything else opens `url` (`:168-210`) | |
| `page` | slug | pushes `ExperiencePageScreen` with `Navigator.push`, not a go_router route (`:159-166`); that screen calls `loadPage` and wraps its own `ThemeStyle` (`experience_page_screen.dart:37,118-120`) | not deep-linkable |
| `url` or unknown type | url | `launchUrl(externalApplication)` when `Uri.hasScheme` (`:212-224`) | any scheme is launched; SECURITY_SENSITIVE. A branch phone number is turned into a `tel:` action (`utility_section_renderer.dart:416-420`), so any allow-list must keep `tel:` |
| none | none | not tappable | |

Incoming links are a separate path: `DeepLinkResolver` asks `GET /api/v1/deep-link/resolve` and falls back to `readLocally` for `/product`, `/brand`, `/products`, `/track-order`, `/go` (`lib/data/services/deep_link_resolver.dart:67,86`; TESTED in `deep_link_resolver_test.dart`). Theme taps never use it. Section impressions and banner clicks go to `POST /api/v1/analytics/events` (`dynamic_home_view.dart:137`; `banner_section_renderer.dart:88`), MISSING in Store Syria.

## 5. Theme tokens and colour sources

### 5.1 `ThemeStyle` (`theme_style.dart`; `ThemeTokens` at `theme_schema.dart:332-366`)

| Token | Getter | Fallback when absent or `inherit` |
|---|---|---|
| `colors.primary` | `primary` (`:40`) | `ThemeData.primaryColor` |
| `colors.accent` | `accent` (`:42`) | `colorScheme.secondary` |
| `colors.surface` | `surface` (`:45`) | `cardColor` |
| `colors.text` | `textPrimary` (`:48`) | `textTheme.bodyMedium.color`, else `onSurface` |
| `colors.muted_text` | `mutedText` (`:52`) | `hintColor` |
| `colors.border` | `border` (`:54`) | `dividerColor` |
| `layout.border_radius` | `radius` (`:58-62`) | 8, clamped 0-40 |
| `typography.*`, `branding.*` | group switch only (`:89-91`); no getter, no consumer | none; `ThemeTokens.isEmpty` ignores `branding` (`theme_schema.dart:347`) |

Colour parser accepts `#RGB`, `#RRGGBB`, `#AARRGGBB`, hash optional (`:68-84`). `ThemeStyle.of` outside a themed page returns an empty-token style over the ambient theme (`:26-38`). Provided by `DynamicHomeSections` from the **home** payload's tokens, also for the header page's sections (`dynamic_home_view.dart:153-170`), and by `ExperiencePageScreen` from the page's own tokens.

Precedence inside a section (INFERRED from the getters): a section setting such as `background` or card `text_color` wins, then the payload token, then `ThemeData`. Hard-wired exceptions bypass all three: 19 `BrandColors`/`BrandGradients` references in 7 engine files (`taxonomy_section_renderer.dart:291-412` x8, `theme_shop_header.dart:72-164` x5, `theme_view_all.dart:84,90`, gradients at `content_section_renderer.dart:778`, `product_section_renderer.dart:158`, `utility_section_renderer.dart:676`, `banner_section_renderer.dart:527`). The section shell also bypasses the payload token: its eyebrow and heading rule read `Theme.of(context).colorScheme.primary` (`theme_section_shell.dart:112,136,157`), so `tokens.colors.primary` does not recolour them (VERIFIED; it does follow `ThemeData`, which matters for BR-3). The comment in `custom_theme_colors.dart:6-7` ("server tokens still win inside App Builder sections") is therefore only partly true.

### 5.2 `BrandColors` and `BrandGradients` (`custom_theme_colors.dart`)

`BrandColors` holds ten `const` values (`:8-21`): primary `#7B3FE4`, blue `#26ABF2`, magenta `#BF23CD`, ink, inkSoft, surface, surfaceDeep, mutedText, star, hairline. `BrandGradients` holds three (`primary` violet to blue, `flash` blue to magenta, `campaign` deep violet; `:24-48`). Both are compile-time constants.

### 5.3 How the app chrome theme is chosen today

```mermaid
flowchart LR
  PREF["SharedPreferences key 'theme' (dark bool)<br/>theme_controller.dart:26-29; app_constants.dart:321"] --> RT
  CFG["legacy GET /config primary_color, secondary_color<br/>config_model.dart:384-385"] --> SC["SplashController.initConfig :152-157<br/>ColorHelper.hexCodeToColor (#RRGGBB only)"]
  SC --> STC["ThemeController.setThemeColor :34-39"]
  STC -.-> RT["_resolveTheme main.dart:271-279"]
  RT --> LD["light() / dark(): primaryColor and secondaryColor never read<br/>light_theme.dart:7; dark_theme.dart:10"]
  BC["const BrandColors"] --> LD
  LD --> TP["ThemeProvider(initTheme) created ONCE<br/>main.dart:252-279, 334-337"] --> MA["MaterialApp.router(theme) with no darkTheme / themeMode :340-361"]
  MA --> AMB["Theme.of(context): 463 primaryColor, 131 colorScheme, 18 Theme.of(Get.context!) call sites"]
  AMB --> TS["ThemeStyle fallback"]
  PAY["payload tokens"] --> TS
  BR["MerchantRuntimeConfig.branding: no theme consumer"] -. "PROPOSED" .-> STC
```

| Step | Fact |
|---|---|
| Light or dark | `ThemeController.darkTheme` from the persisted bool, default false; `_resolveTheme` picks `dark()` or `light()` once into `_initialTheme` (`main.dart:262-279`). Before config arrives on a deep-link cold start, the splash branch re-resolves on every `ThemeController` notification (`:316-331`). |
| Toggle | `ThemeSwitcher` calls `toggleThemeSilent()` (persist, no notify) then `switcher.changeTheme(light(...)/dark(...))` (`menu_screen.dart:202-232`; `profile_info_section_widget.dart:72-80`; `ThemeSwitchingArea` at `dashboard_screen.dart:138`). The notifying `toggleTheme()` has no caller. |
| Colour slots | `light()` hard-codes `BrandColors` into `primaryColor`, `colorScheme.primary/secondary/surface/...` (`light_theme.dart:9-43`); `dark()` uses module-level `_primaryColor`/`_secondaryColor` (`dark_theme.dart:6-8,12,27-28`). Semantic slots follow the 6Valley convention: tertiary = warning, `onTertiaryContainer` = success, `error` = danger, `outline` = info. |
| Fonts | `fontFamily: 'IBM_Plex_Sans_Arabic'` in both themes (`light_theme.dart:8`; `dark_theme.dart:11`); 34 literal `fontFamily:` sites in `lib/`. |
| Net effect | Backend colours cannot reach the UI; a merchant palette would have to enter through the same slots. |

## 6. Test coverage map

Recorded baseline: all green at `2b8bc09` (134 tests, 15 files); the two inherited render-matrix overflows were fixed in `2ac8759` (OPEN-ISSUES C-005, DECISIONS D-014). Counts below are `test(`/`testWidgets(` source occurrences (loops in the render matrix generate more runtime cases), VERIFIED by grep at `28340be` and re-checked at `edead79`; the rows for `dynamic_theme_render_matrix_test.dart` and `legacy_endpoint_catalogue_test.dart` were re-measured at `4bd3b48` (a stat-tile test arrived in `421c13d`; the catalogue test grew with API-1). The test directory has since gained many files outside this scope (for example `remember_me_credentials_test.dart`).

| Test file | Cases | Protects |
|---|---|---|
| `dynamic_theme_schema_test.dart` | 22 | parser totality (full, empty, wrong types, missing uuid); revision decision (newer, same, rollback, zero); `variant` lifted from `style`/`layout`; server `view_all` beats local guess; `ThemeAction`; `guest_id` completion of cached hints; experiment tag; **declared capabilities equal registered renderers**; `X-UI-*` headers; card frames |
| `dynamic_theme_controller_test.dart` | 19 | no theme means no page download; unpublished purges disk; cache renders offline; newer revision downloads once; unchanged downloads nothing; failed download and 304 keep the page; header rides home and never costs it; force skips the version check; `loadPage` once, failed, retry; republish drops pages; language epoch race; language switch during a sync is deferred |
| `dynamic_theme_registry_test.dart` | 3 | unknown, declining and throwing sections cost one section; unknown types recorded once |
| `dynamic_theme_render_matrix_test.dart` | 11 | every app-safe type x builder style at 390x844 RTL (LTR for chrome) renders with no exception; shell spacing clamp; view-all rules; asserts `BrandColors.primary` for the view-all link (`:603`), which must become theme-relative when branding is injected |
| `section_variant_coverage_test.dart` | 16 | each builder style maps to its own layout enum; unset style equals the default; unknown style falls back instead of drawing nothing. Compares enum values only, so styles that share a widget still pass |
| `theme_action_resolver_test.dart` | 5 | `isNavigable` for `page`, unknown types with and without url, none |
| `banner_model_test.dart` | 9 | banner phone image, `ThemeAction` on banners, `ThemeCard.bannerId` |
| `deep_link_resolver_test.dart` | 7 | shop answer parsing and offline local reading of incoming links |
| `legacy_endpoint_catalogue_test.dart` | 9 | the endpoint catalogue (`LegacyEndpoints`, API-1) stays pinned by two goldens (path set; name to path), `AppConstants` holds only forwarders, the typed registry is complete; this includes the three theme paths |
| `localization_keys_test.dart` | 1 | every `getTranslated` key (including the engine's) exists in `en.json` and `ar.json` |
| `core/config/merchant_runtime_config_test.dart` | partial | `BrandingTokens` parse and invalid-colour warning (`:55,85-94`); no theme code consumes it |
| `core/config/feature_capabilities_test.dart` | partial | `AppFeature.dynamicTheme` exists and defaults to enabled; nothing outside `lib/core/config` reads it |

Not covered (VERIFIED by absence): the repository (304, 404, non-map, cache write and read), `DioClient` caching, `ThemeActionResolver.go`, `DynamicHomeSections` impressions, `ExperiencePageScreen`, `flash_deal`/`featured_deal`/`clearance_sale`/`vendor_showcase` rendering, `lib/theme/*` (no test), and a real `/theme/home` fixture (payloads are hand-written inline maps).

## 7. Merchant branding injection points — **IMPLEMENTED in Session 4 (P3-2, D-031)**

The table in 7.1 was the plan; this is what the code does now.

`MerchantPalette` (`lib/core/config/merchant_palette.dart`) derives one merchant's whole chrome palette from `BrandingTokens`: primary (as configured), secondary (configured or hue-shifted), accent, body/secondary/muted text, two light surfaces, three night surfaces, the hairline, the label colours for filled surfaces, and the three gradients. It is a pure function, so a manifest gives the same colours in every build, and a grey brand stays grey instead of being given an invented hue. Readability is solved inside the derivation (7:1 for body text, 4.5:1 for secondary, hint and label text, 3:1 along the primary gradient), so no caller has to check contrast and a near-white or near-black brand colour still yields a usable app.

- **Installation:** `di.init()` resolves the document and calls `BrandColors.apply(MerchantPalette.fromBranding(config.branding))` (`lib/di_container.dart`). A build with no document keeps `MerchantPalette.template`, the template's own launch colour — never a former merchant's palette (D-023).
- **BR-3 / BR-6 / BR-7 are closed:** `BrandColors` and `BrandGradients` are views over the palette, so the ~110 call sites outside `lib/theme` follow the merchant without a `ThemeExtension` migration; `light()` and `dark()` build from the palette and **honour** their `primaryColor`/`secondaryColor` arguments, which they accepted and ignored before, so a colour pair published by the shop configuration reaches the UI (`themePalette`).
- **BR-5 is closed** by the launch palette of Session 3 (`LaunchColors`/`LaunchPalette`): the surfaces that draw before any network read the build define only.
- **BR-4 and BR-12 are closed (the theme mode):** the preference is a `ThemeMode`, not a bool, so `branding.theme_mode` finally has three meanings. `MaterialApp.router` is given `darkTheme:` and `themeMode:` (`lib/main.dart`), and `ThemeController` (`lib/theme/controllers/theme_controller.dart`) owns the state:
  - **Who decides:** the shopper's stored choice wins; with nothing stored the merchant's `branding.theme_mode` decides (`ThemeController.modeFromBranding`, installed in `di.init()`); with no merchant document the app starts light, exactly as before. `BrandingTokens.themeModeConfigured` is what separates "the merchant asked for `system`" from "the field is absent", so an older document cannot change a build's starting look.
  - **`system` follows the device:** the widget layer reports `MediaQuery.platformBrightnessOf(context)` to `syncPlatformBrightness` in `didChangeDependencies`, because the controller cannot see the platform itself. That is what lets the ~40 widgets that read the `darkTheme` flag directly answer correctly under `system` without being rewritten.
  - **`materialThemeMode`, not `themeMode`, goes to `MaterialApp`:** `system` passes through so Flutter switches on its own, while an explicit choice resolves to `ThemeMode.light` — the chosen `ThemeData` is already in the `theme` slot, which `animated_theme_switcher`'s `ThemeProvider` owns so the ripple animation keeps working. Handing `ThemeMode.dark` there as well would apply the dark palette twice.
  - **Migration, once:** the legacy bool (`AppConstants.theme`) is read when the new string key (`AppConstants.themeModePreference`) is absent, so a shopper who had chosen dark keeps dark; the choice is then written in the new form and the bool is kept in step for the code that still reads it.
- **BR-11 is closed (typography):** a font is an **asset**, so `branding.font_family` *selects* among the families the app carries and cannot introduce one. `MerchantTypography` (`lib/core/config/merchant_typography.dart`) installs the selection at startup, `light()` and `dark()` read `MerchantTypography.family` instead of naming a family, a family outside `bundledFamilies` keeps the template's and is reported as `branding_font_unsupported` by `MerchantRuntimeConfig.validate()`, and the generator **refuses** such a manifest (`runtime_font_unsupported`) rather than exporting a build that would silently fall back to the platform font. Shipping a merchant's own font file stays build-time work (a new asset plus a `pubspec.yaml` entry), not a runtime token.
- **BR-9 is closed (the logo):** `MerchantLogo` (`lib/common/basewidget/merchant_logo.dart`) draws **this merchant's** logo at the six call sites that drew the bundled `Images.logoWithNameImage` (`CustomAppBar`, `ClearanceCustomAppBar`, the forget-password, OTP-login and reset-password screens, and the social-only login).
  - **Precedence:** the merchant's `dark_logo_url` when the ambient `Theme.of(context).brightness` is dark **and** it published one, otherwise its `logo_url`. A merchant with a single logo therefore keeps it at night instead of losing its logo.
  - **Validation happens once:** a logo URL must be an absolute `https` URL with a host or it does not exist — the same rule `MerchantPresentation.socialLinks` applies, now shared as `MerchantPresentation.publishedUrl` and resolved in `MerchantPresentation.logoFor(Brightness)`, so the two consumers cannot drift and the widget is a thin drawer over a `Uri?`.
  - **Fallback:** the bundled lockup whenever there is no usable URL, no merchant document at all (a development or template build looks exactly as before), or the fetch fails (`errorWidget`) — never a broken-image box, never a hole. The same asset is the loading placeholder at the caller's own height/width/fit, so no state of the logo reflows the screen. The mechanism is `CachedNetworkImage`, the one the app already uses for remote images; no dependency was added.
  - **Dark mode is not "on a coloured surface":** a knocked-out white lockup is an asset choice, not the merchant's night logo, so a call site that paints onto a filled brand bar passes its own `fallbackAsset`. None does today — `Images.logoWithNameImageWhite` has zero uses in the app and the bundled file is a byte-identical copy of the coloured one — so the default keeps today's look.
- **State colours are not branding:** success, danger, warning, info, shadows and the rating amber live in `lib/theme/functional_colors.dart` and are the same for every merchant. A test (`test/theme/theme_literals_test.dart`) fails on any colour literal in `lib/theme` outside that file.
- **Still open:** BR-10 (a logo in the published payload's `tokens.branding`: the merchant document is the only logo source today), BR-13 (gating `hasPublishedTheme` on `AppFeature.dynamicTheme`), and BR-8's open question of who wins when a payload token and the merchant branding disagree. The legacy `ConfigModel.companyLogo`/`companyCoverImage` keys (swapped, zero consumers) are untouched and still part of BR-10.

Proof: `test/core/config/merchant_palette_test.dart` (19), `test/theme/merchant_theme_test.dart` (19), `test/theme/merchant_theme_widget_test.dart` (4 widget tests that render the same page in two merchants' colours), `test/generator/merchant_runtime_consumption_test.dart` (7, manifest → generator → document → palette), `test/common/merchant_logo_test.dart` (24, the logo's precedence by brightness, the URLs that are ignored, every fallback state and that one merchant's logo never survives into the next), `test/theme/theme_mode_test.dart` (19, the three modes, who decides, what `MaterialApp` is handed, persistence and five migration cases) and `test/theme/merchant_typography_test.dart` (8, the bundled set equals `pubspec.yaml`, the selection reaches both themes, an unknown family falls back and is reported, and no theme names a family any more).

### 7.1 The original plan (kept for the trail)

`BrandingTokens` (IMPLEMENTED, `merchant_runtime_config.dart:370-429`) carries `primary_color`, `secondary_color`, `logo_url`, `dark_logo_url`, `theme_mode` (`system`, `light`, `dark`); parsing accepts `#RGB/#RRGGBB/#AARRGGBB` (`:419-428`). `di.init()` resolves the merchant configuration once at startup and registers `MerchantConfigResolution` and `MerchantRuntimeConfig` (`di_container.dart:210-213`, via `resolveMerchantConfig` in `lib/core/config/merchant_config_bootstrap.dart`, which calls `MerchantConfigResolver.resolve()`, `merchant_config_source.dart:104`; backlog CFG-2, done). With no `MERCHANT_CONFIG_ASSET` the result is the **build fallback** with empty branding (`merchant_runtime_config.dart:45-54`). Outside `lib/core/config` and `di_container.dart`, the only file that touches `MerchantRuntimeConfig` is the CFG-3 adapter `mergeLegacyShopConfig` (`lib/features/splash/domain/services/legacy_config_adapter.dart`), a pure function that can fill colour gaps from the legacy `/config` but that no application code calls yet (only `test/features/splash/legacy_config_adapter_test.dart` does); no theme, screen or controller consumes the registered config or its `branding`. No `BRAND_*` build define exists (`app_build_config.dart`). Precedence to mirror `CapabilitySource`: merchant config, then legacy `/config` colours, then build default.

| # | Token | Injection point (today, VERIFIED) | Required change (PROPOSED) | Mechanism |
|---|---|---|---|---|
| BR-1 | all branding | no theme consumer; the resolver already runs at startup (CFG-2) and the CFG-3 adapter exists (not called by app code yet), but nothing hands `branding` to `ThemeController` | hand the registered `MerchantRuntimeConfig.branding` (or the adapter's merge result) to `ThemeController` (backlog CFG-4, CAP-1 for wiring) | runtime |
| BR-2 | primary, secondary colour | `ThemeController.setThemeColor` (`theme_controller.dart:34-39`), fed only by `splash_controller.dart:152-157` through `ColorHelper.hexCodeToColor` (`color_helper.dart:4-8`, `#RRGGBB` only) | add a branding entry point with the precedence above; parse with `BrandingTokens.parseHexColor` | runtime |
| BR-3 | primary, secondary colour | `light()` ignores parameters (`light_theme.dart:7-43`); `dark()` uses constants (`dark_theme.dart:6-8,12,27-28`) | read the parameters into `primaryColor`, `colorScheme.primary/secondary`; keep every other slot's meaning | build default + runtime |
| BR-4 | colours, theme mode | `_initialTheme` memoised, `ThemeProvider` built once, `MaterialApp.router` without `darkTheme`/`themeMode` (`main.dart:262-279,334-361`) | rebuild when branding changes; pass `theme`, `darkTheme`, `themeMode`; migrate the persisted bool `theme` to a tri-state so `system` has a meaning | runtime |
| BR-5 | colours before config | splash branch uses `_resolveTheme` on notify (`main.dart:316-331`); `LaunchTransitionWidget` and `splash_screen.dart:365,395` hold `#1A0940` literals (`launch_transition_widget.dart:73-80`) | these run before any network: build-time defines only (theme_system.md section 8, items 10-15) | build-time |
| BR-6 | colours | 106 `BrandColors`/`BrandGradients` uses in 22 files outside `lib/theme` bypass `ThemeData` (19 inside the engine, section 5.1; the biggest are `product_widget.dart` x20, `brand_and_category_product_screen.dart` x12, `shop_info_widget.dart` x11) | introduce a `ThemeExtension` registered in `ThemeData.extensions`; migrate file by file starting with `product_widget.dart`, `dashboard_screen.dart`, `theme_shop_header.dart`, `theme_view_all.dart`, `taxonomy_section_renderer.dart` | runtime |
| BR-7 | gradients | three `const` gradients built from `primary`, `blue`, `magenta` (`custom_theme_colors.dart:24-48`) | derive from BR-3/BR-6 values; collapse the duplicate launch gradient | runtime |
| BR-8 | section colours | `ThemeStyle` already falls back to `ThemeData` (`theme_style.dart:40-62`) | no change needed once BR-3 lands; decide whether payload `tokens.colors` or config branding is authoritative when both exist (OPEN) | runtime |
| BR-9 | logo, dark logo | no consumer of `logo_url`/`dark_logo_url`; app uses bundled `Images.logoWithNameImage` (`images.dart:10`, 6 call sites); legacy `ConfigModel.companyLogo`/`companyCoverImage` have swapped JSON keys and zero consumers (`config_model.dart:199-204`) | one brand-logo widget: network image by brightness with bundled fallback; fix or drop the legacy keys | runtime + build fallback |
| BR-10 | `tokens.branding` in the payload | parsed (`theme_schema.dart:356`), no getter (`theme_style.dart:91`) | either add a logo getter or document config as the only source | runtime |
| BR-11 | fonts | `BrandingTokens` has no font field; `pubspec.yaml:157-189` declares three bundled families; `fontFamily` literals in both themes and in `custom_themes.dart`; `tokens.typography` unread | fonts are bundle assets, so a runtime token can only select among bundled families; per-merchant font files are build-time. Record the choice before adding a field | build-time (+ selector) |
| BR-12 | theme mode | `BrandingTokens.themeMode` default `system`; unused | see BR-4 | runtime |
| BR-13 | feature gate | `AppFeature.dynamicTheme` exists (`feature_capabilities.dart:61`), unread | gate `hasPublishedTheme` on it (backlog CAP-1); default enabled | runtime |

## 8. Store Syria today versus what the app endpoints expect

Snapshot `1eebc721`, read-only; greps repeated for this document: `routes/api.php` has no theme route, and `theme_updates_user_app`/`theme_version_changed` appear nowhere in `app routes packages config database` (VERIFIED). Statuses are the [API-CONTRACT-MATRIX](../integration/API-CONTRACT-MATRIX.md) vocabulary; gap ids from [BACKEND-GAP-REGISTER](../integration/BACKEND-GAP-REGISTER.md). Detail: [reader_platform_theme_settings](../integration/evidence/reader_platform_theme_settings.md).

| App expects | Store Syria offers | Status |
|---|---|---|
| `GET /api/v1/theme/version` with revision and checksum | nothing. No revision or publish concept: `app_settings` has timestamps only; the only publish flag is `store_theme_customize.is_publish` for the palette | **MISSING** (matrix config r4, GAP-143) |
| `GET /api/v1/theme/home` (schema v1, `X-UI-*`, ETag, 404 for removed page) | nearest data: `POST {slug}/landingpage` returns `data.them_json`, six fixed legacy slots (`homepage-banner`, `-products`, `-discount`, `-testimonial`, `-category`, `-newsletter`), plus `loyality_section` and `reviews`, from `app_settings.theme_json_api` or `themes/{theme}/theme_json/homepage.json` (`ApiController.php:4881-4923`); `POST {slug}/product_banner`. Token required (`routes/api.php:56-57`, `custom.auth`). No sections, cards, blocks, actions, sources | **MISSING** (matrix config r5, GAP-143) |
| `GET /api/v1/theme/sections` | nothing; the app has no call site | UNKNOWN (r6) |
| `tokens.colors` (primary, accent, surface, text, muted_text, border) | `store_theme_customize.class_json`: ten CSS variables `--primary-color`, `--primary-dark`, `--primary-light`, `--accent-color`, `--accent-dark`, `--accent-light`, `--bg-light`, `--border-color`, `--black`, `--white` (`ThemeCustomizerController.php:86`), applied only to the web layout (`style.blade.php`), add-on and plan gated; the module's `routes/api.php` is the Laravel stub. Not served to any API | **MISSING** on the API (data exists); legacy `/config` colours: matrix config r1 **PARTIAL** |
| `tokens.layout.border_radius`, `tokens.typography` | no storage; fonts are hard-coded per web theme (`themes/greentic/views/front_end/layouts/app.blade.php:13-14`, Google Fonts link) | **MISSING** |
| `tokens.branding` (logo) | `theme_customizes.header_logo`/`header_favicon` and the per-store PWA manifest file (name, theme_color, background_color, icons); a second logo system `settings.theme_logo`; none on the API | **MISSING** on the API |
| `cards[]` with `banner_id` | single hero from `them_json['homepage-banner']`; no Banner entity | **PARTIAL** (matrix catalogue r39 `getBannerList`); cards MISSING |
| `source.endpoint` rails (`/api/v1/products/featured` and similar) | catalogue is `POST {slug}/...` with different shapes; the matrix counts 0 `EXISTS_COMPATIBLE` rows | MISSING or PARTIAL per catalogue rows |
| Beacon publisher, deep-link resolver, analytics intake | none | **MISSING** (API-CONTRACT-MATRIX config rows r4 beacon, r8 deep link, r9 and r10 the two `analytics/events` callers; the evidence file numbers those r9a/r9b; GAP-008, GAP-145, GAP-146) |
| Pre-auth access | every config-shaped route except `base_url` needs a customer token, and no customer login route exists at this commit | blocker for any public theme endpoint (GAP-001) |

Writer-side risks to close before Store Syria authors payloads (VERIFIED): the `theme_customizes` writer has its permission check commented out (`ThemeCustomizeController.php:72-76,135-140`, GAP-144); an absolute `source.endpoint` would be requested through the app's authenticated Dio with the bearer attached (INFERRED from Dio URL resolution; `SectionSource.isApi` checks only that a string exists, `theme_schema.dart:88`); `custom_html` renders merchant HTML.

### PROPOSED mapping (needs the Store Syria owner; DEFERRED as SS-8)

| `ThemeTokens` key | Candidate Store Syria source | Confidence |
|---|---|---|
| `colors.primary` | `--primary-color` | INFERRED (name affinity) |
| `colors.accent` | `--accent-color` | INFERRED |
| `colors.surface` | `--bg-light` | INFERRED, weak |
| `colors.border` | `--border-color` | INFERRED |
| `colors.text` | `--black` | INFERRED, weak |
| `colors.muted_text`, `layout.border_radius`, `typography` | none | no source; keep app fallbacks |

Authoring surface (legacy `app_settings` versus `theme_customizes`) is an open owner decision (GAP-143). Per `.claude/rules/backend-integration.md`, a Store Syria adapter is a separate implementation of `DynamicThemeRepositoryInterface` selected by configuration, and no Store Syria endpoint is hard-coded until the matrix marks it `EXISTS_COMPATIBLE` and a contract test exists (DEFERRED, backlog SS-8).

## 9. Corrections to the evidence, and defects found

| # | Evidence says | Verified fact | Label |
|---|---|---|---|
| C1 | theme_system.md: "131 direct `BrandColors`/`BrandGradients` references in 25 files [that] bypass `ThemeData` entirely" | 131 occurrences in 25 files is right, but 25 of them are not bypasses: 6 in the definitions file `custom_theme_colors.dart`, 14 in `light_theme.dart`, 5 in `dark_theme.dart` (the `ThemeData` itself). Widgets that bypass `ThemeData`: **106 uses in 22 files**, 19 of them in 7 engine files | VERIFIED (`grep -o`) |
| C2 | theme_system.md: `ThemeStyle.of(context)` "34 (12 files)" | 33 call sites in 8 files, all under `lib/features/dynamic_theme` | VERIFIED |
| C3 | matrix_config evidence body (row 4): "40 section types" | 34 (`capability_registry.dart:40-86`); its own skeptic note S1 and the gap register already say 34 | VERIFIED |
| C4 | matrix_config evidence (row 5): `clearance`, `featured_deal`, `all_categories`, `all_brands`, `all_vendors` as action types | they are `collection` values (`theme_action_resolver.dart:179-195`); resolver lines are now `:44-199`, not `:48-191` | VERIFIED |
| C5 | matrix_config evidence (row 4 risk): version check cached "5 minutes" | the 5-minute TTL is the SharedPreferences layer only; the in-memory layer never expires (section 2.5). Found independently as D1 in the uncommitted `dynamic_theme.md` feature dossier; confirmed here by reading `dio_client.dart` | VERIFIED (code) / INFERRED (effect) |
| C6 | theme_system.md and `app_constants.dart:314-316`: beacon "subscribed at startup, before login" | subscription happens only after a successful legacy `GET /config` (`splash_controller.dart:124-148`) | VERIFIED |
| C7 | theme_system.md: `BrandingTokens` parsing is tested | tested only for one valid colour and one invalid colour with a bad `theme_mode` (`merchant_runtime_config_test.dart:55,85-94`); no test for logo fields | VERIFIED |

Confirmed unchanged: `light()`/`dark()` ignore parameters; `ThemeProvider` built once; no `darkTheme`/`themeMode`; `tokens.branding` unread; 463/131/18 `Theme.of` counts; Store Syria has no theme route, no publisher, and the `landingpage` shape.

Defects to track (none recorded in [OPEN-ISSUES](../project/OPEN-ISSUES.md) at `28340be`):

| ID | Defect | Label |
|---|---|---|
| TH-1 | Version check served from a never-expiring map: resume and beacon cannot detect a republish in a live process (section 2.5) | VERIFIED (code) · INFERRED (effect) |
| TH-2 | Product and taxonomy rails ask for data only when no answer is held (`product_section_renderer.dart:112`, `taxonomy_section_renderer.dart:143`) but the controller stores failures (`controller:323`), so one failed request blanks the rail until refresh; tabs and coupons do retry (`utility_section_renderer.dart:148-153,764-770`) | VERIFIED |
| TH-3 | `launchUrl` accepts any scheme from backend data (`theme_action_resolver.dart:212-224`); `search.query` and `campaign` are ignored | VERIFIED · SECURITY_SENSITIVE |
| TH-4 | Branding cannot take effect (section 5.3, 7) | VERIFIED |
| TH-5 | Background beacon handler assumes `message.notification` in debug builds (`notification_helper.dart:445-449`) | INFERRED |

## 10. Next increments (PROPOSED when written; items 2 and 3 are DONE — see section 7)

> Items 2 and 3 landed in Sessions 4-5 (BR-3/BR-4 and the brand-logo widget, BR-9). The list below is kept as written, because the remaining items still read true.

1. Test `DioClient` with a fake adapter, then take `/api/v1/theme/version` out of the cacheable list or bypass the memory layer for it (TH-1). Record in OPEN-ISSUES and the backlog.
2. Make `light()`/`dark()` honour their parameters with a unit test (`light(primaryColor: X).primaryColor == X`), then rebuild the theme on `ThemeController` change and add `darkTheme`/`themeMode` (BR-3, BR-4).
3. Add a branding entry point on `ThemeController` that reads the config resolved at startup (CFG-2, done), merged with the legacy shop colours through the CFG-3 adapter (written and tested, but still to be called), with the precedence in section 7.
4. Introduce the `ThemeExtension` and migrate `BrandColors` uses file by file (BR-6); make the matrix assertion at `dynamic_theme_render_matrix_test.dart:603` theme-relative in the same commit.
5. Add repository tests (304, 404, non-map, cache) and `go()` seam tests; add a scheme allow-list that keeps `tel:` (TH-3).
6. Gate `hasPublishedTheme` on `AppFeature.dynamicTheme` (CAP-1).
7. After the owner picks an authoring surface (GAP-143): Store Syria theme adapter with schema-parity tests against `test/dynamic_theme_*` fixtures (SS-8, DEFERRED).

Related: [CONFIGURATION-CONTRACT](CONFIGURATION-CONTRACT.md) · [WHITE-LABEL-ARCHITECTURE](WHITE-LABEL-ARCHITECTURE.md) · [FEATURE-CAPABILITIES](FEATURE-CAPABILITIES.md) · [IMPLEMENTATION-BACKLOG](../project/IMPLEMENTATION-BACKLOG.md) · [DECISIONS](../project/DECISIONS.md).
