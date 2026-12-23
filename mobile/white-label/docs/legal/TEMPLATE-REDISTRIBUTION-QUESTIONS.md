# What the owner has to supply before the bundled assets can be redistributed

**Status: QUESTIONS AND CITATIONS. No clearance is claimed or implied here, and nothing in this file is legal advice.**

**Read `SOURCE-PROVENANCE-MATRIX.md` first (Session 10).** That page measures what actually remains of the purchased source in a merchant's package — about 79% of files unchanged, 13% modified, 7% written here — and it is the reason this page is worth reading at all: the licence matters precisely because substantial purchased material remains. The source was **purchased legitimately**; nothing here suggests otherwise, and the marketplace clauses quoted below are reference text for the questions in `LICENSOR-CONFIRMATION-REQUEST.md`, not an allegation. Where this file and the measurement disagree, the measurement wins.

This file exists so the owner can ask one informed question of the right party instead of ten vague ones, and so nobody later mistakes "we bought it" for "the licence covers this particular delivery model" — in either direction (OI-041, `ASSET-PROVENANCE.md` bucket 2).

Everything quoted below was read from the primary source on the date given. Where a term depends on the vendor, that is said rather than smoothed over.

## 1. Why this question exists at all — a fact about this pipeline, not an opinion

A merchant does not receive a compiled app from Store Syria. The generator produces **a complete, buildable source tree plus a ZIP**, and the export's include list takes `assets/` wholesale: a merchant's own images are copied *over* the template's art, and every inherited file the merchant does not override still ships, in that merchant's source package and in that merchant's app.

Measured in this tree (`docs/legal/TEMPLATE-ASSET-EVIDENCE.md`, regenerated this session): **373 tracked asset files, 20,107,442 bytes, in 11 groups**. Of those, **16** are this project's own work and **16** are the two OFL font families; the rest arrived with the purchased marketplace template or have no recorded origin.

So the question is not "may we use these in an app?" but "may we hand them, as source files, to each new merchant, in an app sold or operated per merchant?" Those are different permissions in every marketplace licence read below.

## 2. What the marketplace terms actually say

Read 2026-10-28 from the primary pages. The Envato licences are the usual terms for a purchased Flutter/eCommerce app template; **if the template came from a different marketplace or directly from an author, these pages do not apply and the owner should supply that vendor's terms instead.**

**Regular License** — <https://codecanyon.net/licenses/terms/regular> (page states "Last revised: March 11, 2025"):

> §2 "You are licensed to use the Item to create one single End Product for yourself or for one client (a 'single application'), and the End Product can be distributed for Free."
>
> §8 "You can't re-distribute the Item as stock, in a tool or template, or with source files… either on its own or bundled with other items, and even if you modify the Item… These things are not allowed even if the re-distribution is for Free."
>
> §9 "You can't use the Item in any application allowing an end user to customise a digital or physical product to their specific needs, such as an 'on demand', 'made to order' or 'build it yourself' application. You can use the Item in this way only if you purchase a separate license for each final product incorporating the Item that is created using the application."
>
> §11 "You must not permit an end user of the End Product to extract the Item and use it separately from the End Product."
>
> §13 components sourced elsewhere carry their own licence, "identified by the author in the Item's description page or in the Item's downloaded files".
>
> §16 "Items that contain digital versions of real products, trademarks or other intellectual property owned by others have not been property released. These Items are licensed on the basis of editorial use only. It is your responsibility to consider whether your use of these Items requires a clearance."

**Extended License** — <https://codecanyon.net/licenses/terms/extended> (same revision date): §2 is the same "one single End Product … (a 'single application')", with the difference that the End Product **may be Sold**; §7 states it "is a 'single application' license and not a 'multi-use' license, which means that you can't use the Item to create more than one unique End Product." §§8–11, 13 and 16 are worded as above. In other words, the paid upgrade changes whether the one app may be sold; it does not grant more than one app.

**Licensing FAQ** — <https://codecanyon.net/licenses/faq> (§1 of both licences makes the FAQs part of the licence). It answers this project's exact shape:

> "Does the Extended License allow me to create an app or service that generates customized versions of the file for users? Or can I sell multiple customizations of an item under an Extended License?" — **"No. The Extended License only allows for a single end product. By allowing your users to download their own customized versions, you're allowing the item to be used in multiple end products. You could purchase a single license for each user that picks that template."**
>
> "Do you have a developer license?" — "No. At this time we don't have a developer or multi-client license for themes and code items."
>
> "Your license has changed. Which version of the license applies to the item I purchased?" — "The one that applied when you purchased the item. See your license certificate or ask us for details."

