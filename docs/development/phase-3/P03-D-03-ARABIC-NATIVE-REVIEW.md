# `P03-D-03` — Arabic strings awaiting native-speaker review

> ## NATIVE-SPEAKER LINGUISTIC ACCEPTANCE IS **OUTSTANDING**
>
> Nothing in this document is accepted Arabic. Every value in the *shipped* column was written or
> adjusted by an assistant and **no native Arabic speaker has read it**. The owner's instruction is
> explicit: *"Prepare the affected strings for native-speaker human review. Do not claim human
> linguistic acceptance on an assistant's behalf."* This file is that preparation. Until a named
> reviewer fills the verdict column and signs §5, `P03-D-03` stays **PARTIALLY IMPLEMENTED** and the
> Arabic half of it is **unaccepted**.
>
> What *has* been established is narrower and worth stating plainly, because it is not nothing:
> every string below is **present** in both language files, **consistent** with the glossary, and
> **renders on a real page in the right direction** — see §4. Consistency is not correctness.

**Requirement:** `P03-D-03` · **Authority:** owner Decision 6, `docs/development/OWNER-DECISIONS-2026-12-05.md` §6
**Glossary:** `ARABIC-COMMERCIAL-GLOSSARY.md` (same directory) · **Date prepared:** 2026-12-05

---

## 1. How to review this

For each row: read the English key — in this project the key **is** the English rendering, because
`__()` falls back to its own key — then read the Arabic that ships today. Tick *accept*, or write the
Arabic you want after *change:*. Please also answer the two questions in §3, which are choices
between two correct words and are therefore not an assistant's to make.

Do not edit `ar.json` to record a verdict; the files are under active change by eight parallel
lanes. Marking this document is enough.

---

## 2. The strings owner Decision 6 ruled on, and those changed alongside them

