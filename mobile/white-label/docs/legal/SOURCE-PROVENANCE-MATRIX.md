# Where the shipped code comes from — measured, not assumed

**Status: FACTUAL MEASUREMENT.** This page answers one question with numbers: *of the files a merchant actually receives, how many are this project's own work, how many came with the purchased source, and how much of the purchased material was changed?* It makes no legal claim in either direction. The source was purchased legitimately; nothing here suggests otherwise, and nothing here establishes that any particular use is permitted. Those are questions for the licence the owner holds, and this page exists so that they can be asked about **what actually remains** instead of about the whole repository.

Measured 2026-10-28 at commit `4e6c39b`.

## Method

* **Baseline.** `9b4206c` is the commit this branch forked from — the purchased source as it stood before this project's work began. Every path present there is **inherited**; every path added afterwards is **first-party**.
* **Classification.** Pure `git`: `ls-tree` at the baseline, `ls-files` at HEAD, `diff --numstat` between them. A file is `INHERITED_UNMODIFIED` when its content has not changed since the baseline, `INHERITED_MODIFIED` when it has, `FIRST_PARTY` when it was added after it.
* **The export surface** is the file list of a real generated export (the two synthetic merchants of Session 8), minus build output. Files in an export that are tracked in neither state are `GENERATED_OR_MERCHANT`: the merchant's own Firebase files, their art, the generated defines, the runtime document and the export metadata.
* **Caveats, stated rather than hidden.** A file counted as unmodified is unmodified *in this repository's history*; this says nothing about how much the vendor's own code had been customised before the purchase. Line counts are raw lines, not statements. Assets are counted as files and bytes, never as "lines".
* Reproduce with `python3 tool/provenance_census.py [<export dir>]`.
* **Since the import into the platform repository (2026-12-22)** that history is no longer beside the template. The baseline is kept as a frozen list (`tool/provenance_baseline.tsv`: mode, blob, path), and the tool classifies by content against it. The line counts of changes on this page were measured in the source repository and are not re-measured.

## 1. The repository as a whole (1677 tracked files)

| Origin | Files | Share | Bytes | Code lines |
|---|---:|---:|---:|---:|
| Inherited, unmodified | 1010 | 60.2% | 21,493,310 | 107,711 |
| Inherited, modified here | 164 | 9.8% | 1,875,421 | 28,028 |
| First-party (added here) | 503 | 30.0% | 15,682,725 | 52,886 |

Inherited files changed by **+2,883 / −2,484 lines** in total since the baseline.

Most of the first-party count never reaches a merchant: 171 test files, 106 documents, 88 `.claude/` rule and skill files, 42 tool files.

## 2. What a merchant actually receives

Merchant A's export, 1264 files (B's 1255 — the difference is merchant art):

| Origin | Files | Share | Bytes | Code lines |
|---|---:|---:|---:|---:|
| **Inherited, unmodified** | **1000** | **79.1%** | 21,434,001 | 106,323 |
| **Inherited, modified here** | **160** | **12.7%** | 1,716,750 | 27,365 |
| First-party | 86 | 6.8% | 3,201,185 | 8,802 |
| Generated / the merchant's own | 18 | 1.4% | 106,271 | 249 |

By directory (merchant A): `lib/` 628 inherited + 78 modified + 53 first-party · `android/` 6 + 34 + 17 · `ios/` 13 + 32 + 3 · `assets/` 351 + 14 + 8.

**The factual answer to "does original licensed material remain in merchant export packages?" is yes, and it is the large majority** — about 92% of the files in an export are inherited, modified or not.

## 3. The application code itself (`lib/`, Dart only: 759 files, 141,872 lines)

| Origin | Files | Share | Lines | Share |
|---|---:|---:|---:|---:|
| Inherited, unmodified | 628 | 82.7% | 106,322 | 74.9% |
| Inherited, modified here | 78 | 10.3% | 26,924 | 19.0% |
| First-party | 53 | 7.0% | 8,626 | 6.1% |

The modified inherited files changed by **+2,047 / −1,076 lines**, i.e. about **5.8%** of their own line count: they were adapted, not rewritten. The ten most-changed are the identity, theme, transport, notification and Firebase seams — exactly where white-labelling touches an application: `lib/utill/app_constants.dart` (411 lines added+deleted), `lib/main.dart` (174), `lib/features/auth/widgets/only_social_login_widget.dart` (130), `lib/theme/controllers/theme_controller.dart` (129), `lib/data/datasource/remote/dio/dio_client.dart` (126), `lib/push_notification/notification_helper.dart` (125), `lib/theme/light_theme.dart` (121), `lib/firebase_options.dart` (117), `lib/features/more/screens/become_merchant_screen.dart` (116), `lib/theme/custom_theme_colors.dart` (108).

