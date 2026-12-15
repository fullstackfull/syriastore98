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

Measured 2026-12-05 against the register's own confirmed sections.

| disposition | count | what it means |
|---|---|---|
| **undisposed** | **0** | named nowhere but the findings register — no test, no matrix row, no gap row |
| driven by a test | 47 | at least one file under `tests/` names the id |
| written disposition | 44 | named in the traceability matrix |
| registered | 3 | named in the gap register |
| **total confirmed** | **94** | the register's confirmed sections |

## 1. Undisposed — named nowhere but the register

None. Every confirmed finding is named by a test, the traceability matrix or the gap register.

## 2. Every confirmed finding, with where it is named

| id | domain | disposition | where |
|---|---|---|---|
| `P4-F001` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F014` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F023` | order-write | test | 1 file: `tests/Feature/Commerce/OrderTotalUsesTheStoresOwnPlanTest.php` |
| `P4-F026` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F032` | order-write | test | 3 files: `tests/Feature/Commerce/CodSettlementWorkflowTest.php`, `tests/Feature/Journeys/MerchantJourneyTest.php`, `tests/Support/Security/bin/verify-store-wallet-provisioning-on-mysql.php` |
| `P4-F034` | order-lifecycle | test | 1 file: `tests/Feature/Commerce/MerchantCancelRestockTest.php` |
| `P4-F037` | order-lifecycle | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F044` | payments-core | test | 2 files: `tests/Feature/Commerce/GatewayCancelReturnWritesNoOrderTest.php`, `tests/Support/bin/mutate-p4f144-aamarpay-cancel-leg.py` |
| `P4-F046` | payments-core | test | 2 files: `tests/Feature/Commerce/GatewayCallbackDestinationTest.php`, `tests/Unit/Payments/StorefrontBenefitLogCarriesNoProviderBodyTest.php` |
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
| `P4-F015` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F016` | checkout | test | 1 file: `tests/Feature/Journeys/CommerceJourneyTest.php` |
| `P4-F018` | checkout | test | 1 file: `tests/Feature/Commerce/WebCheckoutIntakeIdempotencyTest.php` |
| `P4-F022` | checkout | test | 1 file: `tests/Unit/Ui/CheckoutScriptSelectorsResolveTest.php` |
| `P4-F024` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F025` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F027` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F029` | order-write | test | 2 files: `tests/Feature/Commerce/ManualOrderProductCostTest.php`, `tests/Support/bin/mutate-p04-f029-product-cost.py` |
| `P4-F031` | order-write | test | 3 files: `tests/Feature/Commerce/CodSettlementWorkflowTest.php`, `tests/Feature/Commerce/ManualOrderStoreResolutionTest.php`, `tests/Support/bin/mutate-p04-f031-f059-order-writer.py` |
| `P4-F033` | order-lifecycle | test | 6 files: `tests/Feature/Merchant/OrderStatusToastTellsTheTruthTest.php`, `tests/Support/bin/mutate-inv008-dispatch-queue.py`, `tests/Support/bin/mutate-p04-order-status-toast.py` +3 more |
| `P4-F035` | order-lifecycle | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F036` | order-lifecycle | test | 1 file: `tests/Feature/Security/Gap135ShopperFulfilmentTransitionTest.php` |
| `P4-F040` | order-lifecycle | test | 2 files: `tests/Feature/Merchant/OrderStatusToastTellsTheTruthTest.php`, `tests/Support/bin/mutate-p04-order-status-toast.py` |
| `P4-F042` | order-lifecycle | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F043` | order-lifecycle | test | 1 file: `tests/Unit/Commerce/Gap135OrderBirthStateTest.php` |
| `P4-F050` | payments-gateways | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F055` | inventory-stock | gap | named in `MASTER-PLAN-GAP-REGISTER.md` |
| `P4-F059` | inventory-stock | test | 2 files: `tests/Feature/Commerce/ManualOrderStoreResolutionTest.php`, `tests/Support/bin/mutate-p04-f031-f059-order-writer.py` |
| `P4-F061` | pricing-discounts | test | 1 file: `tests/Feature/Commerce/CouponListShowsItsStatusTest.php` |
| `P4-F064` | pricing-discounts | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F065` | pricing-discounts | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F069` | pricing-discounts | test | 2 files: `tests/Feature/Commerce/Price069ModuleLinePriceBothReadersTest.php`, `tests/Feature/Commerce/PricingModulePremiseTest.php` |
| `P4-F074` | tax-shipping | test | 3 files: `tests/Feature/Commerce/TaxBandPriorityOrderingTest.php`, `tests/Support/Security/bin/run-mysql-verifications.sh`, `tests/Support/Security/bin/verify-tax-band-priority-ordering-on-mysql.php` |
| `P4-F075` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F076` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F083` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F087` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F094` | customer-identity | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F098` | customer-identity | test | 2 files: `tests/Feature/Commerce/StorefrontAddressLabelTest.php`, `tests/Support/bin/mutate-p04-address-label-and-instructions.py` |
| `P4-F101` | customer-identity | test | 1 file: `tests/Support/bin/mutate-social-login-cross-store.py` |
| `P4-F106` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F108` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F109` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F110` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F111` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F112` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F113` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F114` | flutter-contract | test | 2 files: `tests/Contract/FlutterOrderJourneyContractTest.php`, `tests/Unit/Security/Gap125LogoutStatusCensusTest.php` |
| `P4-F115` | flutter-contract | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F116` | flutter-contract | test | 1 file: `tests/Feature/Commerce/ManualOrderPickerStockFieldsTest.php` |
| `P4-F003` | cart | test | 4 files: `tests/Feature/Security/CartStoreResolutionClusterTest.php`, `tests/Support/bin/mutate-p01-g3-journey-sweep.py`, `tests/Support/bin/mutate-p4-cart-store-resolution.py` +1 more |
| `P4-F005` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F006` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F007` | cart | test | 3 files: `tests/Feature/Commerce/CartHandlersOnAnUnknownSlugTest.php`, `tests/Support/bin/mutate-p04-unknown-slug-guards.py`, `tests/Support/bin/mutate-p4-cart-store-resolution.py` |
| `P4-F008` | cart | test | 2 files: `tests/Feature/Security/CartStoreResolutionClusterTest.php`, `tests/Support/bin/mutate-p4-cart-store-resolution.py` |
| `P4-F009` | cart | test | 2 files: `tests/Feature/Commerce/CartHandlersOnAnUnknownSlugTest.php`, `tests/Support/bin/mutate-p04-unknown-slug-guards.py` |
| `P4-F011` | cart | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F013` | cart | test | 2 files: `tests/Feature/Security/CartStoreResolutionClusterTest.php`, `tests/Support/bin/mutate-p4-cart-store-resolution.py` |
| `P4-F019` | checkout | test | 1 file: `tests/Feature/Commerce/CartHandlersOnAnUnknownSlugTest.php` |
| `P4-F020` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F021` | checkout | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F028` | order-write | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F038` | order-lifecycle | test | 3 files: `tests/Feature/Merchant/OrderStatusToastTellsTheTruthTest.php`, `tests/Feature/Security/AdminApiStatusChangeAnswersTruthfullyTest.php`, `tests/Support/bin/mutate-p04-status-change-truthfulness.py` |
| `P4-F039` | order-lifecycle | test | 2 files: `tests/Feature/Security/AdminApiStatusChangeAnswersTruthfullyTest.php`, `tests/Support/bin/mutate-p04-status-change-truthfulness.py` |
| `P4-F047` | payments-core | test | 1 file: `tests/Support/bin/mutate-p04-gateway-pending-default.py` |
| `P4-F052` | payments-gateways | test | 1 file: `tests/Unit/Payments/UnverifiedGatewayDefaultIsTheOwnersTest.php` |
| `P4-F053` | payments-gateways | test | 2 files: `tests/Support/bin/mutate-p04-gateway-pending-default.py`, `tests/Unit/Payments/CinetPayNotifyIsDeadCodeTest.php` |
| `P4-F054` | payments-gateways | test | 1 file: `tests/Unit/Commerce/DeadPaymentConfigIsStillDeadTest.php` |
| `P4-F058` | inventory-stock | gap | named in `MASTER-PLAN-GAP-REGISTER.md` |
| `P4-F060` | inventory-stock | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F073` | tax-shipping | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F077` | tax-shipping | test | 1 file: `tests/Feature/Commerce/ShippingQuoteForeignProductTest.php` |
| `P4-F078` | tax-shipping | test | 1 file: `tests/Feature/Commerce/DeliveryListIgnoresJurisdictionTest.php` |
| `P4-F079` | tax-shipping | test | 3 files: `tests/Feature/Commerce/GuestTaxEndpointTest.php`, `tests/Feature/Storefront/SearchDoesNotOfferUnpublishedProductsTest.php`, `tests/Support/bin/mutate-p04-f079-guest-tax.py` |
| `P4-F080` | tax-shipping | test | 1 file: `tests/Feature/Commerce/TaxOptionTaxIdOwnershipTest.php` |
| `P4-F081` | tax-shipping | test | 1 file: `tests/Unit/Commerce/NoDebugLoggingOnCommercePathsTest.php` |
| `P4-F084` | refunds-returns | test | 1 file: `tests/Feature/Commerce/RefundStateMachineTest.php` |
| `P4-F086` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F089` | refunds-returns | matrix | named in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` |
| `P4-F093` | refunds-returns | test | 2 files: `tests/Feature/Commerce/RefundRequestNotifiesMerchantTest.php`, `tests/Support/bin/mutate-p4f093-refund-notification.py` |
| `P4-F097` | customer-identity | test | 2 files: `tests/Feature/Commerce/StorefrontAddressLabelTest.php`, `tests/Support/bin/mutate-p04-address-label-and-instructions.py` |
| `P4-F099` | customer-identity | gap | named in `MASTER-PLAN-GAP-REGISTER.md` |
| `P4-F102` | customer-identity | test | 2 files: `tests/Feature/Security/CustomerPasswordChangeHandlerTest.php`, `tests/Support/bin/mutate-p04-customer-password-change.py` |
| `P4-F117` | flutter-contract | test | 1 file: `tests/Unit/Security/ApiExceptionMessageEchoTest.php` |