| # | Key = English source | Arabic BEFORE | Arabic NOW (shipped, unreviewed) | Verdict |
|---|---|---|---|---|
| 1 | `A %1$s flash sale of %2$s, taken off %3$s. For a product with options the base is the chosen option's own price, not the price layer 1 resolved.` | بيع فجائي %1$s بقيمة %2$s، مخصومة من %3$s. وفي المنتج ذي الخيارات يكون الأساس هو سعر الخيار المختار نفسه، لا السعر الذي حددته الطبقة 1. | **عرض خاطف %1$s بقيمة %2$s، مخصومة من %3$s. وفي المنتج ذي الخيارات يكون الأساس هو سعر الخيار المختار نفسه، لا السعر الذي حددته الطبقة 1.** | ☐ accept  ☐ change: |
| 2 | `A price-list module is active for this store, and it replaces the ordinary pricing engine for this product. The sale price and any flash sale are NOT applied while it governs.` | تطبيق قوائم الأسعار مُفعَّل لهذا المتجر، وهو يحل محل محرك التسعير المعتاد لهذا المنتج. ولا يُطبَّق سعر التخفيض ولا أي بيع فجائي أثناء عمله. | **تطبيق قوائم الأسعار مُفعَّل لهذا المتجر، وهو يحل محل محرك التسعير المعتاد لهذا المنتج. ولا يُطبَّق سعر التخفيض ولا أي عرض خاطف أثناء عمله.** | ☐ accept  ☐ change: |
| 3 | `A price-list tier for %1$d-%2$d units at %3$s each, matched at quantity %4$d. The tier REPLACES the base price and both product-level discounts — the sale price and any flash sale do not apply.` | شريحة قائمة أسعار لعدد %1$d-%2$d وحدة بسعر %3$s للوحدة، طابقت الكمية %4$d. والشريحة تحل محل السعر الأساسي وكلا الخصمين على مستوى المنتج — فلا يُطبَّق سعر التخفيض ولا أي بيع فجائي. | **شريحة قائمة أسعار لعدد %1$d-%2$d وحدة بسعر %3$s للوحدة، طابقت الكمية %4$d. والشريحة تحل محل السعر الأساسي وكلا الخصمين على مستوى المنتج — فلا يُطبَّق سعر التخفيض ولا أي عرض خاطف.** | ☐ accept  ☐ change: |
| 4 | `Add Balance` | اضافة رصيد | **إضافة رصيد** | ☐ accept  ☐ change: |
| 5 | `Add Flash Sale` | إضافة بيع فلاش | **إضافة عرض خاطف** | ☐ accept  ☐ change: |
| 6 | `Coupon successfully Add.` | "القلادة نجحت" | **تمت إضافة الكوبون بنجاح.** | ☐ accept  ☐ change: |
| 7 | `Current plan retrieved successfully.` | تم جلب الخطة الحالية بنجاح. | **تم جلب الباقة الحالية بنجاح.** | ☐ accept  ☐ change: |
| 8 | `Customer added successfully.` | — (no row before) | **تمت إضافة العميل بنجاح.** | ☐ accept  ☐ change: |
| 9 | `Customer added successfully. The customer must use password reset to set a password.` | — (no row before) | **تمت إضافة العميل بنجاح. وعلى العميل استخدام إعادة تعيين كلمة المرور لتعيين كلمة مرور.** | ☐ accept  ☐ change: |
| 10 | `Customer successfully Add , We set customer password 1234` | نجح العميل إضافة كلمة مرور العميل 1234 | **تمت إضافة العميل بنجاح، وتم تعيين كلمة مرور العميل 1234** | ☐ accept  ☐ change: |
| 11 | `Customer successfully Add , We set customer password 1234.` | لقد نجح العميل في إضافة كلمة مرور العميل 1234. | **تمت إضافة العميل بنجاح، وتم تعيين كلمة مرور العميل 1234.** | ☐ accept  ☐ change: |
| 12 | `Customer successfully Add.` | العميل بنجاح إضافة. | **— (key renamed away)** | ☐ accept  ☐ change: |
| 13 | `Customer successfully Add. The customer must use password reset to set a password.` | تم إضافة العميل بنجاح. وعلى العميل استخدام إعادة تعيين كلمة المرور لتعيين كلمة مرور. | **— (key renamed away)** | ☐ accept  ☐ change: |
| 14 | `Deduct Balance` | سحب رصيد | **خصم رصيد** | ☐ accept  ☐ change: |
| 15 | `Edit Flash Sale` | تحرير بيع فلاش | **تعديل العرض الخاطف** | ☐ accept  ☐ change: |
| 16 | `Enter Trial days` | أدخل أيام المحاكمة | **أدخل أيام الفترة التجريبية** | ☐ accept  ☐ change: |
| 17 | `Filter flash sales` | تصفية العروض السريعة | **تصفية العروض الخاطفة** | ☐ accept  ☐ change: |
| 18 | `Flash Sale` | بيع فجائي | **عرض خاطف** | ☐ accept  ☐ change: |
| 19 | `Flash sale` | بيع فجائي | **عرض خاطف** | ☐ accept  ☐ change: |
| 20 | `Flash sale not found.` | البيع الفجائي غير موجود. | **العرض الخاطف غير موجود.** | ☐ accept  ☐ change: |
| 21 | `Flash sale status for :name` | حالة التخفيض السريع لـ :name | **حالة العرض الخاطف لـ :name** | ☐ accept  ☐ change: |
| 22 | `Flashsale delete successfully.` | تم حذف البيع الفوري بنجاح | **تم حذف العرض الخاطف بنجاح.** | ☐ accept  ☐ change: |
| 23 | `Flashsale successfully created.` | تم إنشاء بيع فلاش بنجاح | **تم إنشاء العرض الخاطف بنجاح.** | ☐ accept  ☐ change: |
| 24 | `Flashsale successfully updated.` | تم تحديث البيع الفوري بنجاح | **تم تحديث العرض الخاطف بنجاح.** | ☐ accept  ☐ change: |
| 25 | `Free Trial Days : ` | أيام تجريبية مجانية: | **أيام الفترة التجريبية المجانية:** | ☐ accept  ☐ change: |
| 26 | `Free trial` | تجربة مجانية | **فترة تجريبية مجانية** | ☐ accept  ☐ change: |
| 27 | `Free trial plan successfully activated.` | تم تفعيل خطة التجربة المجانية بنجاح | **تم تفعيل الباقة التجريبية المجانية بنجاح.** | ☐ accept  ☐ change: |
| 28 | `Note: Override this discount if Sale is set  in another flash deal.` | ملاحظة: تجاوز هذا الخصم إذا كان البيع في صفقة فلاش أخرى. | **ملاحظة: يتجاوز هذا الخصم سعر التخفيض إذا كان المنتج مُدرجاً في عرض خاطف آخر.** | ☐ accept  ☐ change: |
| 29 | `Plan Trial Expired : ` | انتهت مدة التجربة | **انتهت الفترة التجريبية للباقة:** | ☐ accept  ☐ change: |
| 30 | `Product successfully Add.` | المنتج بنجاح إضافة | **تمت إضافة المنتج بنجاح.** | ☐ accept  ☐ change: |
| 31 | `This plan does not offer a free trial.` | هذه الخطة لا تقدم تجربة مجانية. | **هذه الباقة لا تقدّم فترة تجريبية مجانية.** | ☐ accept  ☐ change: |
| 32 | `Trial Days` | أيام المحاكمة | **أيام الفترة التجريبية** | ☐ accept  ☐ change: |
| 33 | `Trial is enable(on/off)` | التجربة هي تمكين (على / قبالة) | **تفعيل الفترة التجريبية (تشغيل/إيقاف)** | ☐ accept  ☐ change: |
| 34 | `Used by your storefront when it works out the current date on a product page. Dates in this panel are printed with the Date Format setting instead and are not restated in this zone, and the product and flash sale time windows use a fixed zone of their own.` | تستخدمها واجهة متجرك عند حساب التاريخ الحالي في صفحة المنتج. أما تواريخ هذه اللوحة فتُطبع وفق إعداد تنسيق التاريخ ولا تُعاد صياغتها بهذه المنطقة، كما أن نوافذ توقيت المنتجات وعروض الفلاش تستخدم منطقة زمنية ثابتة خاصة بها. | **تستخدمها واجهة متجرك عند حساب التاريخ الحالي في صفحة المنتج. أما تواريخ هذه اللوحة فتُطبع وفق إعداد تنسيق التاريخ ولا تُعاد صياغتها بهذه المنطقة، كما أن نوافذ توقيت المنتجات والعروض الخاطفة تستخدم منطقة زمنية ثابتة خاصة بها.** | ☐ accept  ☐ change: |
| 35 | `User successfully created.` | — (no row before) | **تم إنشاء المستخدم بنجاح.** | ☐ accept  ☐ change: |
| 36 | `Webhook call failed.` | — (no row before) | **فشل استدعاء الويب هوك.** | ☐ accept  ☐ change: |
| 37 | `You have already used your free trial.` | لقد استخدمت تجربتك المجانية بالفعل. | **لقد استخدمت فترتك التجريبية المجانية بالفعل.** | ☐ accept  ☐ change: |
| 38 | `Your Trial plan Expired.` | خطة المحاكمة الخاصة بك انتهت. | **انتهت فترتك التجريبية.** | ☐ accept  ☐ change: |

