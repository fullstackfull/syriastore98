# The 16-locale translation-quality pass — action labels

**2026-12-02 · lane `claude/wip3-i18n` · 72 values changed in 15 of the 16 locale files**

`CLAUDE.md` and `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §"what is not in this package" both
recorded this as "its own work" and cited two symptoms. Both were confirmed before anything was
changed: `ar.json`'s `Logout` was `إغلاق`, which is "Close", and `it.json`'s `Log Out` was
`Iscriviti`, which is "Sign up" — the opposite action. Neither was the extent of it.

This file records **what was measured, what was fixed, and what was deliberately left**. The
canonical table of corrected values lives in
`tests/Unit/Localisation/TranslationFileIntegrityTest`, not here, so that it cannot go stale: each
row carries the corrected value *and what the shipped value meant in English*, and the test fails
with that sentence if a later edit reintroduces one.

---

## 1. How they were found — three detectors, none of which needs the sixteen languages

These files are **key-is-English maps**, so every judgement below is anchored to the English key
rather than guessed from context. That is also what makes the detectors readable by somebody who
speaks none of the languages.

**(a) Cross-group collision.** One locale gives two English keys that mean *different actions* the
same translated string. Nineteen intent groups, defined by English key name; a collision is
reported only when one side is an *acting* group. **Found 8. Six were real defects**:

| locale | the shared string | it labelled |
|---|---|---|
| `it` | `Iscriviti` ("sign up") | `Log Out` **and** `Subscribe` |
| `ar` | `إغلاق` ("close") | `Logout` **and** `Close` |
| `ja` | `登録する` ("register") | `Sign In` **and** `Subscribe` |
| `tr` | `Etkinleştir` ("enable") | `Disable` **and** `Enable` |
| `tr` | `Çıkış` ("exit") | `Log Out` **and** `Checkout` |
| `he` | `סיום` ("end") | `Logout` **and** `Checkout` |

The other two are declared benign in the test **by name, with the reason** — `Submit` and `send`
are one verb in Arabic (`إرسال`) and Turkish (`Gönder`), and Arabic renders `Close`/`Closed` and
`Resolve`/`Resolved` on the same closing root deliberately, because resolving an incident closes
it. A count would have hidden which.

`tr` `Disable` = `Enable` is the worst shape in the set: the same word sat on the dropdown item
that **disables** a module and on the badge that says one **is** disabled, so a Turkish operator
clicking "Etkinleştir" on an enabled module disabled it.

**(b) Within-family divergence.** When a locale translates `Logout`, ` Log Out` and `Log out`
three different ways, at least two are wrong. This caught everything that collides with nothing —
which was the larger half:

```
nl  "Uitsluiten" = "exclude"            "Uitsluiting" = "exclusion"   (own Logout: "Uitloggen")
pt  "Desligar"   = "switch off / hang up"
pl  "Wycofać się"= "withdraw / retreat"
ru  "Выход из строя" -- the fixed idiom for equipment BREAKING DOWN
de  "Aussteigen" = "get out" (of a vehicle)   (own Log Out: "Abmelden")
he  "תצא מהקבוצה"= "leave the GROUP"
zh  "登录出" is not a word
```

**(c) Component consistency, for Arabic only.** For every compound control key containing `order`,
does the Arabic share a stem with `ar.json`'s own `Order` (`الطلب`)? **24 of 27 already correct.**
The scan's two false positives are the proof it works: "in the order they appear" really is
`بالترتيب`, the sequence sense, and both were left.

**What the detectors are keyed on, and why that shape.** A list of known-bad foreign words would be
the "dangerous-spellings list wearing a safe-set costume" `CLAUDE.md` warns about — always short by
the one nobody thought of, and unwritable for a language the reader does not speak. Each detector
instead enumerates the **safe** relation (two keys of the same intent may share a string; two keys
of different intents may not) and reports everything else.

**Which keys count as controls was measured, not assumed.** A census of
`resources/views/**` and `themes/**` for keys rendered inside `<button>`, an anchor carrying a
`btn`/`dropdown-item` class, an `aria-label`, a `title`, or a SweetAlert `confirmButtonText` found
**497** control-context keys. **130** of those name a destructive, authentication or money action in
English, and the **57** of *those* that carry a translation in three or more locales were read value
by value across all sixteen files — 57, not 130, because the remaining 73 are compounds only one or
two locales translate at all. A key no view renders on a control was never a priority.

---

## 2. What changed — 72 values, every one on a control that acts

Grouped as committed. The test holds the per-row detail.

**`7229f89fc` — 45 auth, operator and payment labels, 15 locales.** The logout family across
`partision/header.blade.php` (merchant admin), `layouts/navigation.blade.php`, the shopper account
page, and **all three storefront theme headers, where it is the `aria-label` of an icon-only link**
— so for an Italian screen-reader user the only name of the sign-out control was "Subscribe". Plus
`Sign In` (3 theme headers + the storefront login page), `Pay`/`pay` on the DPO, Authorize.net and
plan payment `<button>`s (`fr` "le salaire", `ja` "報酬", `nl` "loon", `pt` "remuneração", `da`
"løn" — the *noun* pay, as in wages), `Disable`/`Enable` on the operator module screens (`ja` said
"消去する", **"erase"**, on the item that disables a module), `Reject` on operator approvals and
withdrawal rejection (`he` said "דחוף", "urgent"), `No` on 59 confirm dialogs (`fr` said "Je ne
sais pas .", **"I don't know."**), `Login` (`fr` said "Nom de l' utilisateur", a *field* label), and
`Refund` on the plan-order refund control (`it` said "Rientro", "re-entry").

**`bd8d7fa50` — 19 shopper purchase labels, 10 locales.** "Cart" was machine-translated as the
wheeled thing, and each locale picked a different wrong vehicle: `tr` "Araba" and `fr` "Voiture"
(**car**), `nl` "Koets" (**horse-drawn carriage**), `he` "הוסף למסילה" (**add to the railway
track**), `es` "Carrito de viaje" (**luggage trolley**), `de` "Warenwagen" (**rail freight
wagon**). Plus the checkout page's own title: `de` "Auszahlung" (**payout** — money in the other
direction), `ru` "Выход" (exit), `es` "El registro" (the record), `zh` "检查" (**inspect**), and
`Proceed to Checkout` as "continue to the inspection" (`ru`) and "proceed to the exit" (`tr`).

**Every replacement in that commit is the locale's own word, lifted from a sibling key in the same
file.** `de.json`'s `Add to Cart` already said `Warenkorb`; `da.json`'s said `kurv`; `ja.json`'s
`Shopping Cart` already spelled `カート` correctly; `he.json`'s lowercase `Add to cart` already said
`הוסף לסל`. Each file contradicted itself and one half was right — which is what makes these safe
without a native speaker.

**`1da291754` — 7 Arabic labels.** Arabic is in far better shape than the other fifteen and the
measurement in §1(c) says so rather than the impression. The three order-family defects were
`أمر الإرجاع` ("the return **decree**" — `أمر` is an order as in a command), `النظام الكامل` ("the
complete **system**", on the shopper's final order button) and `ترتيب الرؤية` ("the **arrangement
of vision**", for `view order`). Plus `الخروج` / `إذهب إلى الخروج` ("the exit" / "**go to the
exit**") on the checkout page and the cart's primary button, `إرفاق الطلب` ("**attach** the
request") on the button that *accepts* a refund request, and `إغلاق إدخال المستخدم` ("close the
user **data entry**") on the control that ends impersonation.

**`6213cd827` — 1 Chinese label.** `Update` was `更新时间`, "update **time**" — a timestamp column
header, on 42 `<input type="submit">` buttons across the merchant admin's edit forms.

---

## 3. Missing Arabic keys — measured, and in better shape than feared

`__()` returns its own key when a translation is absent, so a missing Arabic key renders **English
on the Arabic page** and no status-code test sees it.

| question | count | disposition |
|---|---|---|
| keys in `en.json`, absent from `ar.json` | **35** | **all 35 are payment-gateway brand names**, removed deliberately by P2.5-SET-03 and pinned by `PaymentBrandNameTranslationTest`. Not a gap — a brand must not be translated, which is why `Stripe` stopped reading `الشريط` ("the ribbon"). |
| referenced first-party, absent from `ar.json` | 1,008 | of which **722 are LynomiaChat's**, which ships its **own** `en.json`/`ar.json` under `packages/workdo/LynomiaChat/src/resources/lang/` and is already ratcheted in both directions by `LynomiaTranslationCoverageTest`. Not a gap in `resources/lang/`. |
| referenced **only** by `resources/views`/`themes`/`app` and absent from **both** `en.json` and `ar.json` | **251** | **GAP-642 below.** 40 of the 251 are reached from a Blade view; the rest from `app/`. |

The 251 were **not** translated here. Translating 251 strings in one pass is the wholesale machine
translation this work exists to undo.

---

## 4. Deliberately left — gap rows

Recorded rather than guessed, per the standing rule that a plausible-looking wrong word is worse
than a known gap. None of these is a semantic inversion on an acting control; each says why.

**GAP-640 — "Order" renders as a sequence, a command or tidiness in 12 of 15 locales.** The bare
`Order` key (`order/grid.blade.php:9`, `order/index.blade.php:19`): `de` `Ordnung`, `es` `El
orden`, `fr` `Le commandement` ("the **commandment**"), `he` `סדר`, `ja` `順番` ("turn in a
queue"), `nl` `De orde`, `pl` `Porządek`, `ru` `Порядок`, `tr` `Düzen`, `zh` `顺序`, `pt`/`pt-br`
`Ordem`. **Arabic (`الطلب`), Danish (`Ordren`) and Italian (`Ordine`) are correct.** It propagates
to `Edit Order`, `Order Refund`, ` Return Order`, `Complete Order` and `view order` in those
locales — the same mistranslation Arabic's ` Return Order` had. **This is the largest remaining
class in the set and the one most worth a native speaker per locale.** It is the central noun of
the product, so a wrong choice here is wrong on every order screen; that is the reason it was not
swept by one reader in one pass.

**GAP-641 — the `Yes` and `No` confirm-dialog labels are film-subtitle lines in 12 locales** — every
one except Arabic, Japanese, Chinese and English. Counted, because "several" was wrong by three:
`da` "- Ja, det er jeg." / "Nej, det gør jeg ikke." ("- Yes, I am." / "No, I don't."), `es` "- Sí ,
es cierto .", `it` "- Sì , sì .", `nl` "- Ja, hoor.", `de` "Ja, das stimmt." / "Nein , nein .",
`pl` "Tak, proszę." / "Nie , nie .", `ru` "Да , конечно ." / "Нет , нет .", `pt`/`pt-br` "Sim ,
sim .", `he` "כן, כן.", and `fr` `Yes` = "Je suis d' accord ." (**"I agree ."**) — leading hyphens,
doubled words and sentence-final stops, on **60 first-party confirm dialogs**. The leading hyphen is
the giveaway about the corpus these came from. `tr` and `he` `No` carry only a trailing full stop
("Hayır.", "לא."), which is the mild end of the same defect. Left because each one still *means*
yes or no: this is register and formatting, not a wrong word. Arabic's two were already repaired by
P2.5-PKG-J, which is why `ar` is not in the list.

**GAP-642 — 251 first-party keys are in neither `en.json` nor `ar.json`**, so they render English
on the Arabic page. 40 are reached from a Blade view, 211 from `app/`. See §3. Needs a translation
commission, not a sweep; the English registry entries could be added non-destructively first, the
way `TranslationFileIntegrityTest`'s orphan count was discharged.

**GAP-643 — checkout-page strings that are unidiomatic rather than wrong.** `de` "Weiter zum
Auschecken" (`auschecken` is the *hotel* sense), `pl` "Kasę" (accusative where a heading wants the
nominative), `nl` "Aan de kassa ." and "Ga door naar de kassa ." (stray space-period), `he` "סיום"
("end") for `Checkout`. Each is intelligible; replacing them is a judgement about register.

**GAP-644 — two Japanese storefront purchase labels are ungrammatical.** `Pay Now` is "すぐ 払わ
せる", the **causative** — "make [someone] pay at once" — and `Buy Now` is "すぐ 買わ ね", which does
not parse; both carry inter-word spaces Japanese does not use. Left because the fix is a rewrite
rather than a word swap, and a wrong guess on a purchase button is the harm this pass is avoiding.

**GAP-645 — `es` `Approve` is "Aprobar el proyecto", "approve the *project*".** It invents an
object that does not exist on the order, withdrawal and module-review approve controls
(`finance/withdrawals.blade.php:169`, `order/grid.blade.php:232`, `module/review-detail.blade.php`'s
`<option value="approved">`). The module-review citation was a line number until 2026-12-05, when a
45-line insertion above it (MARKET-002's version and dependency rows) moved it onto an unrelated
`{{ $permission }}`; it is keyed on the symbol now, per CLAUDE.md §3 — a line citation goes stale on
any insertion above it and only the ones a TEST covers say so. Nothing asserts this one.
Left only because the replacement is a choice between `Aprobar` and `Aprobar la solicitud`, which
is a product-voice decision. **This is the strongest candidate for the next pass.**

**GAP-646 — `es` `Save` is "Salvar" while `es` `Save Changes` is "Guardar cambios".** `Salvar` is
the rescue sense. Left because `Guardar` vs `Salvar` is a live regional-variant debate in Spanish
software localisation, not a mistranslation.

**GAP-647 — first-person sentences on buttons, and nouns where imperatives belong.** `fr` `Cancel`
"Je vais annuler ." ("I am going to cancel ."), `fr` `Confirm` "Je confirme.", `fr` `Accept` "Je
l'accepte."; `nl` `Enable` "In staat stellen"; `de` `Delete` "Auslöschen" ("extinguish"); and the
whole `Update` family as a noun in eleven locales (`Aktualisierung`-shaped). Style across many
files; out of scope for a pass about words that say the wrong thing.

**GAP-648 — `ja` `Update` is "更新しました", the completed past** — "has been updated" — so the button
announces the result before it happens, on the same 42 submit buttons as the Chinese defect fixed
in `6213cd827`. The right verb in the wrong form. Also `zh` `No` = "没有" ("don't have") and `zh`
`Log Out` = "登录结束" ("login ended"): both intelligible, neither a different action.

---

## 5. Commands and exact results

```
php artisan test tests/Unit/Localisation/TranslationFileIntegrityTest.php
    41 passed (256 assertions)        # was 12 before this pass

php artisan test tests/Unit/Localisation
    94 passed (986 assertions)

php artisan test tests/Unit/Localisation tests/Unit/Ui
    1972 passed (18182 assertions), 0 failed, 111s
```

**The ratchets were written first and were confirmed to fail before the fix.** On the pre-fix tree
the collision detector reported the six rows in §1(a) and the value table reported all 34 of its
then-rows. After the fixes landed, reverting `it`.`Log Out` to `Iscriviti`, `tr`.`Disable` to
`Etkinleştir`, `tr`.`Add to Cart` to `Arabaya Ekle` and `he`.`Add to Cart` to `הוסף למסילה`
reddened them again, each naming the reason rather than printing a diff.

**`languageFileProvider` now reads the locale set from disk.** The valid-JSON, duplicate-key and
bare-`..` scans ran on `ar` and `en` alone and now run on all sixteen — measured safe before
extending, not assumed: all sixteen parse, all sixteen have **0** duplicate keys and **0** bare
double dots, and the fourteen new files carry 2,817 keys each against `ar`'s 5,598 and `en`'s
5,633, so the one-key-per-line premise the duplicate scan asserts holds for every one.
`test_the_provider_covers_every_shipped_locale` pins the set, keyed to
`resources/lang/language.json`: a file here with no entry there is unreachable from the language
switcher, and an entry there with no file here renders every string as its key.

**Every file was edited one value-line at a time** and re-parsed with `json.load` afterwards, which
asserted that the key *set* was unchanged and that exactly the intended keys moved. Never by eye:
the whole point of a 16-file pass is that the reader cannot proof-read the result.

## 6. What this pass is not

It is **not** a complete audit of sixteen languages, and no figure here should be read as one. It
is a pass over the **action labels on controls that act**, plus Arabic, with everything else
recorded above. Confidence was stated per language and the uncertain cases were left: Danish,
Polish, Hebrew, Japanese and Chinese replacements were taken from the locale's own file wherever a
sibling key supplied the word, and where none did, the row is in §4 rather than in the diff.
