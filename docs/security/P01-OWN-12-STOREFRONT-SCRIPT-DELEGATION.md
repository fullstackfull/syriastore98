# P01 — who may put script and style on every storefront page

**Issue:** #108 · **Task:** `P1-OWN-12` · **Status:** DECIDED by **D10**, and the decision is
**preserve**, which is the opposite of what this project had recommended. Nothing is narrowed. This
document is the other half of D10: *"document the delegation risk."*

> **D10, verbatim:** *"**JS/CSS**: **preserve** the existing delegation — any holder of
> `Manage Store Setting` may edit permitted store JS/CSS and analytics; **do not narrow it to the
> owner or invent a new mandatory permission**; but enforce tenant ownership and authentication,
> keep CSRF, prevent crossing into another merchant's or the operator's origin, no access to
> server-side secrets, and **document the delegation risk**."*

The project had put three options to the owner — (a) leave it, (b) require `Manage Setting` for
the four script-bearing names, (c) keep it and sanitise. **The answer is (a)**, with five
conditions. This document records what the delegation is, checks each condition against the code,
and states the residual plainly rather than softening it.

---

## 1. What is delegated

Four setting names, written from the Store Setting screen, are rendered **unescaped**:

| name | what it is |
|---|---|
| `storejs` | arbitrary JavaScript |
| `storecss` | arbitrary CSS |
| `google_analytic` | an analytics id, rendered into a script context |
| `fbpixel_code` | a pixel snippet |