### The Flutter admin app (repository `StoreSyria_app98`)

The three terminology decisions have almost no surface in the shipped admin app, measured rather
than assumed: it carries **no** flash-sale string and **no** trial-days label (`my_plan_model.dart`
parses `trial_days`, and nothing displays it). It carries exactly **one** balance label, and that
one was the concept-merge Decision 6 refuses.

| # | Key | BEFORE (en / ar) | NOW (en / ar, unreviewed) | Verdict |
|---|---|---|---|---|
| F1 | `available_balance` (was `current_balance`) | `Current Balance` / `الرصيد الحالي` | **`Available Balance` / `الرصيد المتاح`** | ☐ accept  ☐ change: |

The card renders `WalletData.availableBalance`, which is the API's `available_balance` field and
nothing else, so *"Current Balance"* was a **third** name for one of two pots of money the web panel
keeps apart. The app now reads what the web panel reads. Pinned by
`test/translations/balance_terminology_matches_web_test.dart`, which also refuses the wallet-balance
wording for this figure.

---

## 3. Two questions only a native speaker should answer

Both are live splits in `ar.json` that **predate** this work and that this change deliberately did
not resolve — Decision 7 refuses a repository-wide translation audit during active programming, and
choosing between two correct Arabic words is a linguistic judgement, not an engineering one.

