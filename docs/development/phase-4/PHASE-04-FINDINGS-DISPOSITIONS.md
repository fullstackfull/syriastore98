# Phase 04 — a disposition for every confirmed finding

<!-- GENERATED FILE. Do not edit by hand.
     Source: PHASE-04-FINDINGS-REGISTER.md, plus where each id is named in tests/ and the
     two canonical documents.
     Generator: tools/render-findings-dispositions.php
     A hand edit fails tests/Unit/Governance/Phase04FindingDispositionsAreGeneratedTest. -->

**`P04-GOV-01` asks for "every one of the 94 confirmed rows an explicit disposition". This is that,
derived rather than typed.**

## Read this before using a line below

**This document knows exactly one thing: WHERE each finding id is named.** That is a real,
checkable fact and it is **not** a judgement that the work is finished. A test naming a finding
proves somebody drove it; it does not prove the finding is closed, and several of these ids are
named by tests that PIN the defect deliberately while an owner decision waits.

**The value is the inverse.** An id named nowhere but the register has no disposition at all,
anywhere, and that set is precisely what `P04-GOV-01` records as missing. It is the first table
below, deliberately, because a reader who stops after one table should stop on that one.

Measured 2026-12-01 against the register's own confirmed sections.

| disposition | count | what it means |
|---|---|---|
| **undisposed** | **43** | named nowhere but the findings register — no test, no matrix row, no gap row |
| driven by a test | 17 | at least one file under `tests/` names the id |
| written disposition | 34 | named in the traceability matrix |
| registered | 0 | named in the gap register |
| **total confirmed** | **94** | the register's confirmed sections |

## 1. Undisposed — named nowhere but the register

**43 of 94.** Each needs a disposition: a test that drives it, a matrix row that states what was
decided, or a gap row that registers it as open. Until then the phase has confirmed defects that
no document accounts for, which is the condition `P04-GOV-01` exists to make visible.