The first-party code in `lib/` is concentrated where this project added new capability: `lib/core/config/` (23 files — the white-label configuration model), `lib/core/firebase/` (6), `lib/core/security/` (2), the two PDF preview shells, the session-teardown and tracking services, the merchant logo and contact widgets.

### 3a. How the inherited code is distributed, and what was removed

Two details that a reader of §3 will ask for, both verified independently:

* **No feature directory is wholly this project's work.** Of the 46 directories under `lib/features/`, 23 are inherited and untouched, 18 are inherited with modifications, and **5 contain first-party files**: `product_details` (2), `health` (2), `more` (3), `auth` (2), `splash` (1). The server-driven home page in `lib/features/dynamic_theme` — the piece this project's own rules call its most valuable asset — is **inherited code that was modified**, not written here.
* **`lib/core/` is this project's,** with exactly one exception: `lib/core/animations/app_animations.dart` (125 lines) was present at the baseline and is byte-identical today. The wholly first-party subtrees are `lib/core/config` (23 files), `core/firebase` (6), `core/security` (2), `core/licensing` (1), `core/network` (1); the other first-party files in `lib/` are single additions inside inherited directories.
* **66 files were deleted** since the baseline — 34 of them the legacy iOS app-icon set, plus the previous owner's Firebase client files, brand art, onboarding images, duplicate pre-feature-first copies of `localization/` and `push_notification/`, four development artefacts at the repository root and the template vendor's own logo. That removal is what `scan_legacy_identity.dart` keeps true; as §7 says, it changes identity, not authorship.
* **Counting method.** The line figures above are raw lines of code files (`.dart`, `.kt`, `.java`, `.swift`, `.gradle`, `.kts`). An independent pass using `git diff --numstat` against the empty tree agrees to within 0.01% on `lib/` (141,886 against 141,872 — a trailing-newline difference), and gives the repository-wide picture including documents and tests: 332,549 lines at HEAD against 163,632 at the baseline, of which **53.9% of lines are first-party** — a share dominated by `docs/` (44,945), `.claude/` (71,143) and `test/` (37,964), none of which a merchant receives. That is why §2 and §3, not this number, are the ones that bear on a delivery.

## 4. Assets (373 tracked files, 20,107,442 bytes)

From `TEMPLATE-ASSET-EVIDENCE.md`: **16** files are this project's own, **16** are the two OFL font families (licence texts shipped and displayed), and the remaining **341** came with the purchased source or have no recorded origin. Every one of them reaches every merchant's export, because the export includes `assets/` wholesale and a merchant's own images are copied *over* the defaults rather than replacing the set.

## 5. Dependencies — a separate question, with one fact that changes its shape

The pub packages are **licensed by their own authors** and are untouched by the purchased source's terms. 357 packages resolve: 315 in the runtime closure, 42 dev-only. **302 of the 315 are permissive**, and the 13 that are not are exactly the 13 recorded exceptions in `docs/legal/license-exceptions.json` — no un-excepted violation and no stale exception. Nine of those thirteen are Syncfusion at 32.2.9 (the PDF viewer and its platform packages); four are MPL-2.0.

Two facts matter for a delivery, and both are measured rather than assumed:

* **A merchant receives `pubspec.yaml` *and* `pubspec.lock`** — both are on the generator's export include list (`tool/merchant_generator/template.json:11-12`, and both are present in a real export). So a merchant's own `flutter pub get` fetches the nine Syncfusion packages onto their machine before they build and publish. The usual "only a compiled binary is distributed" framing does not describe this pipeline: the commercial dependency travels as a **declaration** that an independent third party then resolves and compiles.
* **No Syncfusion licence key is registered anywhere** in `lib/`, `tool/`, `android/`, `ios/` or `white_label/` — a full grep for `registerLicense` / `SyncfusionLicense` returns nothing outside a test fixture. Every build, the template's and every merchant's, therefore runs those components unregistered.

The licence text that ships with the package (`…/syncfusion_flutter_core-32.2.9/LICENSE`, read 2026-10-28) states the two tiers in one sentence: the **Community License** requires *"gross revenue of less than one (1) million U.S. dollars ($1,000,000.00 USD) per year and … less than five (5) developers in your organization"*; anyone outside that contacts sales for commercial licensing.

**What is blocked here:** `syncfusion.com` does not resolve from this container, so the Essential Studio EULA — which is where source redistribution, use by multiple independent end customers, and per-developer/per-app/per-organisation counting are defined — **could not be read**, and nothing about it is inferred. Obtaining it is an owner action; the specific questions are in §8a.

The prebuilt PDFium that `flutter_pdfview` links remains a notice question (OI-047), unchanged by any of this.