Two consequences worth stating plainly, because they decide what to ask for:

- **The purchase record is the document, not the website.** The terms that bind are the ones in force on the purchase date, named on the licence certificate.
- **The item's own page and files are the only place component licences are identified** (§13). Images, icons, animations and translations inside a template can each be governed by something other than the marketplace licence.

## 3. The exact documents and facts to supply

One line each; each one clears a specific group in `TEMPLATE-ASSET-EVIDENCE.md`. "Supply" means the file or a copy of the record, not a recollection.

| # | What to supply | What it settles |
|---|---|---|
| 1 | The **marketplace, item name and item id** the template was bought from, and the **purchase/licence certificate** (purchase code, licence type, purchase date) | Which terms apply at all, and in which revision |
| 2 | The **item's description page as it stood at purchase** (a PDF or the archived page), especially any "licence" or "credits" section | §13 component licences: which assets are *not* covered by the marketplace licence |
| 3 | Any **licence/credits/readme files from inside the downloaded ZIP** (often `licenses/`, `credits.txt`, `documentation/`) | The same, from the author's own files |
| 4 | The author's **written answer** to one question: *does a generated, per-merchant app count as a separate End Product, and what licence does each merchant need?* | Whether the per-merchant generator is licensable at all under this item, and at what cost per merchant |
| 5 | If the answer is "one licence per merchant": how the owner intends to **record a purchase per merchant** before an export is delivered | A process question the platform side must implement, not a code question |
| 6 | For the **15 Lottie animations**: the source (free library, premium, commissioned) and, if premium or commissioned, the invoice or the licence file | Whether `assets/lottie/` may ship per merchant |
| 7 | For the **59 SVG icons**: whether they came with the template or from an icon set, and which | Attribution conditions, if any |
| 8 | For the **56 health illustrations and ~135 KB of authored health prose**: who produced them and under what terms | A group a merchant's app displays prominently |
| 9 | For the **5 language catalogues**: who wrote the translations | Text is copyrightable; it travels in every export |
| 10 | For the **notification chime**: source and terms | A small file nobody can date |
| 11 | For the **15 payment and social marks**: confirmation that each brand's own mark guidelines are being followed | §16 is explicit that trademark clearance is the buyer's responsibility, not the marketplace's |
| 12 | For any **Canva-exported or AI-generated images**: the exporting account type and date | Canva's terms could not be read from this environment (HTTP 403 through the session proxy), so this one is a genuine unknown here |

## 4. What is already settled, and needs nothing

- **The two font families** (`assets/fonts/`, 16 files): SIL OFL 1.1, whose §2 permits bundling and redistribution with software provided the notice travels with it — the repository ships both licence texts in `assets/licenses/` and shows them in-app, and a guard test keeps that true. Read 2026-10-28: <https://openfontlicense.org/documents/OFL.txt>.
- **This project's own art and audio** (16 files under `assets/`, plus the generated launcher, notification and splash art under `android/` and `ios/`): produced here by `tool/generate_template_assets.py` and `tool/generate_launch_assets.py`, so they carry no third-party claim.
- **The PDF fixture corpus** (`test/fixtures/pdf/`, 7 files): generated this session from code and the OFL font; it is test material and is not exported to merchants.

## 5. What can be replaced instead of documented

If the answer to #4 above is unfavourable — or simply slow — these groups can be re-drawn or re-generated in-house without touching a feature (`ASSET-PROVENANCE.md` bucket 3, ≈75 files): the notification chime, the unreferenced Lottie file, the health illustrations, the onboarding art, the unreferenced font files. **Do not commission replacements before document #1 and #2 exist**: a third of the uncleared surface may already be covered, and replacing what is covered is money spent twice.

The 59 SVG icons are the awkward middle: measurement in this tree shows none of them carries any generator, author or set metadata, and their view boxes are heterogeneous rather than the uniform grids of the common free icon sets — so they read as the template's own bespoke set, which only the template's paperwork or a redraw can settle.

## 6. What this file deliberately does not do

It does not conclude whether the current pipeline is licensed. That depends on documents this repository does not have, and on the author's answer to #4. Until those exist, the honest statement — the one `PROJECT-STATE.md` and the PR carry — is that **every merchant export ships these files under an unproven right to redistribute them**, and that no engineering work in this repository can change that.