| id | domain | finding |
|---|---|---|
| `P4-F015` | checkout | Web checkout dispatches any of 52 payment types with no per-store enablement check — CONFIRMED, severity corrected to medium |
| `P4-F016` | checkout | Guest checkout billing-validation failure dereferences a RedirectResponse and 500s instead of refusing |
| `P4-F022` | checkout | Checkout's city-list hold gates on $('#state'), an element the checkout page never renders |
| `P4-F027` | order-write | Web COD / bank-transfer checkout (PaymentService::getProductStatus) has no duplicate-submission claim, and the replay census's completeness assertion does not … |
| `P4-F029` | order-write | CONFIRMED (with two corrections): OrderFinancialService reads `qty`, the three merchant-side order writers key `quantity`, so product_cost is 0 and gross_profi… |
| `P4-F031` | order-write | CONFIRMED: OrderController::store writes an order, a stock decrement and (when Paid) all three money tables into fallback store 1 for an operator who chose no … |
| `P4-F035` | order-lifecycle | Storefront order-detail page ships the cancel handler without the cancel button, so the only restocking cancellation path is unreachable for non-auction orders |
| `P4-F040` | order-lifecycle | Merchant order detail offers "Cancel Order" at four statuses the writer always refuses, with an untranslated message asserting the order was delivered |
| `P4-F050` | payments-gateways | CyberSource storefront checkout: the initiator's blob omits the store_id the return handler dereferences above its try — real, measured, but already ledger row… |
| `P4-F055` | inventory-stock | Merchant-side order cancellation restores no stock; only the storefront customer door does |
| `P4-F059` | inventory-stock | CONFIRMED: OrderController::store refuses every untracked product, and on a default store (stock_management = 'off') that is every simple product |
| `P4-F064` | pricing-discounts | Guest coupon re-check in PaymentService::getProductStatus crashes the cod/bank_transfer web checkout |
| `P4-F069` | pricing-discounts | ProductPricing and WholesaleProduct rewrite the cart line price in both readers with zero test coverage — CONFIRMED, with two evidence corrections |
| `P4-F094` | customer-identity | Storefront checkout's "Create an account?" checkbox submits an empty value, so the registration branch at PaymentController:2026 is unreachable from the shippe… |
| `P4-F098` | customer-identity | saveAddress silently discards the storefront address form's delivery-instructions field (and address_type with it) |
| `P4-F101` | customer-identity | Unscoped `social_id` customer lookup in the social sign-in modules — CONFIRMED, and it is three of eight, not two of seven |
| `P4-F115` | flutter-contract | API cancellation leaves a prepaid order's wallet credit in place; the web cancel reverses it |
| `P4-F116` | flutter-contract | Manual-order product picker reads the stale stock_status column (client-side only; the searchProductsByName half of the claim is wrong) |
| `P4-F003` | cart | Web cart writer product_cartlist never binds the signed-in customer to the slug store — real and uncovered, but only on that one writer |
| `P4-F006` | cart | Unknown variant_id crashes both quantity-change handlers before the cart-row guard; the 500-vs-200 split is a platform-wide product_variants existence oracle |
| `P4-F007` | cart | CartController::product_cartlist dereferences a null store for an unknown slug — confirmed, but it is one of six such handlers in the file, not an outlier |
| `P4-F008` | cart | `abandon_carts_destroy` dereferences a null store where its own sibling fails closed explicitly |
| `P4-F009` | cart | `cart_remove` returns `{status:1}` without deleting when `getStore()` resolves nothing — real and uncovered, but the "absent slug" half is wrong and the only s… |
| `P4-F013` | cart | get_tax_data really does resolve a caller-supplied product id with no store predicate — but the claimed sale_price disclosure is structurally blocked, and the … |
| `P4-F019` | checkout | Checkout endpoints dereference a null store for an unknown slug (confirmed; severity low, not medium) |
| `P4-F020` | checkout | processBillingInfo dereferences eight unguarded billing keys before any validator runs — CONFIRMED, with corrections |
| `P4-F028` | order-write | ordersave discards the per-customer order reference it computes, but the blast radius and the is_guest half of the claim are overstated |
| `P4-F038` | order-lifecycle | `api/admin/status-change` reports a refused status change as a success envelope |
| `P4-F039` | order-lifecycle | `api/admin/status-change` labels the status it wrote one rung too far up the ladder (4→'pickedup', 5→'shipped', 6→'delivered') — real, uncovered, but no client… |
| `P4-F047` | payments-core | PhonePe's capture check on the generic storefront return sources its gateway credentials from the route slug's store, while the order is written to the checkou… |
| `P4-F052` | payments-gateways | PhonePe's and Tap's provider confirmations are never recorded, so the generic storefront writer writes Pending — real, but it is the accepted default for ~45 g… |
| `P4-F053` | payments-gateways | CinetPay notify_url is unrouted-in-practice vendor sample that cannot record a capture — CONFIRMED on substance, but severity is low: the plan arm is currency-… |
| `P4-F054` | payments-gateways | PaymentService::paymentConfig() is dead code with an uninitialised variable and a dangling PayPal setting name |
| `P4-F058` | inventory-stock | Cancellation restock writes LINE_STOCK_RESTORED but never reads it; order_return_request has no delivered_status gate, so return-then-cancel double-credits whe… |
| `P4-F060` | inventory-stock | ProductController::update's choice_no variant upsert creates ProductVariant rows with no store_id — real and uncovered, but two of the claim's supporting citat… |
| `P4-F079` | tax-shipping | CONFIRMED: Api\ApiController::tax_guest() never passes a tax group to Tax::TaxCount(), so POST /api/{slug}/tax-guest returns zero tax for every store, product … |
| `P4-F080` | tax-shipping | taxSettings persists an unvalidated caller-supplied tax_id — real and uncovered, but zero impact; the same five lines hide a worse correctness bug |
| `P4-F081` | tax-shipping | Debug logging left on the shipping-quote path (CartController:621) — real, uncovered, under-scoped |
| `P4-F093` | refunds-returns | A shopper-initiated refund request reaches the merchant with no notification — but the claim's cited contrast is wrong and the merchant-side half is overstated |
| `P4-F097` | customer-identity | The storefront address book validates `address_type` as required and then drops it in mass assignment — plus the same bug on `instructions` |
| `P4-F099` | customer-identity | Two live handlers resolve a `DeliveryAddress` by caller-supplied id with no ownership or tenant predicate |
| `P4-F102` | customer-identity | CONFIRMED (with corrections): `AccountProfileController::password_change`'s else arm dereferences the `web` guard on a `customers`-gated storefront route |
| `P4-F117` | flutter-contract | Three api/admin commerce handlers concatenate $e->getMessage() into the JSON response body — confirmed, uncovered, and 20 sites not 3 |

## 2. Every confirmed finding, with where it is named