## 6. Copyright headers in the shipped code

A full scan of `lib/`, `android/` and `ios/` for `Copyright`, `All rights reserved` and `@author` returns exactly **two** files:

* `lib/features/more/widgets/custom_expansion_tile.dart` — inherited, and it is a copy of a Flutter SDK widget carrying the Flutter Authors' BSD-3 notice. The notice is intact, which is what that licence asks for.
* `lib/core/licensing/asset_licenses.dart` — first-party, and the matches are the font copyright lines it reproduces on purpose for the in-app notices.

So the inherited application code carries **no per-file author notices of its own**. That is a fact about the files, not a conclusion about rights: a licence attaches to the purchase, not to the presence or absence of headers.

## 7. What this establishes, and what it does not

**Established by measurement:**

1. Original purchased material **remains** in every merchant export, and is the majority of it — roughly 92% of files, 94% of `lib/` lines.
2. The inherited code was **adapted, not replaced**: 5.8% line churn across the files that were touched at all.
3. This project's own work is substantial and separable — 503 files in the repository, 86 of them in an export, concentrated in `lib/core/`, the generator, the tests and the documentation.
4. De-branding is complete (`scan_legacy_identity.dart`: 0 hard findings) **and is irrelevant to provenance**: removing a former merchant's name changes identity, not authorship.

**Not established here, and not inferable from any of the above:**

* whether the licence the owner holds permits generating and delivering per-merchant source packages. That is read from the licence document and, where it is unclear, answered by the vendor. The purchase was lawful; what its terms allow is a question of fact about that document, which this repository does not contain.
* anything about the vendor's own upstream rights in the material they sold.

## 8. What the owner is asked for, and why each item matters *here*

Given what actually remains (§2–§4), only these are relevant:

| # | What | Why it matters given the measurement |
|---|---|---|
| 1 | The **purchase record** (marketplace or vendor, item, date, licence tier, purchase code or invoice) | It names the terms in force at purchase; §2 shows those terms are the ones that govern an export |
| 2 | The **licence document as it stood at purchase** | The version that applies is the one in force on the purchase date |
| 3 | The vendor's **written answer** to one question: may the licensee generate and deliver a customised source package per merchant, and what does each merchant need? | §2–§3 show the delivered package is substantially the purchased code, so this is the one question that decides the delivery model |
| 4 | Any **licence or credits files from inside the purchased archive** | Components inside a purchased item can carry their own terms (fonts, icons, animations) |
| 5 | The source and terms of the **341 inherited asset files** (or a decision to replace the ~75 that are cheap to replace) | §4: they ship in every export |

A ready-to-send request covering items 1–4 is in `docs/legal/LICENSOR-CONFIRMATION-REQUEST.md`.

### 8a. The second addressee: Syncfusion

Separate from the template vendor, and answerable only by Syncfusion or from the EULA the owner can download:

1. The **Essential Studio EULA for 32.2.x** (the shipped version) — the document this container could not reach.
2. Whether the **Community tier applies to this organisation** (two factual caps the owner already knows: gross revenue under $1M/year, fewer than five developers), and if so, dated evidence of both, since the tier is self-asserted.
3. Whether a **merchant** who receives the source, resolves the packages and publishes their own app needs **their own** licence or is covered by the supplier's — the question this pipeline turns on, given that `pubspec.lock` travels with the export.
4. What unregistered use implies for a published app, and what a registered key would change (a key is per-licence material and would be a merchant-side input, never a committed file).

Until 1–3 are answered, the three-engine PDF arrangement stays exactly as it is: Syncfusion is the default, both alternatives are selectable, and nothing is removed (D-039).

## 9. If the answer to #3 is "no, not under this licence"

Options, in the order that costs least, **none of which is recommended today** and none of which should start before #3 is answered:

1. **A per-merchant licence.** If the vendor sells one licence per end product, the generator already records which delivery each export belongs to (`--delivery commercial --authorization <record>`), so one purchase per merchant is an operational step, not an engineering one.
2. **A negotiated multi-merchant or developer licence** with the vendor.
3. **Narrowing what is delivered.** A merchant needs a buildable app; parts of the inherited surface (the 341 assets, some feature modules a given merchant disables) could be reduced. This is measurable work, not a rewrite: §2 shows where the mass is.
4. **Replacing specific inherited modules** with first-party implementations, starting with the most-shipped and least-coupled. §3 gives the real cost: 106,322 unmodified inherited lines in `lib/` — a rewrite is a multi-month project, and the measurement exists precisely so that nobody starts one on a hunch.

**Nothing is rewritten, removed or redesigned on the strength of this page.** It is evidence for a question the owner is best placed to answer.
