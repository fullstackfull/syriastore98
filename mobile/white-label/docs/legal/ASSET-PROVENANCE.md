# Bundled assets: provenance and licence status

Owner decision D-021: prefer free, commercially redistributable components; **free-to-download is not free-to-redistribute**, and nothing here assumes a licence. This register covers what ships outside pub packages (packages are in the generated `THIRD-PARTY-LICENSES.md`). Evidence was gathered on 2026-10-21 from the files themselves (font `name` tables, ID3 and PNG/XMP metadata, Lottie `meta`), from the repository, and, where noted, from public pages. Items marked **UNKNOWN** are not cleared: nothing is claimed for them and nothing is deleted without the owner's decision.

Status words: **CLEARED** (licence established and its conditions met) · **REPLACED** (the unproven item is gone from the build) · **UNKNOWN** (provenance not established; owner action) · **OWNER** (needs the owner's decision).

## The four buckets (Session 7, 2026-10-28; sizes re-derived in Session 9)

The tables below are the evidence; this is the summary an owner needs to act. Nothing moved between buckets except the PDF native notices, which moved from *blocked* to *partly cleared* in Session 7.

**Session 13 (D-044).** Retiring the Health Tools module removed **61 files and 13,147,390 bytes** from this register: the 56 health WebP illustrations, the pregnancy image manifest, the three authored clinical prose files (pregnancy EN/AR, first aid) and the first-party ambient loop. The tree now holds **312 tracked asset files, 6,960,052 bytes**, of which 16 are OFL fonts and 15 are this project's own, leaving **281 files that one document would have to cover** (was 341). Every row below marked *REMOVED (D-044)* is kept as history, not as a pending question: those files are gone from the tree and from every merchant export. The two clinical-content exposures the register carried — unsourced medical illustrations and first-aid prose with a correctness duty as well as a licence one — are closed by removal, not by an answer.

**Session 9 re-derivation.** The generated inventory was 20 files short until this session (`git ls-files` C-quotes Arabic and spaced names), so the bucket sizes below are restated from the corrected totals: **373 tracked files under `assets/`, 20,107,442 bytes**. Of those, **16** are the two OFL font families and **16** are this project's own work, which leaves **341 files inside `assets/` that one document would have to cover** — about three quarters of them the inherited images, SVGs and language catalogues. The generated launcher, notification and splash art under `android/` and `ios/` is outside that count and is first-party (bucket 1).

| Bucket | What is in it | Size | What closes it |
|---|---|---|---|
| **1. Verified — nothing to do** | the two bundled font families (OFL text and copyright lines travel with the app), every piece of template art this project drew (`tool/generate_template_assets.py`: in-app logos, Android launcher bitmaps and the adaptive pair, notification icons, splash drawables, the iOS `AppIcon`/`LaunchImage` sets, launch marks, three onboarding illustrations), the onboarding and seller copy this project wrote, and — for the components that could be identified — the notices of the native PDF stack | 31 files inside `assets/` (16 OFL fonts + 15 first-party) plus the generated native art under `android/` and `ios/`, and 4 licence texts | — |
| **2. Owner documentation required** | **the inherited marketplace template's licence**: 201 inherited images, 59–60 SVGs and 5 language catalogues (~266 files, nearly all of the uncleared surface); 15 Lottie animations; the inherited notification chime; the fifteen payment and social marks (a **trademark** question per brand, which no licence settles). The 56 health illustrations, the pregnancy image manifest and the ~135 KB of authored clinical prose left this bucket with D-044 | **281 files** inside `assets/` (312 tracked − 16 OFL fonts − 15 first-party); was 341 + 3 prose files before D-044 | one document — the template's extended/developer licence with the order record — plus a per-brand verdict table for the marks |
| **3. Safely replaceable if the answer is no** | the notification chime (a generated chime is trivial), the unreferenced Lottie files (`page3.json`), the onboarding art (already replaced once this way) and the unreferenced Ubuntu font files (delete) | ≈ 19 files (a subset of bucket 2, not additional to it; the 56 health illustrations that made up most of the old ≈ 75 are gone) | a decision, then the same generator approach already used in work package C |
| **4. Blocked — not an owner decision, a provenance limit** | the **complete** notice set for the prebuilt PDFium in `PdfiumAndroid:1.9.8`: the objects are stripped and the revision is undocumented, so no one but the fork's author (or a rebuild from known sources) can certify the component list. The identified components' notices now ship (section below). Separately, Syncfusion's terms for white-label redistribution remain a commercial question (OI-009, OI-038) | 8 prebuilt objects in 1 artifact; 9 pub packages | leaving the third-party binary entirely (the measured platform-renderer option in `PDF-VIEWER-REPLACEMENT.md`), or paying the fork's author / rebuilding; for Syncfusion, a licence purchase decision or the switch |

**Do not commission replacement artwork before bucket 2's one document exists.** If the answer is no, bucket 3 is the plan and the work is known; if the answer is yes, three quarters of the open surface closes with no work at all.

## Fonts (LIC-4)

| Asset | Status | Evidence | Conditions / action |
|---|---|---|---|
| `IBM_Plex_Sans_Arabic` (7 files; 4 declared) | **CLEARED** | SIL OFL 1.1 named inside every file (`name` IDs 13 and 14); upstream `OFL.txt` read | the notice and licence text travel with the app (More > Open-source licenses, `assets/licenses/ibm-plex-sans-arabic-OFL.txt`); Reserved Font Name "Plex": do not subset or modify without renaming. The bundled bytes differ from the current Google Fonts copies although the versions match, so their download origin is unproven (the licence is established by the embedded OFL markers) |
| `Tajawal` (5 files) | **CLEARED** | OFL 1.1 by licence URL in every file (no licence text inside); upstream `OFL.txt` read | notice and text in the in-app page (`assets/licenses/tajawal-OFL.txt`); same origin remark as above |
| `SF-Pro-Rounded-Regular` (Apple) | **REPLACED** | the file's own licence says "You may not embed the Apple Font in any software programs or other products" | removed from `pubspec.yaml` and the tree (still in git history; the repository is public, see OI-033). Its two call sites (bottom-navigation label, connectivity banner) now use `IBM_Plex_Sans_Arabic` with `height: 1.2` to keep the old line height. Visible change: the labels are no longer Apple's rounded latin face, and Arabic labels now render in Plex instead of a system fallback (SF had no Arabic glyphs) |
| `Ubuntu-{Light,Regular,Medium,Bold}.ttf` (not declared, not shipped) | **OWNER** | "Licensed under the Ubuntu Font Licence 1.0" in the files; no licence text in the repo | unreferenced; candidates for removal (zero-reference evidence exists; no decision taken) |
| `IBMPlexSansArabic-Regular/ExtraLight/Thin` (not declared) | n/a | same family | note: weight 400 is currently bound to the **Light** file, so every `FontWeight.w400` renders Light. Pre-existing; changing it restyles all body text and is a separate decision |
| Undeclared family `RHZak` (was used in 7 health-screen places) | **RESOLVED (D-044)** | no font file or declaration was ever found | the places that named it are gone; no source file references the family now |

Guard: `test/licensing_guard_test.dart` fails if another family is declared, if `SF-Pro` returns, or if a bundled font file lacks an OFL marker.

## Audio (LIC-5)

| Asset | Status | Evidence | Action |
|---|---|---|---|
| `assets/music/calm-ocean-waves(chosic.com).mp3` | **REPLACED** | provenance could not be proven: the name points at an aggregator whose licences are per track; the only identification (a "CC0" label on a track of the same title) came from search-result summaries, the page itself could not be read, the file could not be byte-compared and the real creator is not named; same-title tracks elsewhere carry non-commercial terms | removed from the tree and the bundle. It remains in git history (public repository): scrubbing history is destructive and is an owner decision |
| `assets/music/ocean-waves-loop.wav` | **REMOVED (D-044)**, was CLEARED (first-party) | generated by `tool/generate_ocean_loop.py` from shaped random noise; deterministic (same bytes every run); 60 s, 22.05 kHz mono PCM, seamless loop; level matched to the old track (about -39 LUFS integrated, peak -22 dBFS) | was released by the project under CC0 1.0 with a notice in the in-app page. Its only player was the retired health module, so the file, its generator (`tool/generate_ocean_loop.py`), the in-app notice and `assets/music/` are gone. The template ships no audio at all; `test/licensing_guard_test.dart` pins that |
| `android/app/src/main/res/raw/notification.mp3` | **UNKNOWN** | 2.17 s, tag shows a 2012-era encoder, played on the notification channel the inherited marketplace template created: most likely inherited from that template | owner: confirm the template's terms or provide a replacement chime. Not changed |

The screen that played it (Mental Health) was retired with the module (D-044).

## Animations and images

| Asset group | Status | Evidence | Action |
|---|---|---|---|
| `assets/lottie` (15 files) | **UNKNOWN** | 12 carry a LottieFiles tool signature (10 distinct files; `bg-1/2/3` are identical); no author or licence field in any; 6 are referenced by a literal path | owner: confirm each animation's source and terms. Untouched by D-023 except the next row |
| `nairgoword.json` (unreferenced Lottie) | **REPLACED** | a converted video (158 embedded JPEG frames) whose frames read "NAIR GO", a third-party brand intro; no reference in `lib/`, `test/`, `tool/`, the manifests or any config (fixed-string search, D-023 work package C) | removed from the tree and the bundle; it remains in the repository history. To be recorded as `OBSOLETE_WITH_EVIDENCE` in `docs/project/DECISIONS.md` |
| `page3.json` (unreferenced Lottie) | **UNKNOWN / OWNER** | not vector art: converted video and stock-style frames; not a brand intro | kept; lowest-value media, a candidate for `OBSOLETE_WITH_EVIDENCE` once a decision is recorded |
| `assets/onboarding/*`, `assets/images/icon_luncher.png` | **REPLACED** | four JPEGs saved as `.png` with C2PA credentials: created by generative AI, terms not recorded; the launcher icon master was one of them | removed (no reference anywhere); the launcher icons are now generated first-party art (next table) |
| `images/onboarding_image_*.png` | **REPLACED** | Canva exports of unknown tier, with the former merchant's vertical baked in | the same file names now hold the neutral generated illustrations |
| The former merchant's logos, launcher and notification icons, splash and launch art, iOS app-icon and launch-image sets (including 34 unreferenced icons of the marketplace template vendor), brand lockups and launch-mark colour variants, and the template vendor's logo vector | **REPLACED** | artwork of third parties with no recorded terms | every referenced file keeps its name and holds neutral generated art; every unreferenced one is removed; `test/native/legacy_art_hashes.txt` keeps their SHA-256 digests (no names, no content) so none can return under another name. They remain in the repository history (public repository, owner decision) |
| Health illustrations (`assets/images/health/**`, 56 WebP) and `pregnancy_data/manifest.json` | **REMOVED (D-044)**, was UNKNOWN | no embedded metadata; the manifest looks like an image-search download list (queries, no sources) | no longer in the tree: nothing to supply. Kept here as the record of what was shipped up to the retirement |
| `assets/svg` (59) and the other inherited generic icons and illustrations in `assets/images/` (including a demo product advert used only by an unused constant) | **UNKNOWN** | no generator, author or licence tags; look like the inherited marketplace-template set (inferred) | owner: confirm the template licence covers redistribution in generated apps |
| Payment, social and platform logos in `lib/utill/images.dart` | **OWNER** | third-party trademarks | brand usage guidelines apply, not a free licence; confirm compliance per brand |

## Template art written by this project (D-023)

| Asset group | Status | Evidence | Action |
|---|---|---|---|
| In-app logos (`assets/images/logo*.png`), Android launcher bitmaps (`mipmap-*/ic_launcher.png`, `launcher_icon.png`), notification icons (`drawable-*/notification_icon.png`), splash drawables (`launch_logo.png`, `launch_icon.png`), the iOS `AppIcon.appiconset` files and `LaunchImage.imageset`, the launch mark and accent (`assets/launch/*.svg`), the three onboarding illustrations | **CLEARED (first-party)** | drawn from vector primitives by `tool/generate_template_assets.py` (Pillow only: no font, no text, no stock material, no model output, no third-party file); two runs are byte-identical; no PNG carries a metadata chunk; the SVGs come from the same paths as the bitmaps; `tool/generate_launch_assets.py` re-renders the launch files from the same mark | released by the project under CC0 1.0. They are placeholders: a store build needs the merchant's own icon slots (`docs/architecture/TEMPLATE-CONTRACT.md` section 6). Checked for sizes, alpha and colour rules by `test/native/`; **not reviewed by a designer** |
| `assets/language/*.json` | **UNKNOWN** (inherited) / **CLEARED** (changed text) | the merchant legal, contact and about-us text of one former merchant and the vendor welcome and copyright keys were removed; the remaining strings are the inherited marketplace template's UI translations (`bn`, `es`, `hi` are not wired to a language) | the wording this work wrote (onboarding copy, the become-a-seller line) is project-owned CC0; owner: confirm the template licence covers the inherited translations |

## Session 6 audit (2026-10-28): four corrections and one omission

Measured in this working tree, not inferred.

| Finding | What was wrong | What is true |
|---|---|---|
| **An omission, not a status** | ~135 KB of **authored health prose** appears nowhere in this register (0 mentions): `assets/json/pregnancy_data/pregnancy_tracker_en.json` (48,704 B), `pregnancy_tracker_ar.json` (64,359 B) and `assets/json/health/syria_first_aid_data.json` (22,268 B) | Three rows are added below with status **UNKNOWN**. They copy verbatim as text, carry no source, credit or licence key, and are clinical-adjacent. An audit that omits them reads greener than the tree is |
| Lottie rasters | the register flags only one Lottie file as raster-bearing | `assets/lottie/page1.json` and `assets/lottie/login_required.json` **also** embed base64 PNG rasters, so the "vector art" reasoning does not cover them either |
| "No tags" | several inherited images are described as carrying no tool metadata | at least `about_us.png`, `contact_us.png` and `fire.png` carry a PNG `tEXt` chunk naming Inkscape, and one `.jpg` carries Adobe Illustrator metadata — evidence of authoring tools, not of licence |
| File formats | 207 files under `assets/images` are named `.png`/`.jpg` | **83 of them are really WebP** (`RIFF`/`WEBP` header). A PNG-chunk audit of that directory therefore inspects fewer than two thirds of it, which is why the "no tags" claim above was too strong |
| Scope of the other document | — | `docs/legal/THIRD-PARTY-LICENSES.md` establishes **nothing** for assets; it scopes itself out explicitly. This register is the only document bearing on asset redistribution |

### Added rows — authored health prose (REMOVED by D-044; was UNKNOWN)

| Asset | Status | Evidence | Conditions / action |
|---|---|---|---|
| `assets/json/pregnancy_data/pregnancy_tracker_en.json` (48,704 B) | **REMOVED (D-044)**, was UNKNOWN | 40 weeks of structured baby-development and mother-advice prose; no source, credit or licence key anywhere in the file or this register | nothing to ask: the file is out of the tree and out of every export. It shipped verbatim in every build up to the retirement, which is why the row stays |
| `assets/json/pregnancy_data/pregnancy_tracker_ar.json` (64,359 B) | **REMOVED (D-044)**, was UNKNOWN | as above, in Arabic | as above |
| `assets/json/health/syria_first_aid_data.json` (22,268 B) | **REMOVED (D-044)**, was UNKNOWN | first-aid instructions as structured prose; no source or credit | as above. It also carried a correctness duty, not only a licence one; removal closes both |

### Trademarks are a different problem from licences

At least fifteen payment and social marks ship as real files and are wired as constants in `lib/utill/images.dart` (`visa`, `mastercard`, `paypal`, `paytm`, `stripe`, `razorpay`, `paystack`, `paytabs`, `paymob`, `bkash`, `liqpay`, `mercadopago`, `flutterwave`, `google`, `facebook`), and `assets/lottie/Whatsapp.json` is referenced live in the product-details screen. **No licence clears a trademark**, and each merchant app that ships them makes its own representation of affiliation — so this is the one group whose exposure is per-merchant and cannot be fixed later by producing a document. Most payment-brand guidelines do permit the "accepted here" use these appear in; what is needed is a per-brand row recording the guideline and the verdict, not a replacement drawing.

> **The questions to ask, with the primary text, are in `docs/legal/TEMPLATE-REDISTRIBUTION-QUESTIONS.md` (Session 9):** twelve documents, each tied to a group below, and the marketplace clauses that decide them — including the licensing FAQ's direct answer about an app that generates customised copies for users. Read that first; it is the cheapest step in this file.

### The single highest-leverage piece of evidence

One document — the inherited marketplace template's extended/developer licence, with the order record — would clear the 201 inherited images, the 60 inherited SVGs and the 5 language catalogues at once: roughly 266 files, about three quarters of the uncleared surface. Nothing else in this register comes close. **Do not commission replacement artwork before that answer exists**; if the answer is no, that is equally decisive and should be known first.

## Native PDF libraries: notices registered (OI-047 / LIC-8, 2026-10-28)

The only group in this register that ships as a **prebuilt third-party binary**: `flutter_pdfview` 1.4.5 is a direct dependency, so its Gradle side resolves `com.github.marain87:AndroidPdfViewer:3.2.8` and `:PdfiumAndroid:1.9.8` from JitPack into **every Android build**, whatever `PDF_PREVIEW_ENGINE` says. Both AARs carry no licence or notice file, and the second ships eight stripped objects (a PDFium build, four ABIs) with third-party code statically linked in. Flutter's licence page collects pub packages and the engine only, so none of those notices reached the app.

What changed: `registerAssetLicenses` now yields a `PDF preview native libraries (Android)` entry that names both artifacts with their measured sizes and SHA-256, reproduces the notices of the components that could be identified, **states the FreeType clause-2 disclaimer in the app's own words** (reproducing the licence text alone does not satisfy that clause), and says plainly that the objects are stripped, that the PDFium revision is undocumented and that the set may therefore be incomplete. Pinned by `test/core/licensing/native_pdf_notices_test.dart` (5 tests), including the honesty of that last part.

| File added to the bundle | Bytes | SHA-256 | Fetched from (2026-10-28) |
|---|---|---|---|
| `assets/licenses/pdfium-LICENSE.txt` | 12,896 | `1fe9dea718fbd75cf149adaf4d8a22a4335604d964ddb76d1b45383dec8668c9` | `pdfium.googlesource.com/pdfium/+/refs/heads/main/LICENSE` (BSD-3-Clause + the Apache-2.0 the project applies to contributions) |
| `assets/licenses/freetype-FTL.txt` | 6,743 | `5a5ee54c5001bbad1cdc1a57cc3dd4c42199b2da09d39c7ee41fab002d02967f` | `gitlab.freedesktop.org/freetype/freetype/-/raw/master/docs/FTL.TXT` |
| `assets/licenses/openjpeg-LICENSE.txt` | 2,112 | `a6af136f3e15038a666b61f376612a07d9a4e48cb7c01adbf3e33b3f14ab49b6` | `github.com/uclouvain/openjpeg` `LICENSE` (BSD-2-Clause) |
| `assets/licenses/llvm-libcxx-LICENSE.txt` | 16,703 | `539dd7aed86e8a4f12cbdd0e6c50c189c7d74847e4fecc64ce2c6ee3a01da38b` | `github.com/llvm/llvm-project` `libcxx/LICENSE.TXT` (Apache-2.0 with LLVM Exceptions) |

Status: **CLEARED for what was identified, UNKNOWN for the rest**. This is a notice obligation met as far as the evidence reaches; it is not a cleared provenance for the binary. Two things are still open and are owner actions, not engineering ones: the artifacts are not pinned to a checksum (JitPack serves whatever is there on the day), and the PDFium revision cannot be established from a stripped object, so no one but the fork's author can certify the component list. The alternative that removes the whole question — rendering with the platform instead — is evaluated with measured evidence in `docs/legal/PDF-VIEWER-REPLACEMENT.md`.

## Beyond this register (not examined)

- Native SDKs pulled in through Gradle or CocoaPods (Firebase, Facebook, Google Maps and Sign-In, ExoPlayer, the awesome_notifications and in-app-webview native code): their licences are not in the pub cache, and none of them is registered in the in-app licence page. The one exception is the PDF stack, which was inspected and registered in Session 7 — see the next section.
- Assets bundled inside pub packages (for example the flag images of `country_code_picker`): the package licence is known, the per-file provenance is not.
- The marketplace template itself (the app descends from a third-party marketplace code base): whether its licence permits redistribution in apps generated for many merchants is an owner question this repository cannot answer.