| id | domain | disposition | where |
|---|---|---|---|
| `P4-F001` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F014` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F023` | order-write | test | 1 file: `tests/Feature/Commerce/OrderTotalUsesTheStoresOwnPlanTest.php` |
| `P4-F026` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F032` | order-write | test | 2 files: `tests/Feature/Journeys/MerchantJourneyTest.php`, `tests/Support/Security/bin/verify-store-wallet-provisioning-on-mysql.php` |
| `P4-F034` | order-lifecycle | test | 1 file: `tests/Feature/Commerce/MerchantCancelRestockTest.php` |
| `P4-F037` | order-lifecycle | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F044` | payments-core | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F046` | payments-core | test | 1 file: `tests/Feature/Commerce/GatewayCallbackDestinationTest.php` |
| `P4-F056` | inventory-stock | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F062` | pricing-discounts | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F063` | pricing-discounts | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F070` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F082` | refunds-returns | test | 1 file: `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php` |
| `P4-F096` | customer-identity | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F104` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F105` | flutter-contract | test | 1 file: `tests/Feature/Security/SettledOrderPaymentEchoTest.php` |
| `P4-F107` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F002` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F004` | cart | test | 1 file: `tests/Feature/Security/SessionHygieneTest.php` |
| `P4-F015` | checkout | register only | **named nowhere but the register itself** |
| `P4-F016` | checkout | register only | **named nowhere but the register itself** |
| `P4-F018` | checkout | test | 1 file: `tests/Feature/Commerce/WebCheckoutIntakeIdempotencyTest.php` |
| `P4-F022` | checkout | register only | **named nowhere but the register itself** |
| `P4-F024` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F025` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F027` | order-write | register only | **named nowhere but the register itself** |
| `P4-F029` | order-write | register only | **named nowhere but the register itself** |
| `P4-F031` | order-write | register only | **named nowhere but the register itself** |
| `P4-F033` | order-lifecycle | test | 1 file: `tests/Unit/Ui/Ord008FulfilmentStageScreenTest.php` |
| `P4-F035` | order-lifecycle | register only | **named nowhere but the register itself** |
| `P4-F036` | order-lifecycle | test | 1 file: `tests/Feature/Security/Gap135ShopperFulfilmentTransitionTest.php` |
| `P4-F040` | order-lifecycle | register only | **named nowhere but the register itself** |
| `P4-F042` | order-lifecycle | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F043` | order-lifecycle | test | 1 file: `tests/Unit/Commerce/Gap135OrderBirthStateTest.php` |
| `P4-F050` | payments-gateways | register only | **named nowhere but the register itself** |
| `P4-F055` | inventory-stock | register only | **named nowhere but the register itself** |
| `P4-F059` | inventory-stock | register only | **named nowhere but the register itself** |
| `P4-F061` | pricing-discounts | test | 1 file: `tests/Feature/Commerce/CouponListShowsItsStatusTest.php` |
| `P4-F064` | pricing-discounts | register only | **named nowhere but the register itself** |
| `P4-F065` | pricing-discounts | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F069` | pricing-discounts | register only | **named nowhere but the register itself** |
| `P4-F074` | tax-shipping | test | 3 files: `tests/Feature/Commerce/TaxBandPriorityOrderingTest.php`, `tests/Support/Security/bin/run-mysql-verifications.sh`, `tests/Support/Security/bin/verify-tax-band-priority-ordering-on-mysql.php` |
| `P4-F075` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F076` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F083` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F087` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F094` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F098` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F101` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F106` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F108` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F109` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F110` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F111` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F112` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F113` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F114` | flutter-contract | test | 2 files: `tests/Contract/FlutterOrderJourneyContractTest.php`, `tests/Unit/Security/Gap125LogoutStatusCensusTest.php` |
| `P4-F115` | flutter-contract | register only | **named nowhere but the register itself** |
| `P4-F116` | flutter-contract | register only | **named nowhere but the register itself** |
| `P4-F003` | cart | register only | **named nowhere but the register itself** |
| `P4-F005` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F006` | cart | register only | **named nowhere but the register itself** |
| `P4-F007` | cart | register only | **named nowhere but the register itself** |
| `P4-F008` | cart | register only | **named nowhere but the register itself** |
| `P4-F009` | cart | register only | **named nowhere but the register itself** |
| `P4-F011` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F013` | cart | register only | **named nowhere but the register itself** |
| `P4-F019` | checkout | register only | **named nowhere but the register itself** |
| `P4-F020` | checkout | register only | **named nowhere but the register itself** |
| `P4-F021` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F028` | order-write | register only | **named nowhere but the register itself** |
| `P4-F038` | order-lifecycle | register only | **named nowhere but the register itself** |
| `P4-F039` | order-lifecycle | register only | **named nowhere but the register itself** |
| `P4-F047` | payments-core | register only | **named nowhere but the register itself** |
| `P4-F052` | payments-gateways | register only | **named nowhere but the register itself** |
| `P4-F053` | payments-gateways | register only | **named nowhere but the register itself** |
| `P4-F054` | payments-gateways | register only | **named nowhere but the register itself** |
| `P4-F058` | inventory-stock | register only | **named nowhere but the register itself** |
| `P4-F060` | inventory-stock | register only | **named nowhere but the register itself** |
| `P4-F073` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F077` | tax-shipping | test | 1 file: `tests/Feature/Commerce/ShippingQuoteForeignProductTest.php` |
| `P4-F078` | tax-shipping | test | 1 file: `tests/Feature/Commerce/DeliveryListIgnoresJurisdictionTest.php` |
| `P4-F079` | tax-shipping | register only | **named nowhere but the register itself** |
| `P4-F080` | tax-shipping | register only | **named nowhere but the register itself** |
| `P4-F081` | tax-shipping | register only | **named nowhere but the register itself** |
| `P4-F084` | refunds-returns | test | 1 file: `tests/Feature/Commerce/RefundStateMachineTest.php` |
| `P4-F086` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F089` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F093` | refunds-returns | register only | **named nowhere but the register itself** |
| `P4-F097` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F099` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F102` | customer-identity | register only | **named nowhere but the register itself** |
| `P4-F117` | flutter-contract | register only | **named nowhere but the register itself** |