| Question | The two candidates, with measured counts in `ar.json` |
|---|---|
| **Coupon** | `كوبون` (46) or `قسيمة` (34). New strings use `كوبون`. |
| **Plan** (SaaS subscription) | `الباقة` (34) or `الخطة` (42). New strings use `الباقة`. |

A third, smaller one: **customer / shopper** is `العميل` (93) against `الزبون` (23). The newer
analytics and loyalty strings prefer `الزبون`; the older admin strings prefer `العميل`. Whichever
you choose, the other should eventually follow.

---

## 4. What was verified, and by what instrument

Each of these is an executed check, not a claim. None of them is a linguistic judgement.

| Claim | Instrument | Result |
|---|---|---|
| `عرض خاطف` is used for every flash-sale string, and the four retired renderings appear nowhere | `tests/Unit/Localisation/CommercialTerminologyTest` (derived from `en.json`'s own keys, not a list) | 15 offenders → 0 |
| No Arabic value renders a plan trial as a court trial (`محاكمة`) | same file, asserted over the **whole** file | 3 → 0 |
| Available balance and wallet balance are two distinct sentences | same file | held; now pinned |
| `Deduct Balance` is a deduction (`خصم`) and not a withdrawal (`سحب`) | same file | fixed |
| The malformed English `Customer successfully Add.` is gone from `app/` | same file, via the token scanner | fixed, 3 call sites |
| The concatenated key that could never resolve | `tests/Unit/Localisation/ConstantPrefixedTranslationKeyTest` | fixed; 7 such sites → 6 declared |
| Every Arabic value keeps the placeholders its English declares | `ArabicInventoryRatchetTest` (pre-existing) | green |
| The strings render on a real page, Arabic **RTL** and English **LTR**, `APP_DEBUG` **off** | `tests/Feature/Merchant/FlashSaleAndTrialWordingRenderTest` | green; `dir` asserted before any text |
| `:name` is substituted in the DOM, not printed | same file, on the real DataTable cell | green |
| The Flutter label matches the web's | `test/translations/balance_terminology_matches_web_test.dart` | green |

**No painted-contrast figure is reported.** This tree has no `node_modules`, so the project's `.cjs`
contrast harnesses could not run. What can be said instead, and is weaker on purpose: these changes
are text substitutions into elements that already existed with the classes they already had — no
colour, class or element changed — so the painted contrast of these surfaces is unchanged by
construction. That is not a measurement and is not offered as one.

---

## 5. Reviewer sign-off

| | |
|---|---|
| Reviewer's name | |
| Native variety (e.g. Syrian Arabic / MSA) | |
| Date | |
| Verdict on §2 and the Flutter row | ☐ all accepted ☐ accepted with the changes marked above |
| Verdict on the two questions in §3 | coupon: ………… · plan: ………… · customer: ………… |

**Until this table is filled in, `P03-D-03`'s Arabic limb is not accepted and must not be reported
as accepted.**
