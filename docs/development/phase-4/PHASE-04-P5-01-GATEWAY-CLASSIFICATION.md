# P4-5 / `P04-P5-01` — the gateway classification table

*Produced 2026-11-25 by reading and executing this repository's own code. Every count below was
measured by a script over comment-stripped source, never copied from another document; where an
existing document disagrees, the disagreement is recorded in §8 rather than quietly reconciled.
Ratcheted in both directions by `tests/Feature/Commerce/GatewayClassificationInventoryTest.php`
(§7), so a new payment type with no row here, and a row here for a payment type that no longer
exists, each fail CI.*

**The requirement, verbatim** (`docs/development/phase-4/PHASE-04-EXECUTION-PLAN.md` §6 P4-5, as
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` quotes it):

> the ~30 gateway controllers as a table: which verify server-side, which check amount, which have
> replay guards, which are covered by existing `Gateway*` tests … every gateway classified; none
> marked verified without evidence; gateways needing external credentials marked EXTERNALLY BLOCKED

`GAP-136`'s next action adds the sentence that decides the shape of this document: *"marking
credential-dependent gateways EXTERNALLY BLOCKED rather than untested."* **"Untested" reads as
negligence. "Externally blocked" is the honest status for a gateway whose verification needs a
provider credential nobody in this project has.** Getting that split right per gateway is the work,
and §4 states exactly which rows earn which term and why.

---

## 1. The measured count — the row's "~45" replaced

| what | count | where it was measured |
|---|---|---|
| distinct payment-type identifiers (case-folded) | **57** | union of the four first-party registries below, plus the two stored literals |
| of those, **gateway** identifiers | **50** | every identifier that names an external payment provider |
| distinct external **providers** behind those 50 | **48** | 50 minus the two providers this codebase spells twice (§2.1) |
| identifiers that are **not** a gateway | **7** | `cod`, `bank_transfer`, `whatsapp`, `telegram`, `other_payment`, `pos`, `lottery product` |

So the register's "~45 payment types" should read **57 payment-type identifiers, 50 of them
gateways, naming 48 distinct providers**. The 48 agrees with
`docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §1 ("48 external payment providers are
integrated"), which arrived at it from the other direction (52 accepted types minus four
non-providers) — two independent derivations of the same number.

### 1.1 Where the 57 come from, and the three-way agreement that confirms it

Four first-party registries, each read with PHP's own tokenizer so that **no comment can satisfy or
break the census** (`CLAUDE.md` §3; this codebase has been bitten at least five times):

| registry | count | file | what it governs |
|---|---|---|---|
| `PaymentSettingController::getPaymentGateways()` | **52** `id`s | `app/Http/Controllers/PaymentSettingController.php:630` | the admin settings screen; the `is_<x>_enabled` row and the credential fields; what the two manual-order writers store |
| `Setting::paymentList($slug)` | **53** `name`s | `app/Models/Setting.php:84` | the storefront checkout's offered list; what the checkout posts |
| `PaymentController::getValidPaymentTypes()` | **52** | `app/Http/Controllers/PaymentController.php:2584` | which posted `payment_type` values the checkout accepts at all |
| `PaymentService::process()` | **52** `case` arms | `app/Services/PaymentService.php:379` | the dispatch; an arm per provider plus the `default` refusal |

Case-folded, their union is **55**. The two values live code stores and no registry offers —
`'POS'` (`app/Http/Controllers/PosController.php:330`) and `'Lottery Product'` (vendored,
`packages/workdo/LotteryPrizes/.../LotteryResultController.php:135`) — bring it to **57**.

**The independent confirmation.** `App\Payments\PaymentTypeLabel::known()` is built from a
*different* source (hand-mirrored label maps written for F150) and answers **57**. Set-differenced
against the union above, **both directions are empty**. Two separately-maintained enumerations of
this vocabulary agree exactly, which is the strongest evidence available that the population is
complete. The ratchet in §7 asserts all three against each other.

---

## 2. How to read the table

### 2.1 Two providers are spelled twice, deliberately

`dpo` / `dpopay` and `senagepay` / `senangpay` are **one provider each**, under two spellings that
different registries use: `Setting::paymentList()` says `DPO` and `SenagePay`,
`getPaymentGateways()` says `dpopay` and `Senangpay`. Both spellings reach
`orders.payment_type` — `PaymentService` branches on `case 'DPO':` and stores
`$requests_data['payment_type']` verbatim — so both get a row. `PaymentTypeLabel`'s own docblock
records that dropping either would turn a stored row into a dash, and that which one is the typo is
an open question for the owner. **They are rows, not providers:** 50 gateway rows, 48 providers.

### 2.2 The return class — where the order is actually written

Taken from `P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §1's taxonomy and **re-measured here**, because
the class decides what a verification would have to be attached to:

| class | what happens on the way back | measured | how it was measured |
|---|---|---|---|
| **A** | the provider's own controller takes the return, judges the payment its own way, then `redirect()->route('store.payment.status', …)` into the generic writer | **11 rows / 9 controllers** | comment-stripped scan of `app/Http/Controllers/*.php` for `store.payment.status` |
| **B** | `PaymentService` handed the provider `route('store.payment.status', …)` directly, so the browser or the gateway lands on the generic writer with no gateway-owned code in between | **32 rows** | the remainder |
| **C** | the gateway returns to a handler that reads the stored checkout state and writes the order itself | **7 rows** | the files containing `storedCheckoutState(` — `AuthorizeNet`, `CinetPay`, `Easebuzz`, `Khalti`, `NMI`, `PaiementPro`, `PaymentController` |
| **D** | no gateway: `cod`, `bank_transfer`, `whatsapp`, `telegram` | **4 rows** | — |
| **—** | not a storefront checkout choice at all | **3 rows** | `other_payment` (`Models/Setting.php:124` hard-codes `status = 'off'` and `getValidPaymentTypes()` refuses it), `pos`, `lottery product` |

11 + 32 + 7 + 4 + 3 = **57**.

### 2.3 The one control that decides almost every row

There is **no per-gateway verification** on the storefront order arm. There is one central control:

```
app/Services/PaymentVerificationService.php:339
    if ($verification === null) { … return self::STATUS_PENDING; }
```

A gateway order is recorded `Paid` only if some code path called `recordVerification()` for that
payment type in the same session, bound to the same checkout nonce. **Comment-stripped, `app/`
contains exactly six `recordVerification()` call sites, naming five payment types:**

| site | type |
|---|---|
| `app/Http/Controllers/PaymentController.php:733` | `paymera` |
| `app/Http/Controllers/PaymentController.php:1689` | `paymera` |
| `app/Http/Controllers/NMIPayController.php:366` | `nmi` |
| `KhaltiPaymnetController::getOrderPaymentStatus()` → `recordVerification(` | `khalti` |
| `app/Http/Controllers/AuthorizeNetPaymnetController.php:1216` | `authorizenet` |
| `PaymentController::paypalCaptureOutcome()` → `recordVerification(` | `paypal` (**sandbox only** — §4.6) |

**THE SIXTH ARRIVED 2026-12-14 (`GAP-483`) AND IT IS THE FIRST ONE THAT IS CONDITIONAL.** The
storefront PayPal leg created a PayPal order with `intent: CAPTURE` and never captured it, so the
shopper was never charged; the capture is now taken, and its verdict recorded, **when and only when
the store's own `paypal_mode` setting is `sandbox`**. A live store reaches no capture at all, which
is the owner's ruling (*"Complete PayPal capture safely in sandbox; keep unverified production
payment functionality disabled"*) and is why §4.6 states the row's limit in the same breath as its
term. It is keyed by METHOD, like Khalti's and for the same reason.

**ONE CELL OF THE TABLE ABOVE IS KEYED ON A METHOD AND THE OTHER FOUR ARE NOT, AND THAT IS DELIBERATE RATHER THAN SLOPPY.** `KhaltiPaymnetController.php:1065` went stale on 2026-12-02 when the plan rail in the same class took `GuardsPlanActivation`'s replay guard (`GAP-440`): the call moved to `:1125`, same file, same call, same payment type. Nothing caught it — `GatewayClassificationInventoryTest` asserts the SITE COUNT (five) and the TYPE SET, never the line numbers in this table — so it would have sent the next reader to the wrong place to verify a true statement, which `CLAUDE.md` names as worse than a wrong statement. It is CONVERTED rather than re-pointed, per that file's convention (*"cite the METHOD, not the line"*); the other four are left alone because converting a cell nobody has broken is wasted risk, and they will be converted by whoever next breaks one.

Everything else resolves to `Pending`. That is a deliberate owner decision (Phase 01 final execution
directive, quoted at `PaymentVerificationService.php:50-60`), **not** a verification. The order is
still written, so a charged customer has a record — which is the other half of the same decision.

### 2.4 The classification terms

| term | means | members |
|---|---|---|
| **VERIFIED** | a capture-verification path exists for this type **and** a test drives that path to a `Paid` order | 4 |
| **GUARDED, UNVERIFIED** | a verification path exists, no test reaches it, and nothing external prevents one | **0** |
| **EXTERNALLY BLOCKED** | a verification path exists but cannot be driven without a provider credential or sandbox | 1 |
| **RETIRED** | `App\Payments\RetiredGateways` already answers for it; the provider cannot be offered | 2 |
| **NO VERIFICATION PATH** | no `recordVerification()` path names this type, so nothing establishes that money moved | **43** |
| **NO GATEWAY** | not a gateway at all: COD, an offline arrangement, a relay, or a stored literal | 7 |

**`GUARDED, UNVERIFIED` has zero members, and that is a measurement, not an oversight.** All five
types with a verification path are accounted for: four are driven by tests, and the fifth
(`authorizenet`) cannot be driven as the code stands. The term is kept in the table's vocabulary and
asserted by the ratchet precisely so that the *next* gateway to gain a verification path without a
test lands in it visibly instead of being filed as verified.

**A sixth term was added, and this is the disclosure.** `GAP-136` names five. `NO VERIFICATION PATH`
is literally true of `cod` — nothing verifies a capture — but it reads as "a gateway whose capture
goes unchecked", which `cod` is not. Forcing seven non-gateway rows into that term would make the
most important number in this document (43) wrong by seven and would describe cash in a courier's
hand as an unverified gateway capture. `NO GATEWAY` keeps the five gateway terms exact.

---

## 3. THE TABLE

Column notes, so nothing here is read as more than it is:

- **what decides it** — the **member** that produces this row's classification, written
  ``Class::method()`` → ``the code fragment in it that carries the claim`` (a class constant is cited
  on its own, since it IS its anchor). For the five types with a verification path the anchor is the
  `recordVerification()` call; for the retired two it is the list; for every other gateway it is the
  central `$verification === null` branch, because that is genuinely where the decision is made.
  **These were `file:line` citations until 2026-12-02 and the key was changed, not corrected** —
  see §7.1 for why and for what the new key still fails on.
- **amount reconciled** — whether the captured amount is compared against the order total, i.e.
  membership of `PaymentVerificationService::ENFORCED_PAYMENT_TYPES`
  (`app/Services/PaymentVerificationService.php:65`).
- **replay claim** — the **member and anchor** of the claim that stops one payment producing two
  orders for *this* row's writer. Class A and B share the generic writer's
  `claimGatewayReturn($request, 'storefront-return', …)`; class C each have their own; `cod` and
  `bank_transfer` are claimed on the way *out* of the checkout by `processOrder`'s basket-fingerprint
  `Cache::add` (P4-F018's fix), not by a gateway-return claim, because there is no gateway return.
- **own check on the order return** — whether the gateway's own code asks the provider anything on
  the storefront return, written ``Class::method()`` → ``the fragment that does the asking`` and
  then one of exactly **three** qualifications: `(provider call, answer discarded)`,
  `(provider call, answer refuses)` or `(request field only)`. Several gateways do ask.
  **None of them records the answer** — the ratchet asserts that the cited member contains no
  `recordVerification(` at all, which is what makes "answer discarded" a measured statement rather
  than a turn of phrase — so the order is `Pending` either way.
  **THE THIRD QUALIFICATION ARRIVED ON 2026-12-02 WITH ONE ROW IN IT, AND IT IS A DIFFERENT CLAIM
  FROM THE OTHER TWO.** `tap`'s storefront arm now REFUSES the return when the provider does not
  answer `CAPTURED` (`GAP-1182`), so its answer is neither discarded nor a request field — but it
  still records nothing, so the row stays `NO VERIFICATION PATH`. Reading those two facts together
  is the point of a separate word: the arm went from *no control at all* (`isset($request->tap_id)`,
  which a shopper defeated by deleting a query parameter) to *a real refusal with no PAID half*. **These 14 cells were `file.php:line` until 2026-12-02 and FOUR of the twelve distinct
  citations were already pointing at the wrong thing**; see §7.3.
- **test** — the test that drives the classification. For a `VERIFIED` row it is a test that reaches
  a `Paid` order; for the rest it is the test that pins the `Pending` outcome. A cell naming a
  *particular* case writes it as ``<Class>::<test_case>()``; a cell naming a class alone means the
  whole class is the evidence (the 47 `UnverifiedGatewayStaysPendingTest` rows are one
  provider-driven case over every unverified gateway). **Seven of these were `Class:line` until
  2026-12-02** — see §7.2.
- **verification blocker** — what a stronger status would require. `first-party` means **no
  credential is needed**: the provider is already being asked and the answer is thrown away, so the
  work is ours. Otherwise the provider's own verify/status endpoint plus the settings keys named,
  whose exact list per provider is `P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §4.

| # | payment type | kind | class | classification | what decides it (member → anchor) | amount reconciled | replay claim (member → anchor) | own check on the order return (member → anchor) | test (class, or case) | verification blocker |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | `aamarpay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `aamarpay` keys |
| 2 | `authorizenet` | gateway | C | EXTERNALLY BLOCKED | `AuthorizeNetPaymnetController::getOrderPaymentStatus()` → `recordVerification(` | no | `AuthorizeNetPaymnetController::getOrderPaymentStatus()` → `claimGatewayReturn($request, 'authorizenet'` | — | AuthorizeNetCredentialFailureTest (refusal only) | sandbox authorizenet_login_id + authorizenet_transaction_key (E2) |
| 3 | `bank_transfer` | offline | D | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `OFFLINE_PAYMENT_TYPES` | no | `PaymentController::processOrder()` → `Cache::add(` | — | `PaymentStatusDerivationTest::test_offline_and_unseamed_payment_types_keep_their_behaviour()` | — |
| 4 | `benefit` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `benefit` keys |
| 5 | `braintree` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `BraintreeController::storeGetBraintreeStatus()` → `$gateway->transaction()->sale(` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 6 | `cashfree` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `cashfree` keys |
| 7 | `cinetpay` | gateway | C | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `CinetPayController::getProductStatus()` → `claimGatewayReturn($request, 'cinetpay'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `cinetpay` keys |
| 8 | `cod` | cash on delivery | D | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `isCashOnDelivery($type)` | no | `PaymentController::processOrder()` → `Cache::add(` | — | CodStateMachineTest | — |
| 9 | `coingate` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `coingate` keys |
| 10 | `cybersource` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `CyberSourceController::storePayWithCyberSourceData()` → `\Http::withHeaders($headers)->post($apiEndpoint, $requestData)` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 11 | `dpo` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `DPOPayController::storeGetDPOStatus()` → `$data['response']['Result']` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `dpopay` keys |
| 12 | `dpopay` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `DPOPayController::storeGetDPOStatus()` → `$data['response']['Result']` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `dpopay` keys |
| 13 | `easebuzz` | gateway | C | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `EasebuzzController::getProductStatus()` → `claimGatewayReturn($request, 'easebuzz'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `easebuzz` keys |
| 14 | `esewa` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `esewa` keys |
| 15 | `fedpay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `fedpay` keys |
| 16 | `flutterwave` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `flutterwave` keys |
| 17 | `iyzipay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `iyzipay` keys |
| 18 | `khalti` | gateway | C | VERIFIED | `KhaltiPaymnetController::getOrderPaymentStatus()` → `recordVerification(` | yes | `KhaltiPaymnetController::getOrderPaymentStatus()` → `claimGatewayReturn($request, 'khalti'` | — | `KhaltiAmountBindingTest::test_a_confirmed_capture_writes_a_paid_order()` + `GatewayStockBeforeVerificationTest::test_a_verified_guest_capture_completes_and_reports_khaltis_status_code()` | test khalti_public_key/khalti_secret_key (E3; provider half only) |
| 19 | `lottery product` | off-gateway literal | — | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `OFFLINE_PAYMENT_TYPES` | no | — | — | `PaymentStatusDerivationTest::test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today()` | — |
| 20 | `mercado` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `mercado` keys |
| 21 | `midtrans` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `midtrans` keys |
| 22 | `mollie` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `mollie` keys |
| 23 | `myfatoorah` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `MyFatoorahController::paymentCallback()` → `$mfObj->getPaymentStatus($paymentId, 'PaymentId',` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 24 | `nepalste` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `nepalste` keys |
| 25 | `nmi` | gateway | C | VERIFIED | `NMIPayController::getNMIProductStatus()` → `recordVerification(` | yes | `NMIPayController::getNMIProductStatus()` → `claimGatewayReturn($request, 'nmi'` | — | `UnguardedOrderWriterTrustBoundaryTest::test_a_legitimate_nmi_charge_still_writes_its_order()` | live nmi_api_private_key (provider half only) |
| 26 | `other_payment` | not selectable | — | NO GATEWAY | `Models/Setting::paymentList()` → `$Setting_array[2]['status'] = 'off'` | no | — | — | `RetiredProviderSurfaceTest::test_the_storefront_list_loses_exactly_two_gateways_and_keeps_every_other_one()` | — |
| 27 | `ozow` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `OzowController::storeGetOzowStatus()` → `$request['Status'] == 'Complete'` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `ozow` keys |
| 28 | `paddle` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paddle` keys |
| 29 | `paiementpro` | gateway | C | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaiementProPaymentController::getProductStatus()` → `claimGatewayReturn($request, 'paiementpro'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paiementpro` keys |
| 30 | `payfast` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `payfast` keys |
| 31 | `payhere` | gateway | B | RETIRED | `RetiredGateways::PROVIDERS` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | RetiredProviderSurfaceTest | — |
| 32 | `paymentwall` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paymentwall` keys |
| 33 | `paymera` | gateway | C | VERIFIED | `PaymentController::handlePaymeraCallback()` → `recordVerification(` + `PaymentController::handlePaymeraTrigger()` → `recordVerification(` | yes | `PaymentController::handlePaymeraCallback()` → `Cache::add($ssPaymeraClaim` | — | PaymentStatusDerivationTest + PaymeraCallbackVerificationTest + PaymeraStatusPollTest | GATE G(4): live signature field, algorithm, secret, captured-amount field |
| 34 | `paynow` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PaynowController::storeGetPaynowStatus()` → `$this->paynowgetstatus($pay)` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 35 | `paypal` | gateway | B | VERIFIED | `PaymentController::paypalCaptureOutcome()` → `recordVerification(` | yes | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | `PaypalStorefrontCaptureTest::test_a_captured_order_is_recorded_paid()` + `PaypalStorefrontCaptureTest::test_a_live_store_never_reaches_the_capture_and_says_why()` | **sandbox only by owner ruling** (§4.6): a live store takes no capture, so the live half needs owner authorisation and live `paypal` keys |
| 36 | `paystack` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paystack` keys |
| 37 | `paytabs` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paytabs` keys |
| 38 | `paytm` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paytm` keys |
| 39 | `paytr` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `paytr` keys |
| 40 | `payu` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PayUPaymentController::storeGetPayUStatus()` → `$data['status'] == 'true'` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `payu` keys |
| 41 | `phonepe` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PaymentController::getProductStatus()` → `$phonepe->checkStatus($requests_data['order_id'])` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 42 | `pos` | off-gateway literal | — | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `OFFLINE_PAYMENT_TYPES` | no | — | — | `PaymentStatusDerivationTest::test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today()` | — |
| 43 | `powertranz` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PowertranzPaymentController::storeGetPowertranzStatus()` → `->post($url, $request->SpiToken)` (provider call, answer discarded) | UnverifiedGatewayStaysPendingTest | first-party: provider answer discarded |
| 44 | `razorpay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `razorpay` keys |
| 45 | `senagepay` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `SenangPayController::paymentCallback()` → `$request->status_id == 1` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `Senangpay` keys |
| 46 | `senangpay` | gateway | A | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `SenangPayController::paymentCallback()` → `$request->status_id == 1` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `Senangpay` keys |
| 47 | `skrill` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `skrill` keys |
| 48 | `sofort` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `sofort` keys |
| 49 | `sslcommerz` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `sslcommerz` keys |
| 50 | `sspay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `sspay` keys |
| 51 | `stripe` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `stripe` keys |
| 52 | `tap` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PaymentController::getProductStatus()` → `TapChargeCapture::isCapturedStatus($tapStatus)` (provider call, answer refuses) | UnverifiedGatewayStaysPendingTest + TapStorefrontCaptureVerificationTest | first-party: the refusal is wired, the PAID half is not |
| 53 | `telegram` | relay | D | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `OFFLINE_PAYMENT_TYPES` | no | `PaymentController::whatsapp()` → `Cache::lock('ss_order_intake:` | — | GatewayClassificationInventoryTest + TelegramOrderPaymentStatusTest | — |
| 54 | `toyyibpay` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | `PaymentController::getProductStatus()` → `if ($request->status_id == 3)` (request field only) | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `toyyibpay` keys |
| 55 | `whatsapp` | relay | D | NO GATEWAY | `PaymentVerificationService::resolveOrderPaymentStatus()` → `OFFLINE_PAYMENT_TYPES` | no | `PaymentController::whatsapp()` → `Cache::lock('ss_order_intake:` | — | `PaymentStatusDerivationTest::test_offline_and_unseamed_payment_types_keep_their_behaviour()` | — |
| 56 | `xendit` | gateway | B | NO VERIFICATION PATH | `PaymentVerificationService::resolveOrderPaymentStatus()` → `$verification === null` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | UnverifiedGatewayStaysPendingTest | provider verify endpoint + `Xendit` keys |
| 57 | `yookassa` | gateway | B | RETIRED | `RetiredGateways::PROVIDERS` | no | `PaymentController::getProductStatus()` → `claimGatewayReturn($request, 'storefront-return'` | — | RetiredProviderSurfaceTest | — |

---

## 4. The tally, and the five gateways that have a verification path at all

| classification | rows |
|---|---|
| NO VERIFICATION PATH | **43** |
| NO GATEWAY | 7 |
| VERIFIED | 4 |
| RETIRED | 2 |
| EXTERNALLY BLOCKED | 1 |
| GUARDED, UNVERIFIED | 0 |
| **total** | **57** |

Of the **50 gateway** rows: 43 + 4 + 2 + 1 = 50.

**44 / 3 UNTIL 2026-12-14**, when `paypal` moved from `NO VERIFICATION PATH` to `VERIFIED`
(`GAP-483`, §4.6). Every figure in this document that carries the 44 moved with it, and
`GatewayClassificationInventoryTest` is what required that: its `EXPECTED_TALLY`, its
`OWN_CHECK_ABSENT` and its published call-site count all failed on the same change.

### 4.1 `paymera` — VERIFIED, with a live-configuration blocker that must not be read as verified

The only first-party gateway, and the only one with a real callback, a server-to-server status poll,
inbound signature verification and amount enforcement. All three legs are driven:

- the capture comparison — `PaymeraCallbackVerificationTest` (10 cases, including a mismatched
  amount, an unreadable amount failing closed, and the configured amount field being authoritative);
- the signature scheme — the same file, verified and rejected against a *test* secret;
- the status poll — `PaymeraStatusPollTest` (9 cases over `Http::fake()`, including an unconfigured
  credential making **no call at all** and returning a sentinel no call site can mistake for a
  capture);
- the `Paid` derivation — `PaymentStatusDerivationTest::test_a_matching_verification_yields_paid`,
  with `test_the_amount_comparison_is_exact` proving the comparison is not float-sloppy.

**What is NOT established, and the distinction is the whole point of this document.** Paymera's real
signature field name, its algorithm, the delivery of its secret, and the response field carrying the
captured amount exist only in Paymera's own integration document. `config/services.php`
(`require_callback_signature`, default **true**) therefore makes `verifyPaymeraSignature()` return
UNVERIFIABLE and **every live Paymera callback is rejected today**. So: the *mechanism* is verified;
the *production configuration* is externally blocked on GATE G(4) / GATE 20. No test drives a
Paymera order to `Paid` through the real route, and this document does not claim one does.

### 4.2 `nmi` — VERIFIED, and the strongest row in the table

`NMIPayController::getNMIProductStatus` does not receive a return; it **makes the charge**, with the
amount taken from `serverPayableAmount()` (the stored state's server-computed total), and records
NMI's own `response == 1`. `nmi` is amount-enforced, so the figure sent and the figure written are
compared. Driven end to end over the real route
(`ANY {slug}/get-payment-NMI`) with `NMIService` substituted in the container:
`UnguardedOrderWriterTrustBoundaryTest.php:404` asserts `payment_status === 'Paid'` on a legitimate
charge, and asserts the gateway was actually reached first so the control cannot pass vacuously.

### 4.3 `khalti` — VERIFIED, and the one row where enrolling the type was a correction

`KhaltiPaymnetController` resolves `App\Khalti\Khalti` **from the container**
(`app(Khalti::class)`), which is the only reason the path is drivable at all —
`P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §5 still records it as having "no seam and no
`Http::fake()`", which that document's §6 item 3 asked for and which has since landed. Driven to
`Paid` by `KhaltiAmountBindingTest.php:207` and
`GatewayStockBeforeVerificationTest.php:371`, and refused on a mismatch by the same files.
`khalti` is amount-enforced because the verified figure and the written figure are computed
separately: the verify call is bound to the stored state's `cartlist_final_price`, while
`$order->final_price` is recomputed from a **fresh cart read** at return time
(`PaymentVerificationService.php:65`'s own comment records the basket-swap this closes).

### 4.4 `authorizenet` — EXTERNALLY BLOCKED, and precisely why

The verification path exists and is the second-strongest in the codebase: the handler *builds* the
`authCaptureTransaction`, sets its amount from `serverPayableAmount()`, and gates on Authorize.Net's
own approved/declined distinction (`getResultCode() == "Ok"` **and** a non-null
`$tresponse->getMessages()`; a decline populates `getErrors()` and leaves `getMessages()` null).

It cannot be driven. `AuthorizeNetPaymnetController.php:495` constructs
`new AnetController\CreateTransactionController($requestNet)` **inline**, and `:498` / `:502` execute
it against `ANetEnvironment::PRODUCTION` or `SANDBOX`. There is no injected service and no `Http`
facade call, so no test can answer for the SDK. Driving it needs a reachable Authorize.Net sandbox
and the store's `authorizenet_login_id` + `authorizenet_transaction_key` — item **E2** of
`P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §7.1. The only test on this handler,
`AuthorizeNetCredentialFailureTest`, drives the **refusal** (a store with no credentials is refused
rather than crashing) and writes no order.

**Stated plainly, because it is the difference between EXTERNALLY BLOCKED and GUARDED, UNVERIFIED:**
the blocker is the *current code shape* plus a credential, not nature. Extracting the SDK seam the
way `NMIService::chargeSale()` already is — `P01-ORD-13` §6 item 2, explicitly behaviour-preserving —
would move this row to `GUARDED, UNVERIFIED` and then, with a test, to `VERIFIED`, with no provider
involved. That is first-party work in `app/`, out of scope for this artefact.

### 4.5 The 43 — what "NO VERIFICATION PATH" does and does not mean here

It means: **nothing on the path establishes that money moved**, so the central control writes
`Pending` and no merchant wallet is credited (`OrderObserver::created()` credits only an order
already `Paid`). It does **not** mean a forged return mints a paid order — it cannot, and that is the
one thing standing between these 43 and that outcome.

Within the 43 there is a split worth acting on, and it is in the **own check** column:

- **Six rows already ask the provider and throw the answer away** — `braintree`, `cybersource`,
  `myfatoorah`, `paynow`, `powertranz` (class A), and `phonepe` (the generic writer's own
  provider-specific block), measured as live outbound calls in comment-stripped source. The answer
  gates an early return and never reaches `recordVerification()`. **No credential is needed to
  improve these**; the work is first-party.
- **One row asks the provider and REFUSES on the answer** — `tap`'s block in the generic writer,
  since `GAP-1182` (2026-12-02). It was the SEVENTH member of the bullet above and was worse than
  that bullet described: the whole check sat inside `if (isset($request->tap_id))`, so a return with
  no charge id skipped it entirely and wrote the order -- measured, 1 order and the stock taken. It
  now fails closed through `App\Support\Payments\TapChargeCapture`, the `J4` predicate the other
  three Tap-backed rails already share. **It is still `NO VERIFICATION PATH`**, on the same basis as
  the other 42: nothing records that money moved, because nothing in `app/` calls
  `recordVerification('Tap', ...)`. Whoever wires that must add `'Tap'` to `ENFORCED_PAYMENT_TYPES`
  in the same change -- `resolveOrderPaymentStatus()`'s *"not enforced -> Paid"* branch would
  otherwise make the order Paid with no amount comparison, which is the trap the sibling `benefit`
  block's docblock records.
- **`cybersource` is the one of those seven that needs a correction rather than a wiring**, and the
  correction is not this artefact's to make. P4-F048's reviewer measured that the storefront arm has
  **never worked**: the honest initiator supplies no `store_id`, so `CyberSourceController.php:303`
  raises an uncaught `ErrorException` *above* the `try`, and the three credential names the handler
  reads are written nowhere in the repository (the product persists `cybersource_pay_*`), so the call
  it would make cannot authenticate. P4-F048 and P4-F049 are both recorded **REFUTED as distinct
  Phase 04 packages** -- not refuted as facts -- because
  `docs/development/phase-2/E14-GATEWAY-MATRIX-2026-10-31.md` already holds them. This row is
  `NO VERIFICATION PATH` on the same basis as the other 42: nothing establishes that money moved.
- **Seven rows judge a request field only** — `dpo`/`dpopay`, `ozow`, `payu`,
  `senagepay`/`senangpay` (class A, six rows for four providers) and `toyyibpay`, which branches on
  `$request->status_id` on the generic writer. This confers nothing: they redirect to, or are, the
  generic writer, which demands the caller's own server-stored checkout state, takes a replay claim,
  and writes `Pending`.
- **The remaining 29 rows** have no gateway-owned code on the return at all (6 + 1 + 7 + 29 = 43).
  **30 until 2026-12-14**: `paypal` was one of them and now has a verification path (§4.6), so this
  figure and the 43 above it moved together — `GatewayClassificationInventoryTest`'s
  `OWN_CHECK_ABSENT` is what required the edit rather than leaving this bullet stale. For
  these, obtaining a sandbox credential **does not by itself make the return verifiable**: there is nowhere
  to put the answer. A verification would be new first-party code *and* a credential.


### 4.6 `paypal` — VERIFIED in sandbox, and DISABLED in live, which is one row and two facts

**Added 2026-12-14 — `GAP-483`.** This row was `NO VERIFICATION PATH` and the reason was worse than
that term says: the storefront leg created a PayPal order with `intent: CAPTURE` and **never
captured it**, so the shopper was never charged at all and the merchant's order list filled with
Pending orders for money that had not moved. The capture is now taken on the return
(`PaymentController::getProductStatus()`'s `paypal` arm → `paypalCaptureOutcome()` →
`capturePaypalOrder()`), its answer is read by `App\Support\Payments\PayPalOrderCapture`, and a
verified capture is recorded through `recordVerification('paypal', …)`, so the order is written
`Paid` with the captured amount compared against the server's own total (`paypal` is enrolled in
`ENFORCED_PAYMENT_TYPES` in the same change — the `benefit` arm's docblock states why that enrolment
is not optional).

**WHY THE TERM IS `VERIFIED` AND NOT `EXTERNALLY BLOCKED`, STATED PLAINLY BECAUSE THE DISTINCTION IS
THE WHOLE POINT OF THIS DOCUMENT.** §2.4 defines `VERIFIED` as *a capture-verification path exists
for this type and a test drives that path to a `Paid` order*. Both halves hold:
`PaypalStorefrontCaptureTest::test_a_captured_order_is_recorded_paid()` drives the arm to a `Paid`
order, and that class's 20 cases cover the gate in both directions and every refusal. `EXTERNALLY BLOCKED` would be false — the path is driven
today, which is exactly what that term denies — and `GUARDED, UNVERIFIED` would be false for the
same reason.

**AND THE LIMIT, WHICH THE BLOCKER COLUMN CARRIES RATHER THAN THE TERM.** The capture runs when, and
only when, the store's own `paypal_mode` setting is `sandbox`. A live store reaches **no capture**:
the arm refuses with `paypal_capture_is_disabled_outside_sandbox`, writes no order, and tells the
shopper they have not been charged. That is the owner's ruling verbatim — *"Complete PayPal capture
safely in sandbox; keep unverified production payment functionality disabled"* — and it means a
reader must not take this row as *"live PayPal payments are verified"*. They are not; live PayPal
checkout is **off** on this leg until the owner authorises it. The mode is read server-side from the
route's store and nothing a caller sends can reach it
(`PaypalStorefrontCaptureTest::test_a_live_store_never_reaches_the_capture_and_says_why()` plus four
further spellings, including an ABSENT setting, which the installed SDK would otherwise resolve to
the live host).

**What is still open, named rather than left:** the capture id is logged and not persisted, so
`RefundDriverRegistry`'s cause for `paypal` is unchanged (`the_storefront_leg_never_captures_this
_payment` — still true of a live store, which is the configuration a refund would be asked about);
no test of this project has ever addressed a real PayPal host, sandbox included
(`CLAUDE.md` §3 and `NoTestReachesALivePaymentHostTest`), so the request and response shapes are
asserted against a double and against the installed SDK's source, not against PayPal; and enabling
the live half needs an owner decision, a PayPal account and the live `paypal` keys.

---

## 5. What a stronger status would cost, per blocker

Grouped from the table's last column; the external items keep `P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md`
§7.1's identifiers so the two documents cannot drift into different vocabularies.

| blocker | rows | who can clear it |
|---|---|---|
| GATE G(4) — Paymera's live signature field, algorithm, secret delivery and captured-amount field | 1 (`paymera`) | **owner**, one message to one provider. Not a sandbox account |
| **E2** — Authorize.Net sandbox login id + transaction key | 1 (`authorizenet`) | owner; or **first-party**, by extracting the SDK seam |
| **E3** — Khalti test keys and a test verify host | 1 (`khalti`) — provider half only; the writer is already driven | owner |
| live `nmi_api_private_key` | 1 (`nmi`) — provider half only; the writer is already driven | owner |
| **owner ruling + live `paypal` keys** — the SANDBOX half is complete and driven; the live half is deliberately disabled | 1 (`paypal`) | **owner** (§4.6). Not a test problem: a live capture charges a real shopper |
| **first-party: the provider answer is discarded** | 7 | **nobody external.** This is engineering work in `app/` |
| provider verify/status endpoint + that gateway's settings keys | 36 | owner (credential) **and** first-party (the integration has nowhere to put an answer) |
| — (retired, or not a gateway) | 9 | n/a |

**Nothing in the 57 is "untested" in the sense of neglected.** Every row has a test that pins its
actual outcome; what 44 of them lack is a *provider-side capture verification*, and for 37 of those
the first obstacle is a credential this project does not hold. **45 / 38 until 2026-12-14**, when
`paypal` gained one for its sandbox configuration (§4.6) — and 37 + 1 + 1 + 1 + 1 + 1 + 7 + 9 = 57
still, which is the arithmetic to re-check if a row moves again.

---

## 6. What this table does not claim

- **No journey was driven against a real gateway.** Every assertion behind this table is a
  stored-state drive, a substituted service, an `Http::fake()`, or a source-structural measurement.
  That is `GAP-137`'s open half and this document does not close it.
- **Whether any provider offers a sandbox, and on what terms, is NOT VERIFIED** — no provider
  documentation was read and nothing in this container can reach one. The blocker column says what
  *this application* would need, not what the provider offers.
- **The plan-purchase arm is a different question with different controls** and is not in this
  table. Phase 06 owns it; `config/payments.php` holds its classification (26 fail-closed providers,
  18 recorded provider-verified, one platform-approved) and five test files already ratchet it.
  A provider that is `NO VERIFICATION PATH` here may be `provider_verified` there, because the two
  arms run different code.
- **IT IS NOT THE ONLY GATEWAY MATRIX, AND THE TWO COVER DIFFERENT ARMS.**
  `docs/development/phase-2/E14-GATEWAY-MATRIX-2026-10-31.md` holds one row per **plan-purchase**
  return for nineteen gateways; its own header states that none of the nineteen writes a customer
  order and that fifteen of its rows are an agent's reading of source that was never independently
  re-verified. This table is the **storefront order** arm, covers all 57 payment types, and every
  cell in it is re-derived by the ratchet. Neither supersedes the other: a reader asking "may this
  provider's evidence activate a paid plan" wants E14 and `config/payments.php`; a reader asking
  "may this provider's evidence mark a customer order Paid" wants this one. `P04-P5-01`'s gap text
  said "no census document exists under docs/ for Phase 04", which was true of the order arm and
  was never true of the plan arm.
- **`packages/workdo/` was not re-censused.** A provider that exists only in a module and never
  reaches `PaymentService::process()` would appear in none of the four registries, and no module
  loads in a test run without an `add_on_managers` row.

---

## 7. The ratchet

`tests/Feature/Commerce/GatewayClassificationInventoryTest.php`. It re-derives every fact from the
code at run time and compares it with this document **in both directions**, so the table cannot rot
silently. What it asserts:

1. **The row set equals the code's payment-type set, both ways.** A new payment type in any of the
   four registries with no row here fails; a row here for a type no registry knows fails. The code
   side is re-derived three ways — the four registries, and `PaymentTypeLabel::known()` — and all
   three must agree with each other too, so a drift between the registries and the label map is also
   a failure.
2. **Every classification term is one of the six**, and the counts in §4 match the rows.
3. **`RETIRED` is exactly `RetiredGateways::PROVIDERS`**, both ways.
4. **`amount reconciled = yes` is exactly `ENFORCED_PAYMENT_TYPES`**, both ways.
5. **A verification path exists for exactly the rows that claim one.** The `recordVerification()`
   call sites are re-censused from comment-stripped source; `VERIFIED`, `GUARDED, UNVERIFIED` and
   `EXTERNALLY BLOCKED` require one, and `NO VERIFICATION PATH` requires there to be none.
6. **Each cited member still holds the anchor the row names, exactly once** — a
   `recordVerification(` naming that type, a `claimGatewayReturn(` with that label, the branch
   predicate, or the fragment of a gateway's own code that asks the provider — read
   comment-stripped and scoped to that member's brace-matched body, never to the file. Zero
   occurrences means the construct the row describes is gone; two means the citation no longer
   names one place. Both fail. **For an own-check row the note is asserted too**: it is one of
   exactly two strings, the member must hold **no** `recordVerification(` (which is what "answer
   discarded" asserts), the row must be `NO VERIFICATION PATH`, and the 6 / 1 / 7 / 30 split §4.5
   publishes is compared against the cells in both directions — so a 15th own-check cell, or a
   lost one, fails here.
7. **The offline and COD carve-outs match the constants**, both ways.
8. **Every test named in the table exists, and the cited METHOD exists on it.** The class must
   resolve to exactly one file under `tests/` — `ExampleTest.php` exists twice in this repository,
   so a basename map that keeps the last wins silently — and where the cell names a
   ``<Class>::<test_case>()``, that method must be declared in that file **exactly once** and must
   be a `test_` case. The test cell is parsed **totally**: every ` + `-separated entry has to match the
   grammar whole, so a leftover `:207` fails by name rather than being skipped by a tolerant regex.
9. **The derivation is executed, not read**: the service is called for a representative of each
   term and the resulting status is asserted, so a row cannot describe a behaviour the code no
   longer has.
10. **Every settings id a blocker names is a real one** in `getPaymentGateways()`, because the ids
    are not the folded payment type (`dpo` is stored under `dpopay`, `senagepay` under `Senangpay`)
    and a row naming a non-existent one sends a reader to a settings block that is not there.
11. **The non-selectable rows really are not selectable** -- `other_payment`, `pos` and
    `lottery product` appear in neither `getValidPaymentTypes()` nor the dispatch switch.

**Scoped and comment-stripped throughout.** Several of these payment files carry long docblocks
naming *other* gateways — `PaymentVerificationService`'s own comments name `nmi`, `khalti`, `pos`
and `cod`; `EnforcedPaymentTypesIntegrityTest`'s docblock names `NMIPayController.php:605` — so
every census uses `Tests\Support\StripsSourceComments::sourceWithoutComments()` and every member
assertion reads **that member's body**, never the whole file.

### 7.1 The key is a member, not a line, and that is a deliberate change

**Changed 2026-12-02.** Every citation in §3's two citation columns was a `file:line`, and the
ratchet's own docblock ACCEPTED the resulting drift by design: *"the thing being ratcheted is a
DOCUMENT that has to be regenerated when the code moves, so a drift failing this test is the correct
outcome."* That reasoning is right about a document and wrong about a key. The bill arrived on
2026-12-02: a merged lane added **190 lines** to `PaymentController.php`, and
`PaymentController.php:3757` became `:3788` — **43 rows of this table** — while
`AuthorizeNetPaymnetController.php:1206` became `:1216`, `PaymentController.php:5340` became `:5408`
and `KhaltiPaymnetController.php:1055` became `:1065`. A full gate cycle went on re-pointing rows
whose every CLAIM was still true. `CLAUDE.md` §3 states the conclusion from the same class of
failure elsewhere — *"The entry did not rot; the KEY rotted"* — and the convention that follows from
it: **cite the METHOD, not the line.**

**A key that cannot fail would be worse than one that drifts**, so the member key is not the whole
citation. It carries an **anchor**: the code fragment in that member which carries the row's claim.
The citation goes red when

- the member is renamed or deleted, or declared twice (the span census finds zero or two);
- the anchor is no longer inside that member (the construct the row describes was removed);
- the anchor appears more than once, so the citation no longer names a single place;
- the classification and the anchor disagree (a `VERIFIED` row whose anchor is not a
  `recordVerification(` call, say);

and it does **not** go red when lines are inserted above it, which was the only failure the old key
ever actually produced here. Both directions are mutation-proved in
`GatewayClassificationInventoryTest`, not argued for.

**Three measured facts that make the anchor as precise as the line number was.** All twenty anchors
occur **exactly once** inside their cited member, and for five of them the member scope is doing the
work the line number used to do: `recordVerification(` appears **twice** in `PaymentController.php`
but once in each of the two Paymera handlers; `Cache::add(` appears **four** times in that file and
once in `processOrder()`; and `OFFLINE_PAYMENT_TYPES` appears twice in
`PaymentVerificationService.php` but once inside `resolveOrderPaymentStatus()`. The member body is
brace-matched with PHP's own tokenizer rather than guessed from indentation, because an indentation
heuristic is a guess about layout and this repository has already measured a layout guess — the
comment-stripping regex in `StripsSourceComments` — eating seven code tokens out of one file.

**Why the branch anchors were unavoidable.** `PaymentVerificationService.php:265`, `:303` and `:339`
are three branches of ONE method, so a bare method key would have collapsed 50 rows that say
different things — cash on delivery, an off-gateway arrangement, no verification record at all —
into one indistinguishable cell, and silently emptied the two carve-out set comparisons in item 7.
That is a reduction in what this document states, which §4.1 of `CLAUDE.md` forbids; the anchor is
what keeps the three distinguishable.

### 7.2 The `test` column is keyed on the method, and carries no anchor

**Changed 2026-12-02**, by the same argument as §7.1 and with one deliberate difference. Seven
citations in this column were `Class:line`:

| row(s) | was | where that line is today |
|---|---|---|
| `bank_transfer`, `whatsapp` | `PaymentStatusDerivationTest:165` | the declaration of `test_offline_and_unseamed_payment_types_keep_their_behaviour` — accurate |
| `lottery product`, `pos` | `PaymentStatusDerivationTest:260` | the declaration of `test_the_pos_and_lottery_literals_are_equivalent_to_the_derivation_today` — accurate |
| `khalti` | `KhaltiAmountBindingTest:207` | an `assertSame('Paid', …)` **inside** `test_a_confirmed_capture_writes_a_paid_order`, 15 lines below its declaration |
| `khalti` | `GatewayStockBeforeVerificationTest:371` | an `assertSame('Paid', …)` **inside** `test_a_verified_guest_capture_completes_and_reports_khaltis_status_code`, 25 lines below its declaration |
| `nmi` | `UnguardedOrderWriterTrustBoundaryTest:404` | an assertion **inside** `test_a_legitimate_nmi_charge_still_writes_its_order` |
| `other_payment` | `RetiredProviderSurfaceTest:243` | an assertion **inside** `test_the_storefront_list_loses_exactly_two_gateways_and_keeps_every_other_one`, whose **three preceding lines are comment prose naming `other_payment`** |

So none of the seven was hard-stale — and five of them pointed at an assertion rather than a
declaration, which means **a reader had to count braces to learn which test to run.** The last row
is the measured reason this key is worth changing before it rots: the nearest plausible line to it
is a comment about the very string the row is pinning, and `CLAUDE.md` §3 records the drifted
citations of this document's sibling docblock landing on exactly that — on comment prose, on *"would
have CREATED a live charge where the"*, and on a bare `/*`.

**No anchor, and that is not an inconsistency with §7.1.** An anchor exists there because a
production method's NAME says nothing about the row's claim: `getProductStatus()` outliving the
`claimGatewayReturn(` inside it would read as success. A test method's name **is** the claim —
`test_a_legitimate_nmi_charge_still_writes_its_order` cannot outlive the behaviour it names without
being renamed, and renaming it is exactly what makes this key go red. Adding an anchor would be a
second thing to keep true about the same sentence.

**What it fails on**: the class file renamed, moved out of `tests/`, or duplicated by basename; the
method renamed or deleted; the method declared twice; a name that is not a `test_` case; and any
cell this grammar cannot read whole. What it does **not** fail on is an insertion above the cited
method — the only failure the old key could ever have produced here.

**`CitedTestMethodsExistTest` NOW COVERS THIS DOCUMENT — SUPERSEDED 2026-12-02.** It did not when
this section was written: that gate's doc corpus was the non-recursive glob `docs/development/*.md`,
so nothing under `docs/development/phase-*/` was in it. Measured here by running that gate's
own detector over a recursive corpus: **388 further files, 396 citations, 55 findings across 20
documents in seven directories** (`lynomia-integration`, `phase-1`, `phase-2`, `phase-2.5`,
`phase-4`, `phase-5`, `phase-6`) — and **zero in this document**. Widening was rejected *here*
because parking that many foreign findings in `DECLARED_STALE` is what that gate's own docblock
forbids (*"THIS IS NOT A PARKING SPACE"*). **It has since been done the other way round:** the
corpus is all 506 documents, every finding was repaired and NO exemption entry was added.

### 7.3 The `own check` column, and the four citations that were already wrong

**Changed 2026-12-02.** This column held **14** `file.php:line` citations (12 distinct, because
`dpo`/`dpopay` and `senagepay`/`senangpay` share one). The ratchet parsed the cell and asserted
**nothing** about it — not the file, not the line, not the note — so these were the least guarded
citations in the document, and they had rotted:

| row(s) | was | what that line holds today | drift |
|---|---|---|---|
| `phonepe` | `PaymentController.php:3469` | **docblock prose** inside `getProductStatus()`: *"REFUSED ON THE MARKER, NEVER ON ITS ABSENCE. A return carrying no marker at all is"* — comment-stripped, a BLANK line | +64 |
| `tap` | `PaymentController.php:3501` | **docblock prose** inside `getProductStatus()` which itself contains a test citation — comment-stripped, BLANK | +64 |
| `toyyibpay` | `PaymentController.php:3487` | a live statement, but `'payment_type' => $requests_data['payment_type'] ?? null,` — an array key in a payload, not an own check | +64 |
| `senagepay`, `senangpay` | `SenangPayController.php:122` | **docblock prose at FILE SCOPE**, inside no method at all: *"gate, and it is the reason this provider needs no guesswork."* — comment-stripped, BLANK | +22 |

Three of the four landed on **comment prose**, which is the failure `CLAUDE.md` §3 records eight
times and which this very document's ratchet docblock had already measured on its own sibling
citations. The other eight pointed at the `public function …(Request $request)` **declaration** of
the right handler — correct, but one line above the brace, so they named the method by coordinate
and said nothing at all about the provider call inside it. All twelve now read
``Class::method()`` → ``anchor``, with the anchor measured to occur **exactly once** inside that
member.

**The note is now part of the claim.** It was free text; it is now one of exactly two strings, and
each carries an assertion:

- `(provider call, answer discarded)` — and the cited member is asserted to contain **no**
  `recordVerification(` whatever. Measured 2026-12-02 across all twelve: **zero** in every one. So
  "the answer is discarded" is a measured statement about the member that makes the call, not a
  turn of phrase, and wiring one up turns the row red here rather than leaving a stale sentence.
- `(request field only)` — the anchor is the caller-supplied value being judged, which is the
  uncomfortable fact the row states.

**§4.5's split is ratcheted against the cells, both ways.** That section publishes 6 provider-call
rows whose answer is discarded, 1 whose answer refuses, 7 request-field rows and 29 with no
gateway-owned code at all (6 + 1 + 7 + 29 = 43). **It read 7 / 7 / 30 until 2026-12-02**, when
`tap` moved out of the first class into the second, and **6 / 1 / 7 / 30 = 44 until 2026-12-14**,
when `paypal` left the fourth class for `VERIFIED` (§4.6); the ratchet is what required each of
those to be a deliberate edit rather than a stale sentence, and the second of them went red in a
diff that touched neither this section nor that constant. Those three
figures are now constants in the ratchet compared with the parsed column, so a 15th own-check cell,
a lost one, or a row re-noted from one class to the other fails CI instead of leaving the prose
wrong. Every one of the 14 is also asserted to be `NO VERIFICATION PATH`, because an own check that
recorded anything would not be one.

**Two line citations in this document's prose were measured and deliberately NOT converted**, so
the next reader need not re-measure them: `PaymentVerificationService.php:65` (the column note for
*amount reconciled*) really is the `const ENFORCED_PAYMENT_TYPES` declaration, and
`CyberSourceController.php:303` (§4.5) really is `$id = $data['store_id'];`, the statement whose
`ErrorException` that paragraph describes. Both are accurate today. They are prose rather than
table cells, no assertion reads them, and converting a correct citation is risk without a finding —
which §7.1's own census concluded about the two inventories that turned out not to be line-keyed
at all.

---

## 8. Defects and documentation errors this census found, and did not fix

Each belongs on its own row; none is fixed here, because `GAP-136` is an artefact plus its ratchet
and `app/` was not touched.

1. **`telegram` orders silently became `Pending` when the default inverted, and nothing records it.**
   **DECIDED AND CLOSED 2026-11-30 — owner decision `I15`, verbatim: *"Add telegram to the
   carve-out."*** As found: measured by executing the derivation, `whatsapp` → `Paid`, `telegram` →
   **`Pending`**. Both are relays with no payment API, both are written by the *same* writer
   (`PaymentController::whatsapp`, route `POST {slug}/telegram`), and
   `OFFLINE_PAYMENT_TYPES` listed `whatsapp` but not `telegram`. Before the no-unverified-`Paid`
   inversion every unenforced type resolved `Paid`, so the asymmetry was invisible; the constant's
   own docblock records that `pos` and `lottery product` were added *for exactly this reason* and
   `telegram` was missed. A merchant taking orders over Telegram had every order sit unpaid. It was
   a business decision (it governs when a wallet is credited), so it was reported and not changed.
   **As decided:** `telegram` is now in the constant, row 53 above cites the offline branch, and the
   two relays are pinned to ONE outcome as a pair — on the order row, on
   `store_order_financials` and on the merchant's wallet to the cent — by
   `TelegramOrderPaymentStatusTest`. The entry was added **without changing
   `PaymentVerificationService.php`'s line count** (920 lines before and after; the offline branch
   is still `:303`), because **85** `file:line` citations across this repository point into that
   file below the constant — **51 of this document's own 55**, plus the two findings documents, the
   observability inventory, the inventory test's own match arms and five more. Counted, after the
   first version of this note said 57, which was this document's **payment-type identifier** count
   from §1 reused from memory for a different question: a figure is only safe if somebody measures
   it, which is the rule §8's item 3 is about.
   **Re-measured 2026-12-02, and the sub-figure no longer describes this document:** §7.1's change
   of key turned 50 of those cells into `resolveOrderPaymentStatus()` member citations, so
   `PaymentVerificationService.php:<line>` now occurs **6** times here, all in prose, down from
   **55**; repository-wide across `docs/`, `tests/` and `app/` the count went **90 → 37** (`git grep
   -o`, both measured, the 90 being the 85 above plus the five `:65` citations at the constant
   itself). The reason this correction is written down rather than quietly applied is the hazard
   `CLAUDE.md` §3 names: **a removal breaks a line-keyed inventory too, and it reads as a tidy-up
   rather than a census edit.** A note that said "85, of which 51 here" while the document held six
   would send the next reader to count something that is no longer there and conclude the note was
   never true. The line-count care the original entry describes is still the right practice for the
   remaining 37.
2. **`findings/payments-gateways.md` mis-attributes the fifth verification path to PaiementPro.** It
   says "only five code paths produce such a record (Paymera, AuthorizeNet, Khalti, NMI,
   PaiementPro)". There are five paths, but they name **four** types: Paymera has two
   (`PaymentController.php:733` and `:1689`). `PaiementProPaymentController` records **nothing** —
   its own 70-line comment at `:280-357` explains at length that it deliberately does not, and the
   handler logs *"PaiementPro return recorded PENDING: this gateway is not provider-verified"*. The
   derived claim "43 of 48 providers write Pending orders" is therefore one short: it is **44 of
   50 rows / 44 of 48 providers**. **Both figures in this entry are AS MEASURED ON 2026-11-25 and
   are deliberately left as they were**, because the entry is a record of another document's error
   at that date; as of 2026-12-14 there are **six** paths naming **five** types (`paypal` joined,
   §4.6) and the current tally is **43 of 50 rows**, which §4 carries.
3. **The same document says "only `bank_transfer`/`whatsapp`/`telegram` are Paid on arrangement".**
   When this was written `telegram` was not, while `pos` and `lottery product` were: the constant had
   four members and the sentence named three, one of them wrong. **Half of it came true on
   2026-11-30** — `telegram` joined under `I15`, so the constant now has **five** members
   (`bank_transfer`, `whatsapp`, `telegram`, `pos`, `lottery product`) and the sentence is still
   wrong, now by omitting two rather than by naming one that was absent. The constant itself is the
   authority; `GatewayClassificationInventoryTest::test_the_offline_and_cod_rows_are_exactly_the_constants`
   is what keeps this table equal to it.
4. **`P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` has drifted and now mis-points a reader.** Its §1
   cites `getValidPaymentTypes` at `PaymentController.php:1563-1574` (now `:2584`),
   `getPaymentGateways` at `:183-447` (now `:630`), the generic writer at `:2138` (now `:3274`), and
   `ENFORCED_PAYMENT_TYPES` at `PaymentVerificationService.php:60-62` with "exactly one entry,
   `'paymera'`" (now `:65`, three entries). Its §5 still says Khalti has "no seam and no
   `Http::fake()`", which its own §6 item 3 asked for and which has since landed. The *reasoning* is
   intact; the anchors are not, and it is the document a procurement request would be built from.
5. **`cybersource` makes the outbound call and discards the answer** (`CyberSourceController.php:296`
   handler, discarded at `:365`). Already recorded in the Phase 04 findings register; restated here
   because the table's own column makes it visible, and because it is one of seven rows where the
   improvement needs **no** credential.

---

## 9. Provenance

- Enumeration, call-site censuses and class assignment: scripts over comment-stripped source
  (PHP's tokenizer), run 2026-11-25 in the development container (PHP 8.3).
- The derivation outcomes in §8 item 1 and §2.3 were obtained by **booting the application and
  calling `resolveOrderPaymentStatus()`**, not by reading it.
- Return-class taxonomy: `docs/security/P01-ORD-13-GATEWAY-TEST-REQUIREMENTS.md` §1, re-measured
  here (§2.2); credential requirements: the same document's §4 and §7.1.
- Existing per-gateway controls: `docs/development/phase-4/findings/payments-gateways.md` and
  `payments-core.md`, with the three corrections in §8.
- `app/` was not modified. No `git` command was run.
