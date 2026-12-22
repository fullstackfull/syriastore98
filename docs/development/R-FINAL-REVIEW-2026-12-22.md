# Final deep engineering review, adversarial audit & integration — R01–R12 (2026-12-22)

Owner directive: comprehensive final engineering + product review across the Store Syria ecosystem
(syriastore98 / StoreSyria_app98 / app-unlock), discover and FIX real defects, integrate completed
work. This document is the evidence record; it does not itself make a merge or release decision.

**Boundaries honoured:** no APP_KEY rotation, no incident #120 material, no history rewrite, no
production, no live financial transactions, no commercial activation/redistribution. Mandatory
human gates (H1 security, H2 financial) are NOT self-attested; blocked merges stay PR-ready.

## Integration performed (R11 foundation)
The Phase 07 App Builder + api/v1 work (`claude/phase07-app-builder`, 50 commits) and the Master
Plan line (`claude/focused-shannon-23zfkl`: MP verify sweep, Lynomia kill-switch fix, owner
decisions) were divergent off shared base `e6c1ae744`. Merged **non-destructively** (merge commit
`8505fd0e0`) after `git merge-tree` reported **zero conflicts** and `composer.lock` identical. The
integrated tree carries both; `php artisan` boots (Laravel 12.75); governance+appstudio+tenancy
units 320 passed. No history rewritten; nothing merged to `main`.

## Independent review workstreams (R02/R03/R04/R08) — four parallel agents

### R03 — adversarial tenancy / authorization (api/v1, App Studio, Lynomia): **CLEAN**
No new exploitable cross-tenant/authz defect. Verified: v1 store-from-slug + customer-from-principal
(`V1StoreContext`/`V1CustomerAuth`/`StorefrontCustomerResolver`, the `custom.auth` trap closed);
App Studio store-from-principal (`AdminApiStore::forPrincipal`, self-demotion-hardened via
`merchantTenantRoot`), no IDOR on export/project/draft/asset ids, download gated OFF by default +
hash-verified; Lynomia `EnsureStoreOwnsLink` + the kill-switch guard. One **pre-existing, not
introduced** latent note recorded: `StorefrontCustomerResolver` treats a Customer with
`store_id IS NULL` as valid for any store; documented that no first-party insert produces such a row
— flagged for the import-path watch, not a new finding.

### R04 — financial / commerce correctness: money paths well-hardened
Verified correct: `OrderTotalReconciler` (integer-minor-unit, rejects unrepresentable),
`ProductStockService` (cache-flushing `Model::query()` writes + atomic oversell gate),
`CouponRedemptionGuard` (locking reads matching the REPEATABLE-READ hazard), reward-point discount,
server-derived gateway charge amount, dup-submit guards. Findings:
- **F1 — POS `store()` does not clamp the cashier discount to the subtotal** → an inflated
  `product_price` is recorded on an over-discount (`PosController` :370/:629/:631/:676). **Disposition:
  H2-deferred, not autonomously fixed.** The in-code comment at :624-630 already records that
  clamping "changes what the till accepts at the counter" and defers it to the independent financial
  review. Clamping is an owner/H2 decision; recorded, not changed.
- **F2 — `ordersave()` lacks the `warnIfInconsistent` reconciler self-check `place_order()` has**
  (observability parity, warn-only). **Disposition: closed, nothing to add.** `ordersave()` works the
  product price out FROM the total (`OrderPriceComponents`), so the check could only repeat it.

### R02 — dead code / duplicate logic / hard-coded assumptions
- **Stripe 3-decimal minor-unit ×100 undercharge** → **FIXED** (see below).
- Asia/Kolkata timezone set process-globally (`Product.php`, `ProductVariant.php`, `helper.php`):
  the in-code comment records it as **deliberately preserved as its own future change** — a tracked
  deferral, not changed here.
- `created_by => 1`, `plan_id => '1'`, USD fallback duplication: known/compensated (UserPolicy fails
  closed on `created_by=1`; USD canonical in StoreWalletProvisioning). Recorded, not changed.
- Dead imports (`OrderCouponDetail` in ReportController:7, `CheckAbilities` in api.php:11) and four
  identical-middleware duplicate route registrations: harmless; recorded. No genuine
  silent-middleware-drop hazard found (negative result).

