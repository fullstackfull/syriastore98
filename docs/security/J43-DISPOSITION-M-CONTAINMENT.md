# `J43` disposition `M` — the containment of the sixteen non-`LandingPage` vendored raw prints

**Written 2026-11-30 on `ws/pa-msites`. It closes the one thing
`docs/security/J43-DISPOSITION-M-CORRECTION.md` §4 explicitly left open.**

That document corrected `M`'s stated reason — *"renders only when the module is activated"*, which is
false, because `PackageServiceProvider::loadDynamicAddons()` has no `is_enable` predicate and
`LandingPage` and `LynomiaChat` resolve with `add_on_managers` empty — and it then said, in as many
words, what it had **not** established:

> It does not say the other 16 `M` sites (EMailBox, Helpdesk, Marketing, Campaigns, PDFVouchers,
> ProductAffiliate, ProductBarCode) are anonymously reachable. They were **not** measured here. What
> is measured is that the REASON given for all 65 is wrong; **each of those 16 needs its own
> containment statement, or none.**

This is those sixteen statements. **Fourteen are contained, each by a named mechanism. Two had no
containment at all, and both are fixed in the same change** — neither fix edits `packages/workdo/`.

The evidence is `tests/Feature/Security/VendoredModuleRawPrintContainmentTest`, **executed: 17 tests,
306 assertions, 0 failures (re-run 2026-12-01 after the forward merge)**, with a mutation group of
**11, all caught**. **Every
statement rests on a measurement, and the table says per cell which kind.** Eight of the sixteen are driven
through a real HTTP request — four of those by an existing executed test (`HelpdeskStoredXssTest`,
`AnonymousAdministrativeModuleRoutesTest`) rather than repeated here. The other eight are measured
from the resolved route table, the module's own schema after its migrations run, or a census over
`app/` and both view trees. **Four individual CELLS are read and not executed** and say so: the
EMailBox mailbox lookup, the PDFVouchers settings writer, the `store-row:` ownership rules (which
`RouteCensusGateTest` ratchets independently), and the anonymous reachability of the storefront
account pages (each of whose handlers carries its own recorded measurement of a guest 200).

---

## 1. The table

`W` is the writer, `R` is the reader. **"measured"** means a case in this change drove it (or, where
noted, an existing executed test does). **"read"** means it comes from reading the code, the
manifest or the schema, with nothing executed.

