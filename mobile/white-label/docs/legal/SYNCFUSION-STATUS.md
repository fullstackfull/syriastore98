# Syncfusion: what is in this application, and what the owner needs to establish

**Status: FACTUAL. Nothing is removed, nothing is changed, and no licence conclusion is drawn here.** The owner purchased the original application source legitimately; this page exists so that the one question a white-label pipeline raises — *what applies to each independent merchant?* — can be answered from the actual licence rather than from assumption, and so that whoever answers it knows exactly how small the exposed surface is.

Measured 2026-10-28 (OI-065).

## 1. Where Syncfusion is used

**One file.** `lib/features/product_details/widgets/pdf_preview_flutter.dart` imports:

```dart
import 'package:syncfusion_flutter_pdfviewer/pdfviewer.dart';
import 'package:syncfusion_flutter_core/theme.dart';
```

It is the PDF preview of a **digital product** — the sheet a customer opens to look at a document before or after buying it. Nothing else in `lib/` imports a Syncfusion package, and a test keeps that true (`test/licensing_guard_test.dart`, *"the Syncfusion packages are still declared only for the PDF preview"*).

The preview is already engine-selectable: `--dart-define=PDF_PREVIEW_ENGINE=syncfusion|native|platform` picks between Syncfusion, `flutter_pdfview` and `pdfx` behind one shared shell. Syncfusion is the **default** (D-021, D-039), and it stays the default until a device comparison and an owner decision say otherwise.

## 2. Exactly what resolves

`pubspec.yaml` declares **two** packages, both as `^32.2.3`; `pubspec.lock` pins the whole family at **32.2.9**:

| Package | In the lock | How it arrives |
|---|---|---|
| `syncfusion_flutter_pdfviewer` | 32.2.9 | **direct** (pubspec.yaml) |
| `syncfusion_flutter_core` | 32.2.9 | **direct** (pubspec.yaml) |
| `syncfusion_flutter_pdf` | 32.2.9 | transitive |
| `syncfusion_flutter_signaturepad` | 32.2.9 | transitive |
| `syncfusion_pdfviewer_platform_interface` | 32.2.9 | transitive |
| `syncfusion_pdfviewer_web` | 32.2.9 | transitive |
| `syncfusion_pdfviewer_linux` | 32.2.9 | transitive |
| `syncfusion_pdfviewer_macos` | 32.2.9 | transitive |
| `syncfusion_pdfviewer_windows` | 32.2.9 | transitive |

Three of those nine — the Linux, macOS and Windows viewer implementations — register for **no mobile platform** and cannot reach an Android or iOS binary. They are in the dependency closure because the plugin declares every platform it supports; they travel in `pubspec.lock`, which is part of a merchant's export, and that is the only sense in which they reach a merchant at all.

## 3. Licence registration: there is nothing in these packages to register

A full grep over `syncfusion_flutter_core` and `syncfusion_flutter_pdfviewer` for `registerLicense`, `SyncfusionLicense`, `licenseKey` and `LicenseProvider` returns **nothing**: the Flutter packages ship no licence-key API, no validation code and no banner mechanism. The repository likewise contains no key — the only match anywhere in the tree is a test fixture string.

So "this application runs unregistered" is accurate but easy to misread: **these packages offer no registration**, and that is a property of the product line, not an omission in this code base. Whether Syncfusion nonetheless expects a key, or expects none for Flutter, is a question for the vendor (§5), not something this repository can settle.

## 4. The licence text that ships with the package

From `…/syncfusion_flutter_core-32.2.9/LICENSE`, read 2026-10-28 — the only Syncfusion licence document reachable from this environment:

> Syncfusion Flutter Core package is available under the Syncfusion Essential Studio program, and can be licensed either under the Syncfusion Community License Program or the Syncfusion commercial license.
>
> To be qualified for the Syncfusion Community License Program you must have a gross revenue of less than one (1) million U.S. dollars ($1,000,000.00 USD) per year and have less than five (5) developers in your organization, and agree to be bound by Syncfusion terms and conditions.
>
> Customers who do not qualify for the community license can contact sales@syncfusion.com for commercial licensing options.

**The Essential Studio EULA itself could not be read from this environment** — `syncfusion.com` does not resolve through this container's egress — and it is the document that would define source redistribution, use by independent end customers, and whether a licence counts per developer, per application or per organisation. Nothing about it is inferred here.

## 5. The minimum evidence that settles this

Five items, in the order that makes the next one unnecessary if the answer is simple:

1. **The Essential Studio EULA for 32.2.x.** Downloadable by the owner; it governs everything below.
2. **Which tier applies to the supplier organisation** — the two caps in §4 are facts the owner knows (gross revenue, head count). The tier is self-asserted, so dated evidence is worth keeping.
3. **The answer to the one question this pipeline turns on:** a merchant receives the generated source including `pubspec.lock`, resolves the nine packages on their own machine, builds and publishes their own application. *Does that merchant need their own Syncfusion licence, or are they covered by the supplier's?*
4. **If per-merchant licensing applies:** the cost and the purchase route, so that onboarding can include it. The export machinery already records which delivery an export belongs to and against which authorization record (`--delivery commercial --authorization <file>`, D-042) — that is an audit trail, **not** proof of licence.
5. **Only if 1–4 come back unfavourable:** the owner decides between buying per merchant, negotiating, or switching the default PDF engine (§6). Nothing is prepared on the assumption that they will.

## 6. The alternatives, already built and measured — and deliberately not adopted

Both replacements exist in the tree today, behind the same build define, with tests:

| | `syncfusion` (default) | `native` — `flutter_pdfview` | `platform` — `pdfx` |
|---|---|---|---|
| Licence | Syncfusion Community/commercial | MIT (links a prebuilt PDFium — OI-047) | MIT, **no native binary of its own** |
| Text selection | yes, on by default | no | no |
| Password-protected documents | yes, with a dialog | supported by the package, **not wired here** | impossible on mobile |
| Hyperlinks | yes, on by default | no | no |
| Platforms | Android, iOS, web (+ desktop packages) | Android, iOS only | Android, iOS, macOS, more |

Switching the default would remove three behaviours that are live today (selection, the password dialog, the hyperlink dialog). `pdfx` is the only option that ends the prebuilt-PDFium chain as well, at the cost of all three. The full ten-point comparison, with sources, is in `PDF-VIEWER-REPLACEMENT.md`.

**What this page recommends: nothing yet.** The surface is one file and one screen, the alternatives are built, tested and one define away, and the decision costs nothing to defer until §5 is answered. Removing a working dependency before that would be the only genuinely irreversible move available here.