### R08 — api/v1 ↔ app-unlock adapter compatibility
- **#1 — COD checkout 500** (`place_order` read missing billing keys unconditionally) → **FIXED**
  (see below).
- **#2 — customer order-cancel could never succeed**: the v1 `orders/cancel` route reached the merchant's
  handler, which knows only a driver, the operator and the merchant, so every customer was told "Order not
  found." **Fixed** (GAP-V1-10): the door cancels the token's own pending order and puts the goods back.
- #3 phone-login UX, #4 coupon `code` vs `coupon_code` key (adapter falls back; cosmetic), #5
  `company_phone` → "null" string (cosmetic): recorded, not changed.

## Defects FIXED this session (REPRODUCE → FIX → TEST → REVIEW → COMMIT)

| # | Defect | Fix | Evidence | Commit |
|---|---|---|---|---|
| 1 | Lynomia kill switch did not inert the merchant proxy path for a stale link | fail-closed guard in `ProxiesToLynomia::proxy()` | `LynomiaCampaignInertWhileDisabledTest` 3/9 bite-checked; tenant-authz CLEAN; Feature/{Lynomia,Marketing} 1,853/0 | `06bc22237` |
| 2 | Stripe 3-decimal currencies undercharged 10× (×100 not ×1000) | `StripeMinorUnits` helper, line-neutral call-site edits | `StripeMinorUnitsTest` 6/21 bite-checked; Governance+Money 252 passed | `582cb9bbd` |
| 3 | `place_order` 500 + orphan order on a partial v1 billing_info | defensive `?? ''` on 8 billing reads (mirrors `ordersave`) | v1 suite + storefront place_order test 83/0 non-regression; `CheckoutWithIncompleteBillingTest`, which also found the next line | `8acb6723f` |
| 4 | The last piece of a product marked "notify customer" could not be bought without an e-mail in the address: error 500 | one copy of the address with the optional fields filled in, used by the whole handler | `CheckoutWithIncompleteBillingTest`, 3 of 3 fail on the old code | this branch |

All four are first-party, introduce no new financial semantics, and are line-neutral where they
touch heavily-cited files. Financial-adjacent changes (2, and the money surface generally) remain
subject to the H2 human review before any release.