**TWO OF THE FOUR NAMES REACH NO PAGE AT ALL, measured 2026-12-01 and stated here because it
narrows what is actually delegated.** `google_analytic` and `fbpixel_code` are validated and
stored, and the only storefront sites that print them are `front_end/jQueryRoute.blade.php`'s
`$google_analytic` and `$fbpixel_code` — view variables **no controller, composer or layout ever
sets**. Measured: both stored on a store, both absent from its rendered page, while `storejs` was
present on the same page. (`$pixelScript` on the storefront comes from the vendored `LandingPage`
and `Marketing` modules' own `pixels` tables, not from these settings.) So the live delegation is
`storejs` and `storecss`.

Rendered at — **by anchor, not by line number. This list carried four line citations until
2026-12-01 and every one of them was stale** (`jQueryRoute` was cited at 136-138 against a real
167-169, and the admin layout at 134/178 against 348/393), which is the drift CLAUDE.md records for
absolute line citations and the reason the convention is to cite the thing a grep can find. It also
named only four sites and **missed the six that actually run**:

| file | anchor | what it renders |
|---|---|---|
| `themes/stylique/views/front_end/layouts/app.blade.php` | `$storecss` | the visited store's CSS (`Setting::where('store_id', $store->id)`) |
| `themes/stylique/views/front_end/layouts/app.blade.php` | `$admin_js` | the visited store's JS |
| `themes/greentic/views/front_end/layouts/app.blade.php` | `$admin_css`, `$admin_js` | the visited store's CSS and JS |
| `themes/techzonix/views/front_end/layouts/app.blade.php` | `$admin_css`, `$admin_js` | the visited store's CSS and JS |
| `resources/views/layouts/app.blade.php` | `$setting['storecss']`, `$setting['storejs']` | the **admin** panel's own, sourced by `users.type` — see §2.3 |

Two further sites are **dead and deliberately left so**: `front_end/jQueryRoute.blade.php`'s
`@if(isset($storejs))` and the `resources/views` fallback layout's `{!! $storecss ?? '' !!}` read
view variables nothing sets. An unset variable renders nothing, which is the safe direction, and
`config('theme.active')` means no store reaches the fallback copy at all
(`StorefrontSeoMetaPerStoreTest` measured which copy serves which store). The site list is
ratcheted by `Own12ScriptDelegationConditionsTest::test_d10_c6_the_delegation_risk_document_exists_and_its_render_sites_resolve`,
which checks every anchor above against the file named beside it, so a moved render breaks a test
rather than rotting here.

`{!! !!}` is Blade's *unescaped* echo. These are not sanitised and are not meant to be — a store
script that was escaped would not run, which is the point of the field. The `xss` middleware strips
a handful of literal substrings and **is not a control**: it was never designed as one and must not
be cited as one.

**The storefront rendering includes the checkout page.** That is the whole of the risk and it is
stated first so it is not buried: a holder of `Manage Store Setting` can run JavaScript in the page
where a shopper types a card number.

---

## 2. The five conditions D10 attaches, each checked against the code

### 2.1 "enforce tenant ownership and authentication" — **holds**

`P1-SEC-27` made the three Store Setting writers require `Manage Store Setting`, which is what the
screen itself asks. A user holding **neither** `Manage Store Setting` nor `Manage Setting` can no
longer reach them at all. The writers key their rows by store, and `P1-PLT-07` (#110) closed the
re-stamping and shadowing of `created_by` on those writes.

### 2.2 "keep CSRF" — **holds, and it was nearly broken by a sibling control**

Every browser form posts `_token`. `GatewaySecretRedactor`'s pattern contains `token`, and the
baseline for a missing name is empty — so for one round the CSRF token itself counted as *"a change
to a secret"* and the **whole request was refused**. CSRF is off under the tests, so no earlier test
posted one and nothing caught it. `SettingsRestrictedWriteTest::test_an_honest_browser_post_with_a_csrf_token_still_saves_for_staff_holding_manage_store_setting`
exists because of that, and it is why this condition is listed as checked rather than assumed.

### 2.3 "prevent crossing into another merchant's or the operator's origin" — **DID NOT HOLD ON THE
STOREFRONT. Found 2026-12-01, fixed, and measured in both directions**

**This section used to say, in one sentence and with nothing behind it: "The storefront renders the
visited store's rows, so a merchant's script runs on their own storefront only." That was false for
every principal holding a panel session**, which is the condition this whole section exists to
check. What follows is what was measured, on all three installed themes.

The three theme layouts resolved the store with
`Utility::GetValueByName('storejs', getCurrentStore())`. `getCurrentStore()` reads `current_store`
off the **default (`web`) guard**; storefront routes are inside the `web` middleware group and the
session cookie path is `/`, so any merchant, staff member or operator with a live panel session is
a populated web-guard principal on **every** storefront request, including other merchants'.
`GetValueByName`'s own fallback to `getRouteStoreId()` fires only when `getCurrentStore()` is
**empty** — which is why an anonymous shopper was served correctly and the defect was invisible to
anyone who tested only one principal.

| viewer | page | `storejs` rendered |
|---|---|---|
| anonymous shopper | store B's | store B's — correct |
| shopper signed in on the `customers` guard | store B's | store B's — correct |
| **merchant A, holding a panel session** | store B's | **store A's, and store B's not at all** |
| **the operator, with merchant A's store selected** | store B's | **store A's, and store B's not at all** |

So one merchant's script ran inside a page served under another merchant's slug, and — the half
that matters for D10's wording — inside a page loaded by the **operator's** browser while the
operator held an operator session. The operator selects a merchant's store as a matter of course,
which is what makes `getCurrentStore()` answer with a merchant's store id for them.

**THE FIX, and it narrows nothing.** The three layouts now pass `$store->id` — the store the
storefront controller already resolved from the route slug, which every one of them already
dereferences for the PWA manifest — so the rendered script is a property of the **page**, not of
the viewer. Every `Manage Store Setting` holder still edits their own store's script and it still
runs on their own storefront. stylique carried **two** `storecss` sites, one already correct
(`Setting::where('store_id', $store->id)`) and one via `getCurrentStore()`; the second was deleted
rather than repaired, because repairing it would have rendered the same CSS twice.
`UnescapedOutputCensusTest` enumerates every `{!! !!}` site in both directions and is what required
that removal to be accounted for.

**The identical trap, avoided the identical way, is already on the record for the SEO meta tags**
(`StorefrontSeoMetaPerStoreTest`, whose docblock spells out the `getCurrentStore()` hazard and
passes `$store->id` for the same reason). This was the same defect in the two names that carry
executable script rather than metadata, and nothing had looked for it because this document said it
did not exist.

The **admin** layout is the one worth reading, because it renders the same two names unescaped and
chooses its source from `users.type` (the opening `@php` block of `resources/views/layouts/app.blade.php`, whose branch is `auth()->user()->type == 'admin'` — cited as `:1-8` until 2026-12-01, where a line range is the one citation shape CLAUDE.md §3 records going stale silently):

```php
if (auth()->user() && auth()->user()->type == 'admin') {
    $setting = getAdminAllSetting();        // the merchant's own rows
} else {
    $setting = getSuperAdminAllSetting();   // the OPERATOR's rows
}
```

- A **merchant** (`type === 'admin'`) sees their own script in their own admin. Their own origin.
- A **staff member** (`type` is the role name, not `'admin'`) and the **platform operator**
  (`type === 'super admin'`) both take the `else` branch and render the **operator's** rows.

So a merchant's script never reaches the operator's admin — **provided** `getSuperAdminAllSetting()`
cannot be made to return a merchant's row. It cannot: it is doubly scoped, to
`created_by = <the super admin's id>` **and** `store_id = <that user's current_store>`
(`app/Helper/helper.php`). `P1-SEC-11` and `P1-PLT-07` are what make that predicate trustworthy —
before them, a store-less read fell back to `created_by = 1` and a writer could re-stamp the row.

**A consequence of this that is not a defect but should be known:** a merchant's staff member does
**not** see their own merchant's `storejs` in the admin panel — they see the operator's. The admin
panel's script field is therefore effectively the operator's, not the merchant's, for every
principal except the merchant themselves.

### 2.4 "no access to server-side secrets" — **holds, on both halves**

The script runs in the **browser**. It has whatever the page has, which is the shopper's session
cookie for that storefront and anything the page already prints — not the server's configuration.
`withoutPageExposedCredentials()` (P1-SEC-22 (c)) and the restricted-name rule keep gateway secrets
and SMTP credentials out of the names a `Manage Store Setting` holder may write; a staff member
holding only that permission cannot write `MAIL_PASSWORD`, `stripe_secret_key` or `domains`.

### 2.5 "document the delegation risk" — **this document**

### 2.6 What each condition is verified BY

Prose is not a verification, which is how 2.3 came to be wrong for as long as it was. Every
condition above is now a property of the code with a named test behind it, in
`tests/Feature/Security/Own12ScriptDelegationConditionsTest` unless stated otherwise:

| condition | verified by |
|---|---|
| tenant ownership | `test_d10_c1_the_script_write_takes_its_store_from_the_session_and_never_from_the_request` (merchant A posts `storejs` naming store B in four request keys; the row lands on A and B's is untouched, read through `withoutGlobalScopes()`) and `test_d10_c1_every_setting_write_files_its_row_under_the_session_store` (every `Setting::putForStore()` in `ThemeSettings` passes `getCurrentStore()`, read by walking the call's parentheses) |
| authentication | `test_d10_c2_the_script_writer_route_is_behind_the_auth_middleware` (the route's **gathered** middleware), `test_d10_c2_the_handlers_own_predicate_refuses_an_unauthenticated_principal` (the predicate called directly, because a handler check behind an authenticating middleware is invisible to an HTTP test) and `test_d10_c2_an_unauthenticated_post_writes_nothing_and_is_sent_to_the_login_screen` (keyed on the **landed path**, since the handler's own refusal is also a 302) |
| CSRF | `test_d10_c3_every_store_setting_writer_route_carries_the_csrf_middleware`, over all four Store Setting writers. Asserted as the route's gathered middleware and **not** by posting without a token, because `ValidateCsrfToken::handle()` self-disables under `runningUnitTests()` — no test in this suite can be refused for a missing token. The other direction, that a real `_token` still saves, is `SettingsRestrictedWriteTest::test_an_honest_browser_post_with_a_csrf_token_still_saves_for_staff_holding_manage_store_setting` |
| no crossing into another origin | `test_d10_c4_each_stores_own_script_renders_on_its_own_storefront`, `..._a_merchant_browsing_another_store_carries_only_that_stores_script`, `..._the_operator_browsing_a_storefront_carries_only_that_stores_script` (all three per installed theme), `..._a_signed_in_shopper_of_one_store_sees_only_the_visited_stores_script`, `..._a_merchants_script_never_reaches_the_operators_settings_bag` (both directions) and `..._every_storefront_read_of_the_four_names_passes_the_pages_store` (a comment-stripped census over every storefront Blade view under `themes/*/views/front_end` and `resources/views/front_end`, read by a RECURSIVE WALK and not a `glob()` pattern, so a fourth installed theme is covered without being driven). **That census replaced a dangerous-spellings version**, which required the pattern `GetValueByName('<name>', getCurrentStore()` and so missed three worse spellings an independent review named: a ONE-ARGUMENT call (the helper then defaults to `getCurrentStore() ?: getRouteStoreId()` internally — and `resources/views/front_end/common/checkout/checkout_js.blade.php`'s `GetValueByName('payfast_mode')` already writes that shape for another setting, so it is in use here), the sibling `GetValByName` with one argument (strictly worse: no route fallback), and a store read off the authenticated user. It now enumerates the SAFE shape — the second argument must be `$store->id` — so an unthought-of spelling is a violation by default, and it carries its own fixture because a census with no fixture is satisfied by its own blindness. **AND INVERTING THE SAFE SET WAS HALF THE JOB: a safe-set census has TWO AXES, what counts as safe and how the thing is RECOGNISED, and the reader was still a dangerous-spellings list.** Four more corrections, each measured 2026-12-01: PHP's `glob()` has no `**` (it is one path segment), so the file set was **125** views against a real **132** and the seven it lost at depth 2 include `common/checkout/checkout_js.blade.php`, the file cited two sentences above; the call was matched on one spelling, although PHP method names are case-insensitive and whitespace before the parenthesis is legal; a call whose name argument is not a quoted literal was SKIPPED rather than reported, so a `foreach` over the four names would have been invisible; and **a third spelling is in USE and was outside the census entirely** — stylique reads `storecss` through no helper at all, `Setting::where('store_id', $store->id)->where('name', 'storecss')`, which a helper-only reader cannot tell from the same query keyed on `getCurrentStore()`. The fix's own first failure was the opposite direction, reporting an HTML `class="storejs"` attribute, so the view's markup is removed and only its PHP regions are read. Fixture: 12 must-report call shapes, 5 must-pass, 3 unresolvable, 4 direct-query must-report, 2 must-pass, 6 markup controls; mutations `L8`–`L16`, nine, all caught |
| no server-side secrets | `test_d10_c5_a_script_write_cannot_carry_a_change_to_a_secret_name` (all-or-nothing: the secret is refused and the script is not saved either) and `test_d10_c5_the_storefront_page_that_carries_the_script_carries_no_stored_secret` |
| documented delegation risk | this document, ratcheted by `test_d10_c6_the_delegation_risk_document_exists_and_its_render_sites_resolve` |

And one premise case, `test_d10_premise_the_delegation_is_still_in_force`, so that none of the above
can pass vacuously against a delegation somebody has narrowed — which is the one thing D10 forbids.

---

## 3. The residual, stated without softening

A holder of `Manage Store Setting` — a store-manager role, not the merchant — can place JavaScript
on every page of that store's storefront, **including the checkout page**. The outcomes available to
such a script are the ordinary ones for script on a payment page:

- read what a shopper types into the checkout form, card fields included, before it is submitted;
- post it anywhere;
- rewrite the form's destination;
- read the shopper's session cookie for that storefront, unless it is `HttpOnly` (session cookies
  are; anything the page writes in JavaScript is not);
- persist across every page view until the setting is changed back.

**This is the "redirect a merchant's card payments" outcome by another route**, and preserving the
delegation does not reduce it. D10 accepts that risk deliberately in exchange for not breaking a
delegation merchants rely on; this document exists so the acceptance is on the record and is not
later mistaken for an oversight.

**What reduces it, and none of it is in this phase:** an allow-list or CSP on the storefront
response, a review step before a script takes effect, or an audit record of who changed these four
names and when. Each is a product change, not a tightening of a permission, and D10's instruction
not to "invent a new mandatory permission" rules out the cheap version.

---

## 4. The test that pins today's behaviour

`tests/Feature/Security/SettingsRestrictedWriteTest::test_script_bearing_names_remain_open_to_manage_store_setting_holders_pending_the_owner_decision`

It posts `storejs` and `storecss` as a `Manage Store Setting` holder and asserts both are stored.
**Its name is now wrong in one word** — nothing is "pending" any more, D10 decided it — and the
test's docblock is updated to cite D10 rather than an open question. The assertion itself is
unchanged, because the behaviour it pins is the behaviour D10 preserves.

It fails the day someone narrows the delegation, which is exactly when a reader should be sent back
to D10.

---

## 5. What was NOT done, and why

- **Not narrowed to `Manage Setting`.** D10 forbids it in terms.
- **Not sanitised or allow-listed.** D10 lists option (c) among what it preserves against; and a
  sanitiser that let real analytics snippets through while stopping a hostile one is not a
  thing this phase can build or verify.
- **No new permission invented.** D10 forbids it, and this codebase has independent reason to
  agree: a permission with no seeded row can be held by no role, so gating on one is a permanent
  403 for every principal including the operator — the lockout `App\Http\Middleware\FinancePermission`
  records having been caused once already.