| # | site (module · view · expression) | who can WRITE the value | who can READ the output | anonymous reader? | real containment |
|---|---|---|---|---|---|
| 1 | **Campaigns** `superAdmin/campaigns.blade.php` · `$settings['product_campaign_heading']` | the platform **operator only** — `POST campaigns/campaigns-system-setup` (`settingmenuController::store()`) carries NO `auth` middleware and is rule `operator` in `App\Support\ModuleRouteManifest`, enforced by `ModuleAdministrativeRouteGuard` (`operator` falls to that guard's `default => false`, so only `isOperator()` passes). **measured** both ways by `AnonymousAdministrativeModuleRoutesTest::test_a_merchant_cannot_write_the_platform_landing_page_but_the_operator_can` | **anybody** — `GET /` (`HomeController::Landing()`, `Route::any('/')` with `setlocate` and nothing else) whenever `display_landing` is `on`, the seeded default. The module's own `ViewComposer` pushes this view into `landing-page::layouts.landingpage`'s `@stack('campaignsPage')`. **measured** | **yes** | **the WRITER, not the renderer** — identical to the 49 `LandingPage` sites. An authorization control over who may write platform content, **not** an escaping control; the escaping question stays open with the rest of `M` |
| 2 | **Campaigns** · same view · `$settings['product_campaign_description']` | as #1 | as #1 | **yes** | as #1 |
| 3 | **EMailBox** `mail/show.blade.php` · `$message->getHTMLBody(true)` | **any external e-mail sender** — the value is an IMAP message body, not a row this application writes | the **one merchant who configured those IMAP credentials**: `GET mail/view/{folder}/{id}` carries `Authenticate` + `PlanModuleCheck:EMailBox` (**measured** from the resolved route table), the handler requires `Manage Emailbox`, and the mailbox comes from `EmailboxCredentail::where('created_by', auth()->id())` (**read**) | no | **the reader, and only that**: no cross-tenant and no anonymous path. **The writer is NOT contained** — see §3 |
| 4 | **EMailBox** `mail/create.blade.php` · `$message->getHTMLBody(true)` | as #3 | as #3, on `GET emailbox/create/{id?}/{type?}` (**measured**), handler requires `Emailbox mail sent` | no | as #3 |
| 5 | **EMailBox** `mail/reply.blade.php` · `$message->getHTMLBody(true)` | as #3 | as #3, on `GET emailbox/mail/reply/{id}/{type}` (**measured**) | no | as #3 |
| 6 | **EMailBox** `mail/email_template.blade.php` · `$content` | the **merchant composing the message** (`emailbox.store` / `emailbox.reply.sent`, `Emailbox mail sent`) | **nobody in this application.** The view is the body of `ReplyMail` and `EmailsSendMail`, two `Mailable`s; its reader is the recipient's mail client. **measured** — a census over `app/`, both view trees and `packages/workdo/` finds the view named in exactly those two files and nowhere else | no | **it is not an application sink.** Author and sender are the same principal, and an HTML mail body is HTML by design |
| 7 | **Helpdesk** `helpdesk_ticket/show.blade.php` · `$ticket->description` | a merchant, their staff or the operator — `POST store-tickets` / `POST update-ticket/{ticketId}`, `auth` + `PlanModuleCheck:Helpdesk` (**read**; the ownership rules are `owner:helpdesk-ticket-row` / `-link` in the manifest) | `GET helpdesk-ticket-show/{ticketId}` declares no `auth`, but `ModuleAdministrativeRouteGuard` refuses a null `auth('web')` user and then applies `owner:helpdesk-ticket-link`. **measured** by `HelpdeskStoredXssTest::test_the_ticket_page_the_route_declares_without_auth_prints_it_cleaned_too` (anonymous → `/login`) | no | **the vendored print NEVER RENDERS.** `resources/views/vendor/helpdesk/helpdesk_ticket/show.blade.php` shadows it (P1-SEC-75) and prints through `RichText::clean()`; `loadViewsFrom()` puts `resources/views/vendor/<ns>` first. **measured** by `HelpdeskStoredXssTest::test_premise_the_override_is_what_the_module_resolves`, and the two files are pinned here |
| 8 | **Helpdesk** · same view · `$conversion->description` | as #7, plus `POST ticket-conversion-store/{ticketId}` | as #7 | no | as #7 |
| 9 | **Helpdesk** `helpdesk_ticket/ticket_reply.blade.php` · `$ticket->description` | as #7 | `GET ticket-reply/{ticketId}` (`auth` + plan) and `POST helpdesk-ticket/{ticketId}` (rule `owner:helpdesk-ticket`) | no | as #7, via `resources/views/vendor/helpdesk/helpdesk_ticket/ticket_reply.blade.php` |
| 10 | **Helpdesk** · same view · `$conversion->description` | as #8 | as #9 | no | as #7 |
| 11 | **Marketing** `appointments/add_note.blade.php` · `$appointment->note` | the same tenant's panel users — `POST appointment-note-store/{id?}`, `Authenticate` + `PlanModuleCheck:Marketing` (**measured**) and rule `store-row:appointment_deatails:id` (P1-SEC-87) | the same tenant's panel users — `GET appointment-note/{id?}`, same middleware (**measured**) and the same ownership rule | no | **within the tenant, both ends.** The sink is a `summernote` `<textarea>`: rich text by design, with the same principal class on both sides. The ownership rule is what keeps it to one tenant |
| 12 | **Marketing** `contacts/add_note.blade.php` · `$contact->note` | as #11 via `POST contact-note-store/{id?}`, rule `store-row:marketing_contacts:id` (P1-SEC-84) | as #11 via `GET contact-note/{id?}` (**measured**) | no | as #11 |
| 13 | **Marketing** `card/theme2/index.blade.php` · `$store->industry` | a signed-in merchant **or staff member** holding `Update Store Data`, which the module's own `PermissionTableSeeder` grants to the global `admin` role every merchant holds — `POST marketing/Store/update/{id}`, `Authenticate` + `PlanModuleCheck:Marketing` (**measured**). The writer's own ownership predicate is a **separate, withheld** finding — §4 | **anybody** — `GET cards/{slug}` (`Workdo\Marketing\app\Http\Controllers\StoreController::getcard()`), classified `storefront` in the manifest and resolving with no authentication middleware at all. **measured** | **yes** | **NONE as found. FIXED in this change** — `App\View\Composers\MarketingCardStoreText`. **Eighteen** of the other twenty card themes print this column with `{{ }}` and the remaining two (`theme4`, `theme8`) do not print it at all — measured per theme, as an exact map, by `test_theme2_is_the_only_card_theme_that_prints_the_sub_title_as_markup`; its editor is `Form::text('sub_title', …)`, so the raw print was an accident of one file. Re-dispositioned `M` → `E` |
| 14 | **PDFVouchers** `mail_setting/coupen_mail.blade.php` · `$data['content']` | the merchant, for **their own store** — `POST mail-settings` (rule `auth`), and `MailSetting::updateOrCreate(['store_id' => getCurrentStore()], …)` (**read**) | **nobody in this application.** The view is `CouponStatusMail`'s body; its reader is the coupon requester's mail client. **measured** by the same census as #6 | no | **it is not an application sink**, as #6 |
| 15 | **ProductAffiliate** `pages/tabs_view.blade.php` · `$setting->guideline` | **nobody — there is no writer and no column.** `affiliate_settings` has no `guideline` column after the module's own migrations run, the model's `$fillable` excludes it, and the string `guideline` occurs in **no other file** under `app/` or `packages/workdo/`. **measured**, all three | an anonymous visitor would reach the view: the module's `ViewComposer` pushes it into `front_end.pages.{account,order,address,support_ticket}`, and `order_list()`, `address()` and `support_ticket()` each render for a guest by design (**read** — each handler carries its own recorded measurement of a guest 200) | the view, yes | **the absence of a value.** `$setting->guideline` is always null, so the vendored `@if (isset($setting) && $setting->guideline)` in front of the print never fires. A column, a `$fillable` entry or a writer appearing anywhere fails the test that pins this |
| 16 | **ProductBarCode** `pages/qrcode.blade.php` · `DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)` | a merchant or staff member with the store settings screen — `POST barcode-settings`, rule `settings:store`; `barcode_color` is stored under a bare `required` validator while the screen offers a `<select>` of six colour names (**read**) | **anybody** — the **storefront cart**. `front_end/pages/cart-list.blade.php` includes `front_end/hooks/cart_table_body.blade.php`, which includes this view, and `POST {storeSlug}/cart-list-sidebar` answers an anonymous shopper with that markup. **measured** | **yes** | **NONE as found. FIXED in this change** — `App\Support\Html\SanitisedBarcode`. `Milon\Barcode\DNS1D::getBarcodeHTML()` interpolates `$color` into `style="background-color:…"` with no escaping; the subclass is bound over the package's `'DNS1D'` singleton and passes it through `RichText::cssColor()`. Re-dispositioned `M` → `E` |

**Totals: 2 anonymous-and-unfixed (now fixed) · 2 anonymous but operator-written · 2 outgoing mail
bodies · 4 shadowed by a host override · 2 within-tenant notes · 3 one-reader IMAP bodies · 1 dead
sink.**

---

## 2. The two that had no containment, and why each fix is where it is

**Both are the shape `J43` had already found three times**: one view printing raw what its siblings
print with `{{ }}`. The census's own four closed defects were two storefront themes printing a
shopper's review text raw while `greentic` escaped it, and `faq.blade.php` printing an answer raw
nine lines below an escaped question. Finding two more of exactly that shape inside `M` is the
argument for reading a disposition class rather than counting it.

### 13 · `stores.industry` on the public digital card

Measured before the fix: a request with **no session on any guard** to `GET cards/{slug}` answered
**HTTP 200** with `<img src=x onerror=…>` byte-for-byte out of `stores.industry`.

**EIGHTEEN of the twenty-one card themes print the same column with `{{ }}`, `theme2` is the only
one that prints it raw, and `theme4` and `theme8` do not print it at all.** This file first said
*"twenty"*, which was a count of files containing the string rather than a reading of how each one
prints it — four themes (`theme5`, `theme6`, `theme9`, `theme11`) open the echo on one line and name
the attribute on the next, so a per-line pattern misses them. The classification is now asserted as
an **exact map over all twenty-one themes**, so a theme that gains a raw print, or loses one, is a
red build rather than a sentence that has gone stale. The argument the figure carries — that
`theme2`'s raw print is an accident of one file and not a design decision — is unchanged by it.

**There are THREE renderers of that view, and the fix is keyed on the view for that reason.**
`Workdo\Marketing\app\Http\Controllers\StoreController::getcard()` serves the public `GET cards/{slug}`; `::cardpdf()` serves
`GET business/{slug}/get_card`, which is inside the module's own
`['auth', 'web', 'PlanModuleCheck:Marketing']` group, so it is not a second anonymous reader — but
it prints the same column from the same key, and a fix inside either handler would have covered one
of them.

The fix is a first-party **view composer** on `marketing::card.theme2.index`, the mechanism
`App\View\Composers\CampaignsTenantFilterScope` already established in this application for a
vendored module's own view, registered by name from `ViewServiceProvider`. It escapes with `e()` —
what `{{ }}` *is*, so the value is still shown and shown exactly as the eighteen siblings show it — on a
**clone** of the model, so the instance the controller holds is untouched.

**Why not an override view.** `resources/views/vendor/marketing/card/theme2/index.blade.php` is the
other sanctioned route (P1-SEC-75 uses it for Helpdesk), and it was rejected on a measurement: that
view is **1,991 lines** and holds **six other raw prints** — a merchant's custom JS, a custom HTML
block, a flashed message, a `json_encode` — so a verbatim copy would duplicate all six into
`resources/views` as six new census entries, **three of them in the `C` class the owner's J43
decision is still open on**, and would raise the headline figure the owner reads from 142 to 145 in
order to fix one line. A fix that inflates the number it is reported against is the wrong trade.

### 16 · `barcode_color` on the storefront cart

Measured before the fix: a stored `barcode_color` of `black;"></div><img src=x onerror=…><div
style="` reached an **anonymous** shopper's cart markup with the handler live. The colour is written
by a merchant for their own store; the readers are that store's shoppers, and the session cookies on
this single-domain platform are not store-scoped.

The fix escapes **where the markup is built**, which is the `ProductVariant::variantlist()`
precedent — the reason the two vendored `SkipCart` views that print it carry `E` and not `M`. The
builder is in a package, so it is replaced through the container: package providers register before
application providers, so `AppServiceProvider`'s `singleton('DNS1D', …)` is the binding that wins,
exactly as it already does for `larabug`, `shetabit-visitor` and the three Helpdesk DataTables. One
binding covers **both** call sites — this view and the merchant's own
`ProductBarCode\DataTables\ProductBarCodeData` `rawColumns` cell — which an override of the one view
would not.

`RichText::cssColor()` is the rule, the same one `StoreColour` and the Helpdesk category badges use.
All six colours the settings screen offers are CSS colour names, so an ordinary store sees no
change; a control case pins that.

---

### The correction self-review found, and it was on the CORRUPTION side

`SanitisedBarcode::getBarcodeSVG()` as written on 2026-11-30 passed `e($code)` **into** the
package's builder. Reading `Milon\Barcode\DNS1D::getBarcodeSVG()` rather than the diff showed why
that is wrong: it calls `setBarcode($code, $type)` **first** and prints the code into its `<text>`
element **last, from the same variable** — so a product code containing `&`, `<`, `>`, `"` or `'`
would have had the ESCAPED form encoded into its **bars**. A scanner would read a code the merchant
never entered, on a page that looks correct.

**Every escaping assertion passed with that version**, because the printed code is escaped either
way. The override now hands the parent the code unchanged and replaces only the one anchored needle
`>` + code + `</text>` in the output it gets back, and the test asserts the second half against the
**package's own class**: the `<rect>` bars must be byte-identical to what `new DNS1D()` builds for
the unescaped code. `test_the_svg_builder_escapes_the_printed_code_and_leaves_the_encoded_one_alone`,
with mutation 11 reverting it.

Nothing in this repository calls `getBarcodeSVG()` today, which is exactly why it needed the case:
there was no caller whose output would ever have shown it. It is recorded here because the task this
change belongs to is *"do not add a second corrupting filter"*, and this was one — on the data side
rather than the prose side.

---

## 3. What is measured and NOT fixed, and is the owner's

**The three EMailBox IMAP message bodies (#3–#5).** The writer is whoever e-mailed the mailbox, i.e.
anybody on the internet, and the body is printed raw in the mailbox owner's authenticated panel.
There is no cross-tenant and no anonymous reader: the credentials are keyed on
`created_by = auth()->id()`, so the only principal who can be served a given mailbox is the one who
configured it, behind `Authenticate`, `PlanModuleCheck:EMailBox` and `Manage Emailbox`.

It is reported rather than fixed because **rendering mail as HTML is the feature**: the three views
are small enough to override host-side, but `RichText::clean()` is an allowlist and would visibly
degrade every merchant's inbox. Whether this product wants a mail sanitiser, and which one, is the
same class of decision as `R` and `C` — the owner's, not engineering's.

**An adjacent availability defect at #16, measured while fixing it and deliberately not fixed.**
`barcode_type` is stored by the same writer under the same bare `required` rule, and
`DNS1D::setBarcode()`'s default arm sets its barcode array to `false`; the builder then indexes it,
Laravel promotes the warning, and **the storefront cart answers HTTP 500** — measured, with an
invalid type stored. It is strictly within one tenant (a merchant breaking their own store's cart)
and has no cross-principal effect, so it is not an escaping finding and a guard that silently drops
the barcode instead would be a product decision. Recorded in
`docs/security/P01-SECURITY-WORK-QUEUE.md`.

---

## 4. One finding is WITHHELD from this public repository

**S3, measured, not fixed, mechanism withheld** under the owner's publication decision of
2026-11-30 (*"publish after the fixes land, placeholders until then"*) — the same decision that keeps
`GAP-390`…`GAP-392` as placeholders.

What a reader here needs, and all they need: **one Marketing store-profile writer's ownership
predicate was read while establishing row #13's writer, and it is a separate authorization finding
rather than an escaping one.** It is in the P1-SEC-04 family (module routes and
`ModuleRouteManifest`), not in `J43`; closing it means a new rule kind in
`ModuleAdministrativeRouteGuard` with its own test matrix and its own independent review, and the
manifest's own docblock records a first attempt at a neighbouring rule locking merchants out of
their own screens. It was reported to the owner directly, outside this document, on 2026-11-30.

**It does not weaken row #13's statement.** The escaping fix there closes the sink for every writer,
whoever they turn out to be; what stays open is an integrity question about who may edit which
store's profile text.

---

## 5. What this does not claim

- It does not say the fourteen contained sites **escape**. They do not; they print typed text raw,
  and that is why they stay in the census at `M`. What is measured is the *containment* each one
  actually has, which is what the correction document asked for.
- It does not re-open the owner's J43 question. `M`, `R` and `C` still need one owner disposition
  between them, and `App\Http\Middleware\XSS`'s strip is untouched by this change.
- It does not measure the 49 `LandingPage` sites again — `J43-DISPOSITION-M-CORRECTION.md` did that,
  and this change leaves them exactly as it found them.
- Nothing here was run against production, and no migration is involved.

---

## 6. The census figure: before, after, and why it is a REDUCTION and not a lowered bar

`tests/Unit/Security/UnescapedOutputCensusTest` is the file whose figures move when this change
lands, so the move is stated here in full rather than left as a smaller number.

| | before (`f27cf1e8b`) | after | what moved |
|---|---|---|---|
| blocking sites (`C` + `M` + `R`) | **144** | **142** | the two fixed sites |
| `M` — a vendored module's own sink | **65** | **63** | both re-dispositioned |
| `E` — escaped where the value is built | **44** | **46** | both arrived here |
| `C`, `R`, `F`, `J`, `L`, `S`, `T`, `V` | 60, 19, 10, 30, 30, 15, 71, 34 | **identical** | nothing |
| inventory entries needing a disposition | **378** | **378** | **nothing — no entry was deleted** |
| raw-print sites measured | **2,357** | **2,357** | nothing |
| Blade files holding a raw print | **497** | **497** | nothing |

**The two sites, named, are the whole difference:**

1. `packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php :: $store->industry`
2. `packages/workdo/ProductBarCode/src/resources/views/pages/qrcode.blade.php :: DNS1D::getBarcodeHTML($code, $barcode_type, 1, 30, $barcode_color)`

**Why this cannot be a lowered bar, and it is a property of the test rather than a promise.** The
blocking figure is **computed from the inventory** — `array_sum(array_map('count', $blocking))` over
the entries whose disposition is marked blocking — and then compared with the literal `142`. So the
number cannot be lowered by editing it: lowering it alone reddens the comparison, and lowering the
inventory instead reddens `test_the_totals_this_file_states_are_the_measured_ones` (the inventory
size is asserted against the measured `378`) and `test_every_inventory_entry_is_still_a_raw_print`.
**Measured in that direction on 2026-12-01**: reverting the two entries from `E` to `M` while
leaving the figures alone fails **three** cases — the distribution map, the blocking set, and
*"every document that quotes the figure quotes the measured one"* (`142` against a measured `144`).
That is the same measurement `tests/Support/bin/mutate-j43-m-containment.py`'s mutation 8 makes from
the other side, where the containment test's premise case reads the inventory through reflection.

A third figure moved for a reason that is **not** this change: `Census::bladeFiles()` went
**1,358 → 1,359** when this branch was merged forward on 2026-12-01, because the dev branch added
`resources/views/components/ss/support-access-link.blade.php` (SUPPORT-004's entry point for the J30
consent screen). That file holds **zero** raw prints — checked, which is why `497`, `2,357`, `378`
and the whole distribution did not move with it. It is the second time a merge has moved that
figure, and the ratchet is what said so both times.

---

## 7. Evidence

| | |
|---|---|
| `tests/Feature/Security/VendoredModuleRawPrintContainmentTest` | **17 tests, 306 assertions** — 4 of them failing before the fixes. (This row read *"12 tests, 190 assertions"* while the branch was unverified, then *"295"*; re-measured by running it each time. Four cases were added on re-verification — the per-theme enumeration, the Arabic/RTL control, the merchant-prose control and the colour-form control — and on 2026-12-01 the merchant-prose case gained the **LTR premise** that makes it the other half of the Arabic case's `dir="rtl"`, which took 295 to 301. That premise was itself proved live: forcing `SITE_RTL` on for those three stores reddens it.) |
| `tests/Unit/Security/UnescapedOutputCensusTest` | **14 tests, 4,044 assertions** — the distribution moves `M` 65 → 63 and `E` 44 → 46, and the blocking figure 144 → 142 |
| `tests/Support/bin/mutate-j43-m-containment.py` | the mutation group for both fixes — **11 mutations, 11 caught**, with two honest histories. Mutation 9 (`strip_tags` in place of `e()`) **SURVIVED** the first run, because `strip_tags('5 < 10 & …')` returns that value unchanged, so the merchant-prose case was strengthened with two strip-sensitive values and the mutant is now caught. Mutation **11 is a revert of a real mistake in this change** — see §2's third sub-section |
| already executed, cited not repeated | `HelpdeskStoredXssTest` (the override is what the module resolves), `AnonymousAdministrativeModuleRoutesTest` (the Campaigns writer is operator-only) |