## Recorded, owner/human-gated or deferred (NOT self-executed)
POS discount clamp (H2); timezone global-set (tracked separate change); null-`store_id` customer
(import-path watch); APP_KEY rotation / incident #120 / live payments / commercial activation /
merge of this branch to `main` (#144, #153 and #154 are in it since 2026-12-20) — all remain the owner's.

## Second round, same day: what several requests at once, and real files, still broke

Every defect below was reproduced first: on SQLite with the other request staged at the moment that
matters, and for the races also on MariaDB 10.11 with real parallel requests. Each fix has a test that
fails on the old code. The scripts are `verify-order-move-concurrency-`, `verify-reward-concurrency-`,
`verify-checkout-basket-once-`, `verify-transaction-aware-cache-` and
`verify-merchant-double-click-on-mysql.php`; the places that must stay locked are broken one by one by
`mutate-r08-lost-transactions-and-locks.py` and `mutate-r08-merchant-double-click.py`.

**Everything in this table touches money or stock and is on the list for the financial review (H2).**

| Area | What happened | What happens now |
|---|---|---|
| Orders | Two cancels at once put the goods back twice; a slower request undid a cancel; a deadlock was logged and the rest of the work went on without its transaction, so goods, commissions or points were lost | One change of an order at a time, decided on the stored row; a lost transaction is run again as a whole |
| Orders | A shopper could cancel a sale made at the till; a driver could cancel an order already given to somebody else | Both are refused |
| Manual and channel orders | A cancel returned nothing, because these lines spell the quantity differently | The goods go back |
| Refunds | Goods went back twice after a long wait; a guest's refund never put goods back at all; two payouts of one request were possible; a payout that could not be recorded invited a second one | Asked again inside the transaction; one payout at a time per order; a paid but unrecorded refund says so and is logged as critical |
| Rewards | Two orders of one shopper marked as paid at once paid two commissions; a commission was taken back twice; points were spent twice, and given for a cancelled order | One reward at a time per shopper |
| Checkout | The same basket became two orders with two payment methods; a failed checkout lost the basket; a refusal kept the stock | One order per basket, and everything is given back on a refusal |
| Coupons | The last use of a coupon went to several shoppers (web, WhatsApp, Telegram); a refused coupon was still named on the order and counted | The last use goes to one order; a refused coupon leaves no trace |
| Plans | Free or 100 % discounted plans did not count the coupon; twelve gateways always failed on a 100 % coupon; a used-up coupon silently charged the full price; Midtrans gave the plan before the payment; PayFast trusted a posted price; a payment could start while its return was switched off | One shared way to give a plan without a payment; the coupon is refused before anybody pays; what was already paid is still honoured |
| Plans | eSewa and Sofort gave a plan to anybody who opened the return address; Sofort asked for a hundredth of the price; a coupon was counted when the page opened, or not at all, or for another person's purchase; a transfer that was already rejected could be approved | Both are switched off until an operator turns them on and are checked like the others; a coupon counts once, when the purchase is complete; only a waiting transfer is approved |
| Plans | With PayPal, Paynow, PowerTranz and CinetPay a merchant paid for the cheap plan and came back with the address of the dear one; with MyFatoorah one payment did that again and again. A coupon in the address opened two gateways that are switched off, and a used-up coupon still gave its discount on Paystack and Khalti. Stripe cut the cents and asked too much or too little in currencies without two decimals | The plan and the coupon are the ones written down before paying, for that buyer, once (`PlanIsTheOneThatWasPaidForTest`) |
| Plan requests and bank transfers | A page elsewhere could open the operator's "approve" link in their name | Only from the panel itself (P1-SEC-104) |
| Plan requests and bank transfers | Accepted twice gave two periods and two paid orders; approved and rejected at once left a rejected order with a plan | Decided once |
| Store currency | A double click converted the prices and the wallet twice (100 USD became 16.9 billion SYP) | Converted once, together with the settings |
| Drivers | Assigning a driver twice wrote the commission twice, or replaced one already paid | One commission per order |
| Plan limits | Simultaneous requests went past the limit of stores, products and staff; a refused product kept its pictures and their bill | Counted while the account's row is held |
| Page cache | About one in ten simultaneous checkouts failed on the cache table, and 70 cache rows were locked by every one of them; now and then a request ended in an error 500 while its request limit was counted | The cache is cleared after the commit; 512 checkouts in 10 s instead of 179, none failed. A cache statement that loses a deadlock is sent again |

**Before the update goes live:** the table `plan_purchase_intents` must exist, because five more gateways now refuse to
start without it. `deployment/deploy.sh` creates it with the other migrations. A payment that is started before the update
and finished after it gives no plan by itself; it is in the log as "does not match a recorded purchase intent" with the
provider's reference, and PayPal takes no money for it.

App Builder (no money): forged picture sizes, unreadable or foreign Firebase files, unlimited archives,
builds and uploads, lost pictures and leftovers of killed workers are refused, limited or repaired. The
customer template now lives in `mobile/white-label` and App Builder builds from it.

## Buying: the customer app and the shop pages

A generated app could not complete a purchase. It can now, and the same run found faults that shoppers on the web had too.
All of it also belongs to the financial review (H2). What calls what is in `COMPATIBILITY-MATRIX-2026-12-22.md`.

| Where | What happened | Now |
|---|---|---|
| Customer app | A product with options could not be bought; the cents of an option's price were lost and its stock was always unknown; prices left out the tax and the flash sale | The option travels by its number, with its price and stock |
| Customer app | No way to choose a delivery method, no total from the server | The server gives a quote, the app shows it and sends the total it showed; a different total is refused and shown anew |
| Customer app | Lowering a quantity right after raising it did nothing; a quantity that is not there was half applied | The last wish counts; a refusal changes nothing |
| Customer app | Resetting a password was impossible; every message came in English; a request could wait for ever; a dark shop colour could not be read in dark mode; a coupon's percentage was shown as money | Fixed |
| Both | A coupon for one use could be used again; its limits were not looked at when the discount came to 0 | Refused |
| Both | Delivery was free when the method was missing, when the country was sent by name, or when somebody left the method out | An order that needs delivery needs a method of that store and that place |
| Both | Free delivery lost the minimum the merchant had set, when the method had a name of its own | The minimum counts |
| Shop pages | A signed-in shopper with a saved address was offered **no delivery method**; a guest was not offered the methods for the whole country; the list vanished when the basket was redrawn | Offered, and kept |
| Shop pages | Country, state and city were not checked together | Checked |
| WhatsApp and Telegram | A guest's order was written without the delivery charge | With it |

The purchase was made for real: a shop in MariaDB, a running Laravel, the app's own code, then a browser, signed in and as a
guest (`tests/Support/bin/run-customer-app-journey.php`). The one-page checkout of the bundled SkipCart module was not opened in a browser.

## Payment claims that any save wiped

In the setup the server uses, the cache is a table, and saving almost anything in any shop emptied all of it. With it went the
notes that keep a payment from being counted twice, payments waiting for their buyer to return, and the codes for resetting a
password, so a reset could fail for no visible reason. This was known (F194, D-28a) and waited for a change of the server's settings.
It is closed in the code now: `TransactionAwareDatabaseStore::KEPT` names what no emptying takes. Nothing has to be
set on the server; `MODEL_CACHE_STORE` stays an option for speed.

**Still open:** the counters of request limits are emptied like before, so the limits on signing in and on codes are weaker than
written. Making them last could lock out all shoppers at once if the live server stands behind a proxy, because the
application is not told which proxy to trust. Needs a look at the live server first.

## A checking tool that saw too much

The reader of the route files behind the contract checks also counted routes that are commented out. It skips comments now;
no client depended on such a route.

## Forms

Every form of the merchant and operator screens was listed. 117 of 184 explain their fields; 67 are listed with the reason why
not (one field, a search, a confirmation). The Arabic wording waits for a person's acceptance.

## Libraries

On 2026-12-16 notices were published for libraries this project uses, 47 in all and 12 of high severity, some in the parts that read
requests and write mails. Eleven were raised within their major version (Laravel 12.78). One notice of low
severity is left, `openai-php/client`; its fix changes how it is used. The old lock is one `git revert` away.

The new Laravel refuses a request that holds one name both as a text field and as a file. The text sanitiser (`XSS` middleware) wrote
every uploaded file back among the text fields, so identity papers, bank-transfer proofs, themes and add-ons all answered "failed to
upload". It now writes back text only. `TextSanitiserLeavesUploadsAloneTest` fails on the old line. Anyone updating the libraries
without this change would lose those uploads.

## Open doors of the server itself

No money moves here, but these are the first things to look at on the live site. Whether it is exposed today was
**not** tested from here, on purpose. The branch closes them; a server gets that only with the next update.

| Door | What was measured on a copy | On the branch |
|---|---|---|
| `/update/database` (P1-SEC-103) | One visit without signing in ran the migrations and the seeder and emptied the cache, which holds the claims that keep a payment from being counted twice. Without an operator account it made one with the password `1234` | Only the signed-in operator, and only from the button on the page |
| `/install` (P1-SEC-103) | On a server without the file `storage/installed`, a visitor could rewrite `.env` | Closed as soon as there are accounts |
| The web root | It is the repository itself, so `docs/` with the security notes, `CLAUDE.md`, `.env.<name>`, the test scripts and `deployment/` could be read, and some scripts run | Deny rules for Apache and nginx, checked on both with 82 requests |

Until then the web server should refuse `/update`, `/install` and the addresses in
`docs/security/p1-sec-40-nginx-deny.conf` (or `-apache-`). `deployment/check-server.sh` says what is still open.

`deployment/` was tried from an empty machine: installation, nightly backup, update, an update that breaks halfway
(the site stays in maintenance and the same command goes on), and a backup read back into an empty database.

## Screens (R06)

Every screen in the menus was opened by script and looked at: merchant 59, operator 34, and the shop pages of the three
themes, in Arabic and English, on a phone and on a computer, the shops and the merchant dashboard also dark.

| What was wrong | Now |
|---|---|
| **Saving the translation page lost words.** It sends more than 8,000 fields, PHP reads the first `max_input_vars` of them, and the file was replaced by what arrived | Only changed words are sent, and they are added to the file (`TranslationsAreNotLostOnSaveTest`; 4 of 5 cases fail on the old code) |
| **Dark mode hid the titles of the shops.** The title of every page, the slides of two home pages, header icons and logos were light on light or dark on dark. `auto` is the default, so this was every shopper whose phone is set to dark | Words on a picture keep the ink the picture was chosen for (`StorefrontDarkModeLayerTest`) |
| Texts that a theme brings with it were shown in English in an Arabic shop | Shown in the shopper's language, unless the merchant changed them (`ShippedThemeTextIsInTheShoppersLanguageTest`) |
| Tables had two sets of controls; many icon buttons had no name for a screen reader; about 40 Arabic words were wrong | Fixed |
| About 220 words in forms were typed past the translation: lists, field examples and tooltips, the checkout and the address book among them | In both languages; a test refuses the next one (`FirstPartyKeysAreDeclaredInBothFilesTest`) |

The slogans of the demo content stay English on purpose: a merchant replaces them.

## Decisions only the owner can take

1. **Points after a partial return.** Loyalty points stay on the balance when a shopper returns one item,
   although two pages say they are taken back. All points, the item's share, or leave it?
2. **Products added by staff** do not count against the plan (measured: 4 products on a plan for 1).
   Products added in the app never count against storage.
3. **Exchange rates are typed by the merchant.** Changing the currency there and back at another rate
   changes every price and the wallet (100 USD became 100,000 USD). Should the platform own the rates?
4. **A cancelled till sale** never returns its goods to stock, on any screen. Should it?
5. **Orders placed as a guest** become visible to whoever first registers that e-mail address, before it is
   confirmed. Only after confirmation instead?
6. **Store addresses.** Two accounts opening a store of the same name in the same instant can get one
   address. Only a unique index on `stores.slug` closes it, which is a production migration.
7. **Sofort.** Stripe has retired this payment method. Is it still wanted?
8. **A rejected bank transfer** does not give the merchant their coupon use back. Should it?
9. **A refused return still looks like a return** (`GAP-204`). When a merchant refuses a return, the order keeps the
   whole amount under "Return Price" and stands in the shopper's list of returned orders. Read in the code, not
   measured: such an order also counts as settled, so a later cash payment is not credited to the merchant. The fix is
   one condition; it is yours because it changes what merchants see.
10. **Google Analytics.** The merchant dashboard loads a fixed measurement ID (`resources/views/dashboard.blade.php`).
   Is that account yours? If not, it has to go.
11. **Links that decide about money.** Approving or rejecting a transfer, refunding, accepting a plan request, the trial,
   and giving a plan are links, not forms. They now work only when opened from the panel (P1-SEC-104). Turning them
   into forms is safer still. Should it be done?
12. **Buttons and slogans typed by a merchant** exist in one language only, also in a bilingual shop (`GAP-259`, H5).
13. **Pop-ups in dark mode are white sheets with dark fields.** That was decided in the design system and their colours fit it, so
   everything can be read, but it looks unfinished. Should they become dark?

## For the financial review, not changed

- Two refund requests on one partly returned order can each be paid the full value of the returned goods.
- Xendit is not told the currency of a plan. CyberSource reads a currency setting that is spelled wrong and always calls
  the test address. PowerTranz sends the name of its test server in a header, also in production.
- PayPal, Paynow, Powertranz, CinetPay and MyFatoorah are still opened with an amount of 0 for a 100 % coupon; they
  refuse it, so nothing is lost and no plan is given.
- The order of a plan shows the price of the plan at the return. If the operator changes the price while somebody is
  paying, the order shows the new one.
- `Utility::GetValueByName()` reads the settings of every store when no store is known; a test pins this.
- The vendored bundles for auctions, digital products and the spreadsheet import check the plan limit
  without holding the account's row.

- `SetNumber()` cuts the cents of a number that arrives as text (`GAP-1424`); callers in the purchase path pass numbers.
- A delivery method with a name of its own and no declared kind is free (I13, `GAP-262`), on the web and in the app alike.
- A web coupon that is worth nothing but opens free delivery is not counted as used.

## Where the work is

`fullstackfull/syriastore98#155` and `fullstackfull/StoreSyria_app98#14` are open and ready. What blocks them, and every other
branch, is in `INTEGRATION-MAP-2026-12-22.md`. Neither is merged.
