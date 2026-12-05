# Arabic commercial glossary — Store Syria

**Requirement:** `P03-D-03` · **Authority:** owner Decision 6, `docs/development/OWNER-DECISIONS-2026-12-05.md` §6
**Status of the Arabic itself:** machine-written, **native-speaker acceptance OUTSTANDING** — see
`P03-D-03-ARABIC-NATIVE-REVIEW.md`.

This file exists because the product had **five** Arabic renderings of one feature. "Flash sale" was
`بيع فلاش`, `بيع فجائي`, `البيع الفوري`, `التخفيض السريع` / `العروض السريعة` and `صفقة فلاش` across
24 strings, so a merchant reading the Arabic admin could not tell that four screens named the same
thing. A glossary is the cheapest instrument against that, and the terms below are **asserted** by
`tests/Unit/Localisation/CommercialTerminologyTest.php` — a glossary nothing reads is a wish.

## 1. The terms owner Decision 6 ruled on

| English | Arabic | Why, and what it replaces |
|---|---|---|
| flash sale | **عرض خاطف** (pl. العروض الخاطفة) | The owner's ruling. Replaces `بيع فجائي` (the vendored "sudden sale"), `بيع فلاش` (transliteration), `البيع الفوري`, `التخفيض السريع`, `صفقة فلاش`. Asserted over every `en.json` key matching `/flash\s*(sale\|deal)\|flashsale/i`. |
| trial period | **الفترة التجريبية** | The owner's ruling. |
| trial days | **أيام الفترة التجريبية** | The owner's ruling. Replaces `أيام المحاكمة` — the **judicial** sense. No Arabic value may contain `محاكمة`; that is asserted over the whole file, not only the two named keys. |
| available balance | **الرصيد المتاح** | A **different pot of money** from the wallet balance. |
| wallet balance | **رصيد المحفظة** | Kept distinct. Decision 6: *"Do not merge different financial concepts merely to simplify translation."* If the product means one thing by both, the **English** is the bug. |

## 2. The commercial terms standardised alongside them

Measured counts are `ar.json` occurrences on 2026-12-05, after this change.

| Concept | Canonical Arabic | Note |
|---|---|---|
| order | طلب | |
| shipment | شحنة | Only 1 occurrence today; `INV-008` is still an open owner decision, so the vocabulary is thin on purpose. |
| return (of goods) | إرجاع | 35 |
| refund (of money) | استرداد | 48. **Distinct from إرجاع** — the same rule as the two balances: returning an item and returning money are two events, and `J330`/`J332` are open owner decisions precisely about the gap between them. |
| wallet | المحفظة | |
| deduct | **خصم** | Fixed by this change: `Deduct Balance` read `سحب رصيد` — *withdraw*. Withdrawal is a separate concept here with its own table, screen and refusal, and the sibling control `Deduct Finance Balance` already read `خصم رصيد مالي`, so two buttons named different operations. |
| withdrawal | سحب | Keeps `سحب`; the point above is about not spending that word on a deduction. |
| coupon | كوبون | 46, against `قسيمة` 34. `كوبون` is canonical for **new** strings. The 34 legacy `قسيمة` rows are **not** rewritten — see §4. |
| campaign | حملة | 8 |
| plan (SaaS) | الباقة | 34, against `الخطة` 42. `الباقة` is canonical for **new** strings; the split is recorded, not resolved — see §4. |
| merchant | التاجر | 41 (`البائع` 3) |
| customer / shopper | العميل | 93 (`الزبون` 23). Both are correct Arabic; `العميل` is the majority and is canonical for new strings. |
| storefront | واجهة المتجر | 8 |

## 3. Rules that are not vocabulary

1. **A translation key is written in English.** `en.json` is keyed by its own English text and `__()`
   falls back to the key, so **the key IS the English rendering**. An Arabic key serves the Arabic
   reader through the fallback and shows the **English** reader Arabic. Asserted by
   `RefusalReasonsAreTranslatedTest::test_no_translation_key_is_written_in_arabic`.
2. **A placeholder the English declares must survive into the Arabic** — `:name`, `%s`, `%1$s`.
   Asserted by `ArabicInventoryRatchetTest`. And it must be **substituted on the page**, which a
   file assertion cannot see: `FlashSaleAndTrialWordingRenderTest` reads it off the rendered cell.
3. **A gateway brand name is not translated.** Stripe is Stripe in every locale.
   `PaymentTypeLabel::BRANDS` is the registry; `PaymentBrandNameTranslationTest` records what
   happened when it was not honoured (`الشريط`, "the ribbon"; `كومة الدفع`, "payment pile").
4. **Never translate to make a gate pass.** `UntranslatedBaselineIsAClosedSafeSetTest` closes the
   one escape hatch the localisation gate had; the answer to a red gate is the translation.

## 4. What this change deliberately did NOT do

`ar.json` has two live splits that predate this work: `قسيمة`/`كوبون` for coupon (34/46) and
`الخطة`/`الباقة` for plan (42/34). Standardising either means rewriting 70-plus values.

That is **not done**, for two measured reasons. Seven other lanes are appending keys to `en.json`
and `ar.json` right now, and a wholesale rewrite of this file is conflict the integrator pays for.
And Decision 7 is explicit: *"Do not expand this into another repository-wide translation audit
during active product programming."* The split is recorded here, flagged in the review artefact, and
left for a native reviewer to rule on — which is the right order, because choosing between two
correct Arabic words is the judgement this lane cannot make.

The same applies to three sibling malformed English sentences the Decision-6 fix did not name:
`Customer successfully update.`, `Product successfully Add.` and `Coupon successfully Add.`. Their
**Arabic** was word-salad and is fixed; their **English keys** are untouched, because changing a key
changes a call site and the owner named one sentence, not a family.
