# Phase 04 — commerce findings register

Generated from the P4-0 commerce inventory: 12 domains inventoried in parallel, then **every**
claimed defect handed to an independent reviewer instructed to **refute** it. 129 agents,
5,734 tool calls. The reviewers are the reason this register is usable: they **refuted 17**
claims and found **6** already tracked, so the queue below is 94 findings rather than 117.

**This register is a claim about the code, not a record of work done.** A row is evidence that
somebody read the code and somebody else tried and failed to talk them out of it. It is *not*
a measured runtime observation unless the row says so, and no row is closed until a test fails
against the defect and passes against the fix.

| | count |
|---|---|
| claims inventoried | 117 |
| **CONFIRMED** | **94** |
| — high | 18 |
| — medium | 42 |
| — low / info | 34 |
| REFUTED by review | 17 |
| already tracked elsewhere | 6 |

Per-domain detail, including each reviewer's corrected statement of the defect and the
failing test it asks for, is in `findings/<domain>.md`.

## High severity — confirmed (18)

| id | domain | finding |
|---|---|---|
| **P4-F001** | cart | A `flat` coupon is subtracted once per cart LINE, so the discount scales with the number of lines |
| **P4-F014** | checkout | PaymentService::getProductStatus prices storefront COD / bank-transfer orders from an arbitrary foreign merchant's plan |
| **P4-F023** | order-write | ordersave excludes the product subtotal from orders.final_price on the shipping-on branch — but the live arm is :9625, and the plan it branches on is the platform admin's, not the store's |
| **P4-F026** | order-write | place_order and ordersave write the Order row and its four child tables with no transaction — confirmed, with a deterministic caller-controlled trigger the claimant did not find |
| **P4-F032** | order-write | An order in a wallet-less store writes no financial record and loses the wallet credit permanently — confirmed, and the premise is stronger than claimed |
| **P4-F034** | order-lifecycle | Merchant-side cancellation never credits stock back; only the storefront customer door restocks |
| **P4-F037** | order-lifecycle | CONFIRMED: `api/admin/status-change` has no `Manage Order` check, and its cancel branch is money-bearing |
| **P4-F044** | payments-core | Gateway cancel returns land on the generic storefront order writer: an order row and a stock decrement for a payment that never happened |
| **P4-F046** | payments-core | Storefront Benefit/Tap charge sets its server-to-server callback to a hardcoded public webhook.site bin, and the storefront return performs no capture verification for 'benefit' at all |
| **P4-F056** | inventory-stock | Delivery Syria webhook: return/cancel limbs restore no stock, and the return limb permanently shuts every remaining automated restock door |
| **P4-F062** | pricing-discounts | CONFIRMED (reachability corrected): the cart's per-row coupon arithmetic has no minimum_spend/maximum_spend gate, and that figure becomes orders.final_price for cod and bank_transfer — reac… |
| **P4-F063** | pricing-discounts | Flat coupon is subtracted once per cart ROW; apply_coupon's common tail reports that N-fold figure as final_price while `amount` stays the single subtraction |
| **P4-F070** | tax-shipping | Jurisdiction-restricted tax methods are charged to non-matching shoppers when price_type is not 'inclusive' — CONFIRMED, with a narrower mechanism than claimed and prior art the claimant mi… |
| **P4-F082** | refunds-returns | Returning a second distinct line re-subtracts the first line's value from the already-reduced order total, driving final_price negative |
| **P4-F096** | customer-identity | Guest-checkout validation failure returns a RedirectResponse that processOrder dereferences as a Customer |
| **P4-F104** | flutter-contract | App's Return transition writes return_status=2 without restocking, leaving no UI-reachable way to credit the stock back |
| **P4-F105** | flutter-contract | CONFIRMED: /api/admin/orders/update-status writes delivered_status with no transition guard, and its Return arm stamps return_status=2 without restocking, which silently disarms the web's r… |
| **P4-F107** | flutter-contract | DELETE /api/admin/deleteorder hard-deletes an order and its tax/coupon/billing rows with no permission check, reachable by any permissionless staff token |

## Medium severity — confirmed (42)

| id | domain | finding |
|---|---|---|
| P4-F002 | cart | `api/{slug}/cart-check-guest` discloses any tenant's product and per-variant stock to any Sanctum token holder |
| P4-F004 | cart | Guest basket is written under session()->getId() but read from the `cart` cookie; the first add after the session id changes orphans the existing rows |
| P4-F015 | checkout | Web checkout dispatches any of 52 payment types with no per-store enablement check — CONFIRMED, severity corrected to medium |
| P4-F016 | checkout | Guest checkout billing-validation failure dereferences a RedirectResponse and 500s instead of refusing |
| P4-F018 | checkout | COD/bank-transfer web order writer (PaymentService::getProductStatus) has no double-submit control and is outside the order-writer census's root |
| P4-F022 | checkout | Checkout's city-list hold gates on $('#state'), an element the checkout page never renders |
| P4-F024 | order-write | ApiController::ordersave resolves the shipping-governing Plan twice from different tenants in one request; the charge side reads the first type-admin row, not … |
| P4-F025 | order-write | OrderController::store writes orders.customer_id with no store predicate — the API twin's guard was never ported to the web form |
| P4-F027 | order-write | Web COD / bank-transfer checkout (PaymentService::getProductStatus) has no duplicate-submission claim, and the replay census's completeness assertion does not … |
| P4-F029 | order-write | CONFIRMED (with two corrections): OrderFinancialService reads `qty`, the three merchant-side order writers key `quantity`, so product_cost is 0 and gross_profi… |
| P4-F031 | order-write | CONFIRMED: OrderController::store writes an order, a stock decrement and (when Paid) all three money tables into fallback store 1 for an operator who chose no … |
| P4-F033 | order-lifecycle | Order::order_status_change() has no from-state rules; the order board is the one merchant surface that offers a forward move on a Cancelled or Returned card |
| P4-F035 | order-lifecycle | Storefront order-detail page ships the cancel handler without the cancel button, so the only restocking cancellation path is unreachable for non-auction orders |
| P4-F036 | order-lifecycle | A shopper can set their own order to delivered through the storefront API, unlocking product_return's stock credit and the refund request |
| P4-F040 | order-lifecycle | Merchant order detail offers "Cancel Order" at four statuses the writer always refuses, with an untranslated message asserting the order was delivered |
| P4-F042 | order-lifecycle | Delivery Syria webhook: no transition rules, and its Return arm writes return_status = 2 without restocking, which closes both of the merchant's restock doors |
| P4-F043 | order-lifecycle | `Api\ApiController::ordersave` writes `delivered_status` from request input — an order can be born Delivered, bypassing the fulfilment gate on refunds and retu… |
| P4-F050 | payments-gateways | CyberSource storefront checkout: the initiator's blob omits the store_id the return handler dereferences above its try — real, measured, but already ledger row… |
| P4-F055 | inventory-stock | Merchant-side order cancellation restores no stock; only the storefront customer door does |
| P4-F059 | inventory-stock | CONFIRMED: OrderController::store refuses every untracked product, and on a default store (stock_management = 'off') that is every simple product |
| P4-F061 | pricing-discounts | coupons.status is written by every coupon editor and read by no gate — deactivating a store coupon does not stop it discounting |
| P4-F064 | pricing-discounts | Guest coupon re-check in PaymentService::getProductStatus crashes the cod/bank_transfer web checkout |
| P4-F065 | pricing-discounts | Flutter merchant API coupon writes (AddCoupon/UpdateCoupon/DeleteCoupon) enforce tenancy but no permission — confirmed, with two corrections to the claim |
| P4-F069 | pricing-discounts | ProductPricing and WholesaleProduct rewrite the cart line price in both readers with zero test coverage — CONFIRMED, with two evidence corrections |
| P4-F074 | tax-shipping | Tax banding diverges between the catalogue engine and the cart/checkout engine, and `priority` sorts lexicographically |
| P4-F075 | tax-shipping | Six Flutter admin-API tax/shipping write handlers carry a tenant control and no permission check — CONFIRMED, and it is the "larger slice" the Phase 02 decisio… |
| P4-F076 | tax-shipping | Saving a shipping zone with every shipping method deselected is a 500 (ShippingZoneController::update has no validation) |
| P4-F083 | refunds-returns | Refund restock does not consult Order::LINE_STOCK_RESTORED, so a line credited by product_return is credited again by RefundStock |
| P4-F087 | refunds-returns | Refund approve / reject / restock / payout record no actor; four state-changing mutators attribute nothing |
| P4-F094 | customer-identity | Storefront checkout's "Create an account?" checkbox submits an empty value, so the registration branch at PaymentController:2026 is unreachable from the shippe… |
| P4-F098 | customer-identity | saveAddress silently discards the storefront address form's delivery-instructions field (and address_type with it) |
| P4-F101 | customer-identity | Unscoped `social_id` customer lookup in the social sign-in modules — CONFIRMED, and it is three of eight, not two of seven |
| P4-F106 | flutter-contract | GET /api/admin/vieworder serves the full order document — money and billing PII — with a tenancy predicate only and no permission gate; its sibling api/admin/o… |
| P4-F108 | flutter-contract | POST /api/admin/assignOrders writes driver assignment and commission rows with no permission check — CONFIRMED |
| P4-F109 | flutter-contract | DeliveryBoyApiController enforces ownership but no permission, while its web twin requires five permissions — same defect shape already closed for AddCustomer … |
| P4-F110 | flutter-contract | CONFIRMED: the admin-API order-note create/delete pair has no permission gate, while its web twin requires 'Create Order Note' / 'Delete Order Note' |
| P4-F111 | flutter-contract | searchProductsByName and SearchProduct serve products.cost_price with no Manage Products gate |
| P4-F112 | flutter-contract | CONFIRMED (broader than claimed): POST /api/admin/searchdata?type=order dumps whole Order rows with no permission gate — the same money OrderList gates on ['Ma… |
| P4-F113 | flutter-contract | CONFIRMED: customerlist, customer/orders, searchCustomerByName and destroyCustomer carry no permission check — and an existing test pins the gap at 200 |
| P4-F114 | flutter-contract | POST /api/admin/update-customer answers 401 to merchant staff, forcing a logout in the shipped app |
| P4-F115 | flutter-contract | API cancellation leaves a prepaid order's wallet credit in place; the web cancel reverses it |
| P4-F116 | flutter-contract | Manual-order product picker reads the stale stock_status column (client-side only; the searchProductsByName half of the claim is wrong) |

## Low / informational — confirmed (34)

| id | domain | finding |
|---|---|---|
| P4-F003 | cart | Web cart writer product_cartlist never binds the signed-in customer to the slug store — real and uncovered, but only on that one writer |
| P4-F005 | cart | `quantity_type=remove` on the guest web cart reports success and removes nothing (real, but low — no shipped client emits it and the real removal route works) |
| P4-F006 | cart | Unknown variant_id crashes both quantity-change handlers before the cart-row guard; the 500-vs-200 split is a platform-wide product_variants existence oracle |
| P4-F007 | cart | CartController::product_cartlist dereferences a null store for an unknown slug — confirmed, but it is one of six such handlers in the file, not an outlier |
| P4-F008 | cart | `abandon_carts_destroy` dereferences a null store where its own sibling fails closed explicitly |
| P4-F009 | cart | `cart_remove` returns `{status:1}` without deleting when `getStore()` resolves nothing — real and uncovered, but the "absent slug" half is wrong and the only s… |
| P4-F011 | cart | Login cart merge creates a duplicate line when the customer already holds the same product |
| P4-F013 | cart | get_tax_data really does resolve a caller-supplied product id with no store predicate — but the claimed sale_price disclosure is structurally blocked, and the … |
| P4-F019 | checkout | Checkout endpoints dereference a null store for an unknown slug (confirmed; severity low, not medium) |
| P4-F020 | checkout | processBillingInfo dereferences eight unguarded billing keys before any validator runs — CONFIRMED, with corrections |
| P4-F021 | checkout | get_shipping_method reads any customer's delivery address by id and replaces the request's whole billing_info, which then lands in the order |
| P4-F028 | order-write | ordersave discards the per-customer order reference it computes, but the blast radius and the is_guest half of the claim are overstated |
| P4-F038 | order-lifecycle | `api/admin/status-change` reports a refused status change as a success envelope |
| P4-F039 | order-lifecycle | `api/admin/status-change` labels the status it wrote one rung too far up the ladder (4→'pickedup', 5→'shipped', 6→'delivered') — real, uncovered, but no client… |
| P4-F047 | payments-core | PhonePe's capture check on the generic storefront return sources its gateway credentials from the route slug's store, while the order is written to the checkou… |
| P4-F052 | payments-gateways | PhonePe's and Tap's provider confirmations are never recorded, so the generic storefront writer writes Pending — real, but it is the accepted default for ~45 g… |
| P4-F053 | payments-gateways | CinetPay notify_url is unrouted-in-practice vendor sample that cannot record a capture — CONFIRMED on substance, but severity is low: the plan arm is currency-… |
| P4-F054 | payments-gateways | PaymentService::paymentConfig() is dead code with an uninitialised variable and a dangling PayPal setting name |
| P4-F058 | inventory-stock | Cancellation restock writes LINE_STOCK_RESTORED but never reads it; order_return_request has no delivered_status gate, so return-then-cancel double-credits whe… |
| P4-F060 | inventory-stock | ProductController::update's choice_no variant upsert creates ProductVariant rows with no store_id — real and uncovered, but two of the claim's supporting citat… |
| P4-F073 | tax-shipping | Shipping-quote and apply_coupon read an arbitrary customer's DeliveryAddress by caller-supplied id — real and uncovered, but it is a tax-band inference channel… |
| P4-F077 | tax-shipping | The 'Delivery Syria' shipping branch weighs a cart line with an unscoped Product::find() while the flat-rate branch two lines below refuses the same line |
| P4-F078 | tax-shipping | Storefront API delivery_list resolves the shipping zone with no country/state predicate |
| P4-F079 | tax-shipping | CONFIRMED: Api\ApiController::tax_guest() never passes a tax group to Tax::TaxCount(), so POST /api/{slug}/tax-guest returns zero tax for every store, product … |
| P4-F080 | tax-shipping | taxSettings persists an unvalidated caller-supplied tax_id — real and uncovered, but zero impact; the same five lines hide a worse correctness bug |
| P4-F081 | tax-shipping | Debug logging left on the shipping-quote path (CartController:621) — real, uncovered, under-scoped |
| P4-F084 | refunds-returns | Accept → RefundStock → Cancel double-counts the returned units: the stock credit is never reversed and the order's allowance is never consumed |
| P4-F086 | refunds-returns | The three OrderRefundSetting toggles are never read server-side: RefundStock, RefundAmonut and order_refund_request each ignore the policy their Blade gate enf… |
| P4-F089 | refunds-returns | OrderRefundController::index() lacks the operator limb its five mutator siblings carry, locking the platform operator out of GET /refund-request |
| P4-F093 | refunds-returns | A shopper-initiated refund request reaches the merchant with no notification — but the claim's cited contrast is wrong and the merchant-side half is overstated |
| P4-F097 | customer-identity | The storefront address book validates `address_type` as required and then drops it in mass assignment — plus the same bug on `instructions` |
| P4-F099 | customer-identity | Two live handlers resolve a `DeliveryAddress` by caller-supplied id with no ownership or tenant predicate |
| P4-F102 | customer-identity | CONFIRMED (with corrections): `AccountProfileController::password_change`'s else arm dereferences the `web` guard on a `customers`-gated storefront route |
| P4-F117 | flutter-contract | Three api/admin commerce handlers concatenate $e->getMessage() into the JSON response body — confirmed, uncovered, and 20 sites not 3 |

## Refuted by review (17) — do not re-raise these

Each of these was claimed by a domain inventory agent and **killed** by an independent
reviewer. The reviewer's reasoning is in the per-domain file. They are listed here so the
next reader does not spend the same effort twice.

| id | domain | claim, and why it fell |
|---|---|---|
| P4-F010 | cart | `cartClear`'s signed-in arm has no store predicate — but it is neither unique nor an independent defect |
| P4-F012 | cart | `carts.price` is written by five disagreeing paths, is never read, and is an INTEGER column |
| P4-F030 | order-write | Manual-order return: the refusal is documented and pinned by a named test, and the approval path credits no money |
| P4-F041 | order-lifecycle | Return approval without a delivery/request precondition is the asserted, tested behaviour — not an uncovered defect |
| P4-F045 | payments-core | Tap isset() gate on the storefront return: code reading accurate, but it gates nothing — the skipped path is the owner-decided, test-pinned unverified-gateway baseline |
| P4-F048 | payments-gateways | CyberSource storefront return never inspects the gateway's answer |
| P4-F049 | payments-gateways | CyberSource storefront arm: the caller-chosen store_id selects no credentials at all, and the request cannot authenticate — the claimed credential-selection and charge mechanism does not exist |
| P4-F057 | inventory-stock | Return approval credits stock without consulting StockMovement::movedOutFor() |
| P4-F066 | pricing-discounts | AddCoupon's missing percentage cap is a validator-consistency gap, not a free-basket defect: max:100 already permits 100, and a 100% coupon zeroing every line is pinned as intended behaviour |
| P4-F067 | pricing-discounts | SetNumber() double-application in apply_coupon's tail is real, but its output reaches no reader: the tax line the claim names is written through an id that exists nowhere in the repository |
| P4-F072 | tax-shipping | CartController::get_tax_data() unscoped Product::find() leaking another tenant's sale_price |
| P4-F088 | refunds-returns | Order::LINE_STOCK_CARRIED is written by the replacement service and read by no stock path |
| P4-F090 | refunds-returns | canManageRefunds()'s byte-exact operator comparison is a pinned owner decision, and the proposed fix would broaden operator permissions on five money-moving mutators |
| P4-F092 | refunds-returns | The shopper's return list prints the raw English refund status in both locales |
| P4-F095 | customer-identity | REFUTED — the facade at PaymentController:2840 is unimported, so no broker is ever reached: the line throws a class-not-found Error that the surrounding catch swallows |
| P4-F100 | customer-identity | Per-store SMTP override via legacy `mail.driver` keys IS honoured by Laravel 11 — the claim inverts the actual failure mode |
| P4-F103 | customer-identity | `add_newsletter` guard mismatch — REFUTED: the handler is dead code whose insert always fails, and the one live limb is already recorded |

## Already tracked elsewhere (6)

| id | domain | finding |
|---|---|---|
| P4-F017 | checkout | storefront place.order points at a missing OrderController method |
| P4-F051 | payments-gateways | CyberSource storefront credential-key mismatch is real but is already tracked as ledger row F91, and the severity is wrong |
| P4-F068 | pricing-discounts | Coupon code uniqueness is global across all tenants on the web and absent entirely on the Flutter API |
| P4-F071 | tax-shipping | place_order's `tax_info` read is real but already pinned by a green blocking test — and the claim's money impact is backwards: the tax IS charged, and implementing the claimed fix would overcharge it… |
| P4-F085 | refunds-returns | order_refunds.product_refund_id VARCHAR(255) overflow — real mechanism, but a recorded owner-BLOCKED finding (P1-ORD-11) with the money/stock paths already guarded, and the claimed trigger arithmetic… |
| P4-F091 | refunds-returns | Route::resource('refund-request') registers five verbs the controller does not implement |


---

## Found during Phase 04 engineering, after the inventory

The inventory above is what 12 reading agents and their reviewers found. These were found by
*building the fixtures*, which is a different instrument: a test has to make the code do the thing,
and that is where a claim about the code meets the code's actual behaviour.

| id | domain | severity | finding |
|---|---|---|---|
| **P4-F118** | pricing-discounts | HIGH | `fixed product discount` gives the discount to the products **not** named in `applied_product`, and an empty `exclude_categories` refuses every line — **DECIDED BY THE OWNER AND FIXED 2026-12-06** |
| **P4-F119** | storefront-catalogue | HIGH | **Editing** a variant product empties its storefront variant selectors, so the product silently stops selling — FIXED in this branch |
| **P4-F120** | pricing-discounts | MEDIUM | `orders.coupon_price` records the coupon's headline amount, not the discount actually given, when the coupon is worth more than the basket — **DECIDED BY THE OWNER 2026-12-06: the three columns stay as they are; the distinction is now named at both readers** |
| **P4-F121** | order-write | HIGH | `orders.product_price` / `final_price` truncated to whole currency units on `order-save` — up to 0.99 lost per order — FIXED in this branch |
| **P4-F122** | tax-shipping | MEDIUM | the cart sidebar quotes a shipping row from a plan no order writer will honour |
| **P4-F123** | customer-identity | MEDIUM | `Utility::CustomerAuthCheck()` memoised its answer in process statics keyed on nothing — it decides which cart reader prices a basket — FIXED in this branch |
| **P4-F124** | order-lifecycle | MEDIUM | an app-side cancel writes no `payment_status`, so `OrderObserver` never reverses the order's wallet credit — **UNRESOLVED**, design in `docs/finance/P4-F124-LEDGER-SEMANTICS.md` |
| **P4-F125** | order-lifecycle | HIGH | three more cancel doors restored no stock; two of them reverse the wallet and lose the goods — the inverse of P4-F124 — FIXED in this branch |
| **P4-F126** | order-write | MEDIUM | two manual-order writers accept `payment_type=cod` with `payment_status=Paid`, bypassing the verification seam and crediting the wallet at creation — the condition D-06 forbids — RECORDED |
| **P4-F127** | refunds-returns | MEDIUM | a refund never touches `orders.payment_status`, `store_order_financials` or the wallet: a fully refunded order stays `Paid` and keeps its credit — RECORDED |
| **P4-F128** | order-lifecycle | MEDIUM | `StoreFinanceController::updateFinancialPaymentStatus()` moves the wallet without touching the order, so the two can diverge permanently with no reconciliation — RECORDED |
| **P4-F129** | documentation | MEDIUM | `OrderFinancialService` and the backfill assessment claim twenty order-write sites write `'succeeded'` to `orders`; every one is `PlanOrder`. One read-only production query settles it — RECORDED |

### P4-F118 — the `fixed product discount` arm does not do what the merchant form says

Measured while writing `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line`,
whose fixture had to be built around it. The live arm is `Cart::getCouponTotalAmount()`'s `fixed product discount` branch (cited by METHOD
from 2026-12-06: this read `Cart.php:1115-1123` and the arm has since moved several hundred lines,
so the citation sent readers into the tax helper above it):

```php
if (! in_array($productId, $exclude_product) && ! in_array($productId, $coupon_applied)) {
```

Three separate things are wrong, and only the first is obvious from reading:

1. **The membership test is inverted.** A product named in `applied_product` is the one product
   that does *not* get the discount. Measured: a coupon naming product A, on a basket of A, B and C,
   discounted **B and C**.
2. **The other four arms are unreachable.** Each needs some `count(explode(',', $column)) == 0`,
   and `count(explode(',', ''))` is **1**, never 0. Only the first arm can ever fire, so the
   `applied_categories`-only and `applied_product`-only configurations the merchant form offers do
   not exist at runtime.
3. **An empty `exclude_categories` refuses everything.** The arm's last limb is
   `! in_array($categoryId, $exclude_categories)`; with an empty column that is
   `in_array(null, [''])`, which PHP 8 evaluates as **true**. A product with no category, or a
   coupon with no exclusions, silently discounts nothing. This is why the first version of the
   fixture measured 0.00 and looked like a test bug.

**Not fixed when recorded, deliberately.** It changes which of a merchant's products their existing
coupons apply to — live catalogue behaviour, not an internal arithmetic — so it was an owner
decision, and bundling it with the flat-coupon arithmetic would have made both impossible to review.
Current behaviour was pinned by the test above so that whichever way the decision went, the change
would be visible.

**DECIDED AND FIXED, 2026-12-06.** Owner decision, verbatim: *"A `fixed product discount` coupon
applies to the products it NAMES, minus any the merchant has excluded. Fix both sites and unify
them."* The ground given with it: *"the charge's predicate is **inverted** … it is not a defensible
alternative scope rule, it is a sign error, and the merchant form's own label (applied products)
says so. The preview is right about direction and wrong about exclusions."* And on the cost of
re-pricing: *"financial correctness ranks above backward compatibility in this phase's order, and
the present behaviour is not a compatible contract but a wrong number … **No backfill of existing
orders** — historical rows stay exactly as recorded."*

Implemented as ONE predicate, `App\Support\Commerce\FixedProductDiscountScope::appliesTo()`:
exclusions first, then the named sets, and a coupon naming nothing applies to everything. **There
were THREE copies of the scope rule, not two** — `Cart::getCouponTotalAmount()`'s arm and *both*
nests in `Api\ApiController::apply_coupon()` (the second in the `$shipping_Methods != null` arm,
found by this lane's own `$coupon_applied` census after the first two were unified). All three now
call it, 212 and 218 lines of nested condition replaced by one call each. Defects (1), (2) and (3)
above are closed **by construction**: there is one predicate so there is no inversion to disagree
about, no unreachable arm, and an empty exclusion column yields an empty id list rather than `['']`.

**The first decision did not settle the AMOUNT, and a SECOND RULING THE SAME DAY DID: *"the CHARGE
is correct and the PREVIEW is wrong. Fix the preview."*** The two sites also disagreed about how
much came off each matching line — `apply_coupon()` multiplied the configured figure by the line's
quantity, `Cart::getCouponTotalAmount()` took it once per line — so on a two-unit line with the
coupon at 10.00 the preview **offered 20.00 and the charge took 10.00**. The ground, from the
codebase rather than from preference: per line is the established semantic, pinned by name in
`MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line`, and the preview was
the outlier *on the side that overstates what the shopper receives*, which misleads at the moment of
payment. The expression moved into `FixedProductDiscountScope::lineTotalAfter()` — the charge's
subtraction and the charge's `max(0, …)` floor, unchanged — and all three sites call it, so there is
now **one scope and one amount**. `FixedProductDiscountTwoAnswersTest`'s divergence case became
`::test_the_two_sites_take_the_same_amount_on_a_line_with_a_quantity` (both 10.00 where the preview
offered 20.00), its shared-predicate census gained the amount axis, and a new case covers a coupon
worth more than the line: **both sides now cap at the line** where the preview had no floor at all
and would have put a negative line price into its own `array_sum()`.

**AND THAT CLOSED THE `GAP-1401` EXCEPTION ON THE GATEWAY PATH.** Re-measured, same fixture, same
route: `coupon_price` and `applied_discount_amount` **14.00 → 7.00**, which is exactly what the
order lost, so *"the amount by which this order's stored total is lower"* now holds with nothing left
over; `final_price` 238.00 unchanged (the charge was the side that was already right);
`product_price` **207.64 → 200.64**. The 0.64 residue is the tax-allocated share of the discount —
the charge allocates 6.36 to the goods and 0.64 to the tax while the gateway's back-derivation adds
the whole coupon column into merchandise — and it is left alone because removing it is exactly the
component re-basing `P4-F120` ruled against. `AppliedCouponDiscount`'s exception entry is
**corrected, not deleted**: all three measured states are on the record, and in each the cap was too
high or exact, never too low, which is why none of it could ever raise a refund entitlement.

**Still out of scope, named in the predicate's docblock:** `coupon_limit_x_item`, and the preview's
flash-sale exemption, which the charge has no counterpart for — a *fourth* candidate divergence in
the same pair, to be measured under `P04-P2-03`'s preview-versus-charge sweep rather than assumed.

**The figures that moved, named rather than absorbed** (the decision required this explicitly):

| where | before | after |
|---|---|---|
| `FixedProductDiscountTwoAnswersTest` — charge, product the coupon NAMES | 0.00 | **10.00** |
| `FixedProductDiscountTwoAnswersTest` — charge, product it does not name | 10.00 | **0.00** |
| `FixedProductDiscountTwoAnswersTest` — preview on an EXCLUDED product | 10.00 accepted | **refused**, `status: 0` |
| `FixedProductDiscountTwoAnswersTest` — preview on a two-unit line (amount ruling) | 20.00 | **10.00**, the charge's figure |
| `FixedProductDiscountAppliedFigureTest` — `coupon_price` / `applied_discount_amount` (amount ruling) | 14.00 | **7.00** |
| `FixedProductDiscountAppliedFigureTest` — `final_price` (gateway return) | 245.00 | **238.00** |
| `FixedProductDiscountAppliedFigureTest` — `product_price` | 214.00 | **207.64**, then **200.64** after the amount ruling |
| `RecordedCouponDoesNotInflateMerchandiseTest` — `final_price` (`order-save`) | 100.00 | **93.00** |
| `RecordedCouponDoesNotInflateMerchandiseTest` — does the row reconcile | no, deliberately | **yes** |
| `MultiLineCouponArithmeticTest` — total on the 3-line basket | 20.00, earned by the two UNNAMED lines | **20.00**, earned by the two the coupon now names |

The last row is the one to read twice: the number did not move, the fixture did. It named one
product and measured the two that were not named; it now names two and measures those, so the
per-line property it exists for is still what 20.00 proves.

**And on `order-save` the fix closed an inconsistency class rather than moving a figure.** Measured
on both scopes, same route, same basket: a coupon that names the basket's product charges 93.00 and
records 7.00 (the row reconciles); a coupon that names something else charges 100.00 and records
**0.00**, because `apply_coupon()` answers `status: 0`, `$verified_coupon` stays empty and the money
columns come from the handler's own verdict (`P01-SEC-14` D1). So "a discount recorded but never
subtracted" — the shape `GAP-1401` was opened on — is no longer producible through that door.

### P4-F119 — editing a variant product makes it unsellable

Found while building the fixture for P4-1's "variant product renders no variant control" question.
That question had two answers, and separating them is the point:

1. **The dev fixture was wrong** — it stored `for_variation_1: "on"` where the merchant form posts
   the checkbox *value* `1` (`product/edit.blade.php:669`). Every test in the suite posts `1`. So
   the missing selector in the fixture was a **fixture gap**, now corrected.
2. **Underneath it was a real defect.** With the flag corrected the selectors appeared — and were
   **empty**.

`products.product_attribute` holds a `values` array per attribute, and **the two merchant forms
write different things into it**:

| form | what the browser submits | evidence |
|---|---|---|
| create | option **IDs** | `product/create.blade.php:861` — `<option … value="' + key + '">` |
| edit | **TERMS** | `product/edit.blade.php:689` — `<option @if(…) selected @endif>{{ $f }}</option>`, **no `value`** |

`ProductController` stores whichever arrives. The storefront partial resolved them with
`ProductAttributeOption::where('id', $p)` — an id lookup — so terms resolved to nothing.

**Measured on the running dev server**, flushing the `Cachable` product cache between reads:

```
values = ["1","2","3","4"]     Size -> [Select an option, S, M, L, M/L]
values = ["S","M","L","M/L"]   Size -> [Select an option]
```

The first probe said *ids don't work either* — because it read a **stale cached row**. That is the
trap CLAUDE.md names, and it nearly cost a wrong root cause.

**An empty selector is an unsellable product, not a cosmetic gap.** `front-theme.js:1237` serialises
`.variant_form` on change and writes the returned `variant_id` onto the add-to-cart button; with
nothing to select, `Cart::AddToCart` refuses at `app/Models/Cart.php:158-160` with *"Please Select a
variant in a product."* Nothing in the merchant UI reports it.

**Fixed on the read side** — `App\Support\Commerce\VariantOptionTerms` resolves either shape, with
the explicit `store_id` predicate the lookup never had (`ProductAttributeOption` is **not** in
`config/tenancy.php`'s `scoped_models`, so a bare term lookup would have offered another tenant's
options). Six tests in `tests/Feature/Storefront/VariantOptionsRenderTest.php`; reverting the
partial reddens **5 of 6**, and the one that stays green is the create-shape guard.

**The write-side divergence is the root cause and is NOT fixed here.** Normalising it means
converting terms to ids at save time and rewriting what is already stored — a data change on live
catalogues, for a defect whose symptom is a read. Recorded as the follow-up.

### P4-F120 — `orders.coupon_price` records the coupon's headline amount, not the discount given

Found by independent review of the P4-2 fix (and **not** fixed by it). `apply_coupon` reports
`amount` and `coupon_discount_amount` as the raw `$coupon->discount_amount`
(`ApiController.php:4917`, `:4928`), while the cart — correctly, after P4-2 — reports
`min(basket, discount_amount)`. They agree except when the coupon is worth more than the basket:

> A 40.00 basket with a flat 50.00 coupon writes `orders.coupon_price = 50.00` against a discount
> that was actually 40.00, beside `final_price = 0.00`. The row does not reconcile.

Pre-existing, unchanged by P4-2, and bounded: the **charge** is right (`final_price` is the cart's
figure), so no money moves wrongly. What is wrong is the financial record, and anything built on it
— merchant reporting, coupon analytics, `user_coupons.amount`. Fixing it changes a money column's
meaning on existing rows, so it is its own slice.

**DECIDED BY THE OWNER, 2026-12-06, AND THE DECISION IS TO LEAVE THE THREE COLUMNS ALONE.**
Verbatim: *"`applied_discount_amount` is the authoritative applied-discount figure, and
`orders.coupon_price` is the line-level component — not the total. Do not redefine `product_price`
as gross or `tax_price` as pre-coupon; three money columns that Phase 05 reads and one of which goes
out on `/vieworder` are not worth re-basing to make one column read more intuitively."*

**THE MEASUREMENT THE DECISION RESTS ON**, taken on this lane's cash-on-delivery fixture — 2 x
100.00 at 10% tax exclusive, 25.00 carriage, a 10% coupon, charged 245.00 without the coupon and
223.00 with it, so 22.00 really came off:

```
product_price   190.00   (200.00 less 10.00 of the discount)
tax_price        18.00   (20.00 less 2.00 of it)
delivery_price   25.00
coupon_price     10.00   the configured rate -- and the remaining 10.00 of the discount
final_price     223.00
```

`190 + 18 + 25 - 10 = 223`: **the row reconciles, and the whole 22.00 is reflected — distributed
across three columns rather than named in one.**

**AND THE FIXTURE CANNOT TELL YOU WHICH OF TWO THINGS THAT 10.00 IS — ACCEPTED BY THE OWNER
2026-12-06 AND RECORDED HERE, BESIDE THE RULING, BECAUSE IT IS WHERE THE NEXT READER WILL MEET IT.**
On this fixture the coupon's CONFIGURED value is `10` — a **rate**, because the coupon is 10% — and
the line-level COMPONENT of the applied discount is `10.00`, which is **money**. They are the same
number, and nothing in the figures above distinguishes them: the reconciliation `190 + 18 + 25 - 10
= 223` holds whichever of the two the column is taken to hold. The ruling says it is the
**component**, and that is what `AppliedCouponDiscount`, `OrderFinancialService::createForOrder()`
and `RefundIntegrityService::howTheTaxWasCharged()` are now written against — but **this fixture must
not be cited as the evidence for which one it is**, because it cannot be.

Why that matters here rather than as a pedantic note: a payload one layer up publishes the RATE
under a name that reads as money on exactly this coupon type (`P4-F150` —
`apply_coupon()`'s `coupon_discount_amount` is **10.00, the percent**, in the same response as
`amount` **22.00**, the money), and `App\Support\Commerce\PrintedCouponFigures` exists because
printing the wrong one of those two produced *"-22%"* for a 10% coupon. So "a 10 that could be
either" is a shape this codebase has already been bitten by twice, and a reader who assumes the
column holds the rate will mis-read every one of the three readers above. **Separating the two
readings needs a fixture whose configured value and whose component are DIFFERENT numbers — this
lane did not build one, and no current test pins that separation**, so the distinction rests on the
ruling plus the readers' own docblocks and not on a measurement. That is the honest state of it, and
it is the first thing to fix if `coupon_price` is ever re-opened.

Writing the applied 22.00 into `coupon_price` and
leaving the others alone gives `190 + 18 + 25 - 22 = 211.00` against a charged 223.00, so the
obvious fix would **create** the symptom the finding describes. The two readers of the pair, named
with what each would read:

| reader | reads | with the component (correct) | with the applied total |
|---|---|---|---|
| `OrderFinancialService::createForOrder()` | `product_price - coupon_price` as merchandise, then less product cost | **180.00** | 168.00 — understates merchandise, and gross profit, by 12.00 |
| `RefundIntegrityService::howTheTaxWasCharged()` | `$excess === $coupon` to decompose the charge | matches | stops matching; every such row reports `charge_does_not_decompose` |

**No reader was found treating `coupon_price` as the applied total**, which was the one thing that
would have made this a defect rather than a definition. The distinction is now named rather than
implicit: in `AppliedCouponDiscount`'s docblock, beside both reads above, and in
`CodAppliedCouponDiscountCoverageTest`, whose message carried the vague *"other readers depend on
it"* until this decision and now carries the arithmetic. Pinned in both directions by
`CouponedOrderRecordReconcilesTest`, including
`::test_the_merchandise_net_is_the_pair_and_not_either_column`, which asserts the 180.00 and the
168.00 the alternative reading would produce. **No historical row is touched**, per the 2026-12-04
ruling's second half.

### Two review findings on the P4-2 fix itself, both fixed in the same branch

Recorded because they were found by **adversarial review of a fix**, which is where three of the
last four packages' defects came from, and because one of them was a money defect introduced by the
first version of the fix:

1. **The first version's allocation depended on cart row order.** It consumed the flat allowance
   first-come. Tax is charged per line, at that line's own rate, on the price *after* its share of
   the coupon — and the two readers do not even iterate the same way (`cart_list` orders by id
   DESC, `cart_list_cookie` has no `orderBy`). **Measured** on two 100.00 lines, one taxed at 20%,
   with a flat 100.00 coupon: `total_sub_price` came out **144.00 or 124.00** depending on which row
   was newer — a 20.00 swing a shopper controls by removing and re-adding a product. Now allocated
   **pro rata**, which is order-free and sums exactly, and pinned by
   `test_the_flat_discount_does_not_depend_on_cart_row_order` (which fails against first-come).
2. **A spend-refused coupon was still echoed as applied.** The `coupon_info` block re-applies expiry
   and the two usage limits but not the spend gate, so the response carried the coupon's real id,
   name and headline discount beside an amount of 0.00. `coupon_info.coupon_final_amount` is read as
   money by `PaymentService.php:2460` where no top-level `coupon_code` was posted. Now gated on the
   allocator's own verdict.

3. **The pro-rata fix for (1) then broke the bound it was replacing** — found by a SECOND round of
   review of the same class, and the most instructive item in this package. Pro rata divides by the
   whole basket subtotal while a non-positive line contributes nothing to the numerator, so
   `Σ shares = D × (positive mass) / (total mass)`, and one negative line makes the denominator the
   smaller of the two. **Measured** on the basket this codebase already records at
   `ApiController.php:3555-3565` — one 1000.00 product plus a 50.00 product at `qty = -5`, subtotal
   750.00 — with a flat 700.00 coupon: **discount 933.33, `total_sub_price` −183.33**. The
   first-come version it replaced could not do that; its running allowance was a hard cap, and
   removing it was the regression. Negative `carts.qty` is reachable today through two vendored
   module writers (`GuardsGatewayReturn.php:622-628`, S29), so the **cart read was live**; it does
   not reach `orders.final_price` only because three order writers refuse a non-positive line
   quantity first. Fixed by keeping a residual budget beside the ratio — it never binds for a
   well-formed basket, so order-independence is preserved — and pinned by
   `test_the_discount_never_exceeds_the_basket_even_with_a_negative_line`, which asserts the
   universal invariant (`discount ≤ basket`) rather than one arithmetic.

   **A fourth defect, in the P4-3 seam, found by the full suite and misdiagnosed once.**
   `PreTransactionStockGiveBackTest::test_the_plan_throw_happens_before_any_stock_is_taken` failed in
   the Feature suite and **passed in isolation**. My first explanation was that the run had read
   files mid-edit; that was wrong, and it is kept here rather than edited out because the wrong
   diagnosis is the instructive part — it reproduced on a clean tree.

   The cause was a `private static array $owners` memo in `StorePlan::ownerOf()`, keyed on
   `store_id`. **`RefreshDatabase` restarts ids at 1 for every test while a static survives the
   whole PHPUnit process**, so test N memoised store 1's owner and test N+1 received that stale
   `User` for its own, different store 1. That test's `breakThePlanLookup()` nulls `plan_id`,
   flushes the `User` cache and forgets `admin_details` — and a static memo answers none of those,
   so the plan still resolved and nothing threw.

   The memo is **removed**, not reset-hooked: `User::find()` on a primary key against a `Cachable`
   model is cheap enough that it bought nothing worth a process-global. The irony is the record:
   this is CLAUDE.md's own process-global-pollution class, walked into while fixing a defect caused
   by a *global cache key*. **Signature worth remembering: fails in the suite, passes alone.**

   **And both line-number ratchets fired on these comments**, twice for one of them:
   `SecurityLogInventoryTest` keys its inventory on `file:line` and has a mechanical resync tool;
   `PaymeraPostCommitClaimTest` asserts four cited anchors in a docblock and had to be re-measured
   by hand, then again, because the first correction moved them further. That docblock's own warning
   reads *"Measure after editing the comment, not before"*, and it has now been learned a fourth
   time — which is an argument for keying an anchor on a stable token rather than a coordinate, not
   for more discipline. Noted for whoever owns that test; out of scope here.

   **The lesson, recorded because it is the general one:** a fix for a review finding is itself
   unreviewed code. Two rounds found two defects in two successive versions of the same twenty
   lines, and neither was found by a test — the order-dependence because no test varied row order,
   this one because no test built a malformed line.

The review also **refuted** its own sharpest claim, which is worth recording as such: it suspected
the hoisted coupon lookup had changed `$store->id` to `$store_id` and widened three gateway paths.
The diff says the pre-change code read `$store_id` too — no path moved. What *was* wrong was the
inherited comment's **justification** for that variable, which is now corrected in place rather than
carried forward.

### P4-F121 — `orders.product_price` and `orders.final_price` were truncated to whole currency units — FIXED

Found by a third round of independent review, of the very expression P4-3 rewrote. Pre-existing, not
caused by that rewrite.

`SetNumber()` has a **string branch** that keeps only the first run of digits
(`app/Helper/helper.php:292-295`: `preg_match('/\d+/', $number, $matches)`), and `ordersave` applied
it to values that were *already* `SetNumber()` strings. **Executed:**

```
SetNumber(99.99)            = 99.99
SetNumber("99.99")          = 99.00      <- the cents are gone
SetNumber(SetNumber(99.99)) = 99.00
```

`$cartlist_final_price` is a string on both paths (`:8981` from `$cartlist['final_price']`, published
through `SetNumber()` at `:1037`; `:9135` from `$apply_coupon['final_price']`, likewise at `:4922`),
and so is `$delivery_price` (`:9163`, from `get_shipping_method`).

**Measured through `POST api/{slug}/order-save` on a 99.99 basket:** `orders.product_price` **99.00**
and `orders.final_price` **99.00**. Up to 0.99 lost per order, shopper-favourable, and
`product_price` is the merchant's ledger. No coupon needed.

Fixed with a `(float)` cast at the three assignments, in `ordersave` and in `confirm_order`'s copy of
the same block — **not** in `SetNumber()`, which has on the order of 200 callers and whose string
branch some may rely on. Pinned by
`OrderTotalUsesTheStoresOwnPlanTest::test_a_fractional_basket_is_not_truncated_to_whole_units`.

**This is the one change in the package that moves money UP for a shopper who did nothing wrong.**
COD totals on fractional baskets will tick up by up to 0.99 to the basket's true value. It needs no
pre-approval — restoring cents is correctness, and CLAUDE.md escalates *material* changes to prices —
but it is the kind of delta an owner should meet in a report rather than in a reconciliation, so it is
stated here and in the phase report rather than left to be noticed.

**The response shape did not change, and that was checked rather than assumed.** The cast is *inside*
`SetNumber()`, not in place of it, so the function still returns a string and the JSON value stays
`"99.99"` rather than becoming `99.99`. A strongly-typed Flutter parse is unaffected. Had the cast
replaced the call, that would have been a shape change on keys the shipped app reads. Related bounded
knowable: `(float)` stops at a thousands separator (`(float) "1,234.56"` is 1.0), which is safe at all
six sites because every input is `SetNumber()` output and `SetNumber` strips commas on the way out
(`helper.php:297`) — worth knowing only if a future caller feeds one of these a
`currency_format_with_sym()` value. The old string branch mangled commas too, so the cast is strictly
better in every case.

**Why no test saw it:** every order-writer fixture in the suite prices in whole units, where the
truncation is a no-op. That is the **third** variant of one shape in this package — the
order-dependence was invisible because no test varied row order, the negative-line overshoot because
no test built a malformed line, and this because no test priced in cents.

### P4-F122 — the cart sidebar quotes shipping from a plan no writer will honour

`CartController::cart_list_sidebar:39-40` resolves the store owner's plan with **no `type == 'admin'`
test**, while all thirteen order writers apply one. So for a store whose owner's `type` is not
`admin`, the shopper's sidebar shows a shipping row and every writer then writes no delivery charge —
the same quoted-versus-charged divergence class as P4-F014, through a different door. A merchant can
reach it without any data oddity, since they can change their own `users.type` through the product.

**Not fixed.** The right direction is to narrow the sidebar to match the writers, not to widen the
writers — widening would start adding a delivery charge to live orders on stores that have none
today. Either way it moves money on live stores, so it is an owner decision. The site is annotated in
place, and its unguarded `$admin->plan_id` read **is** fixed, because a property read on null silently
turned shipping off rather than saying anything.

Also recorded from the same pass, and **not** changed: `type == 'admin'` at all thirteen writers
excludes `'super admin'`, while `User::creatorId()` treats both as tenant roots, so a store created by
the platform operator resolves no plan anywhere. It is consistent today; changing it would move money
on live stores and must not ride along in a seam refactor.

### P4-F123 — `Utility::CustomerAuthCheck()` memoised its answer in process statics keyed on nothing — FIXED

Found by independent review **sweeping for the shape of the defect this phase had just introduced and
removed** in `StorePlan`. That sweep is the reason this row exists, and it is the strongest argument
in the package for reviewing a fix rather than only the thing it fixed.

`app/Models/Utility.php:1119-1120` declared `private static $store_id` and `private static $customer`,
filled them on the first call — the store id resolved from `$slug`, and a **count** of customers in
that store with the authenticated customer's email — and returned them on every later call in the
process, **whatever slug it was given and whoever was signed in**. Not keyed on the slug, the
customer, or anything.

**What it decides:** this function is the switch that chooses which cart reader prices a basket.
`ApiController::couponSpendBaseline:118` and `apply_coupon:4619` both branch on it between
`Cart::cart_list_cookie()` and `cart_list()`. A stale answer prices the signed-in `carts` rows where
the guest cookie basket was intended, or the reverse — directly underneath the coupon arithmetic this
phase spent three review rounds on.

**Production was hardening, not a hole, and that was measured:** all 21 call sites are controllers,
middleware or views — no job, listener, command or observer — so under PHP-FPM the statics died with
the request, and within one request the slug is the route's store and the authenticated customer does
not change.

**In the test suite it was live.** Measured: `CustomerAuthCheck()` returned **true for a customer of
another store**, because the previous test in the same PHPUnit process had filled the memo while
`RefreshDatabase` restarted the id space. Pinned by
`tests/Feature/Security/CustomerAuthCheckIsNotMemoisedTest`, whose two methods must stay in order in
one file — split them, reorder them or run either alone and the defect is invisible, which is the same
property that hid the `StorePlan` memo outside the full suite. Restoring the statics reddens the
middle test.

#### The rule worth keeping, which settles the next three cases without re-deriving them

> **A process-static memo of SCHEMA is safe. A process-static memo of ROWS, IDS or COUNTS is not,**
> because `RefreshDatabase` restarts the id space inside the static's lifetime.

It clears `BulkDeleteTenantGuard::$storeColumnMemo` (which caches *which tables carry a store column*
— schema, and schema does not change inside a test process) and catches both `StorePlan`'s removed
memo and this one. Where a request-scoped memo genuinely is wanted, `app/Scopes/StoreScope.php`
already solves it: it pairs each memo with the container instance it was built under and discards it
when that changes (`forgetSlugMemoIfStale()`, `forgetOwnedStoreMemoIfStale()`). Nobody needs to design
that again.

Also swept and **left alone**: `Module_Alias_Name()` (`app/Helper/helper.php:1568-1580`) has the same
shape, but its guard only memoises a non-empty result and it feeds a module's *display alias* — not
`module_is_active()` — so it can render a name wrongly across tests and cannot make an inactive module
look active. `CouponBasketAllocator` was checked and is immune: every field is instance state, one
allocator per cart read, and `spendIsOutOfRange()` is a pure static holding nothing.

---

## P4-4 — stock integrity across every cancel and return door (CLOSED)

Four confirmed high findings — **P4-F034, P4-F056, P4-F104, P4-F105** — sharing one mechanism: *a
status is written and the goods are never accounted for.* All four are fixed, with **119 tests across
seven files green** and the fix falsified (reverting all three doors reddens **21 of 40**).

### What was measured, before the fix

| door | measured |
|---|---|
| merchant web `order-status-change` | a 3-unit line's `product_stock` stayed **4** where 7 was due; variant lines and multi-line orders the same; no `LINE_STOCK_RESTORED` marker |
| Flutter `api/admin/orders/update-status`, cancel | stayed **4** |
| Delivery Syria webhook, return limb | stayed **4** where 6 was due — HTTP 200 `{success:true}`, status moved, nothing credited |
| then the merchant's **genuine** web approval | still **4**, answering *"Return request approve successfully"* |
| API cancel from **five** non-pending states (1, 3, 4, 5, 6) | all landed; the web refuses every one |
| API Pending → Return | landed; `return_status` became 2 |

### Corrections to the findings, measured

- **"Eight doors" is not reproducible as eight handlers.** There are **seven** handlers writing
  `delivered_status = 2` and **eight routes** (one is registered twice). **Six handlers are defects**;
  the seventh is `OrderReplacement::cancelAndReplace()`, which deliberately does not restore. The
  original count double-counted: "eight doors … and none of them restocks" included the path the same
  finding calls the deliberate ninth.
- Two candidate doors are **not** doors: `DeliverySyriaStatusController` writes `zid_orders` and never
  touches `delivered_status`; `AuctionProductOrder` is a separate table with its own stock model.
- `OrderController::updateStatus` is not a cancel door despite the name — it only ever writes
  `delivered_status = 1`.
- The webhook does **not** shut "every automated restock door": `OrderRefundController::RefundStock()`
  stays open, gated on the refund's own status and referencing neither `delivered_status` nor
  `return_status`.
- The cancel gap is **five** states, not one.

### The fix, and what moving the loop required

The restore loop lived inline in `OrderController::status_cancel()` and that was the only door that ran
it. It now lives in `App\Http\Controllers\Concerns\RestoresCancelledOrderStock`, called by the merchant
web door, the Flutter door and the webhook's cancel limb.

**With one caller the loop needed no idempotency of its own** — a replayed storefront cancel is refused
by `Order::order_status_change()` before the loop is reached. With six callers that is false, and
`movedOutFor()` cannot substitute: `stock_movements` is development-and-test-only, so on every live
installation each line reads `UNKNOWN` and the loop restores unconditionally. So the loop now consults
both line markers itself, **and** every caller guards on the order's pre-write state. The marker bounds
the goods; the caller's guard bounds the transition.

That gives **`LINE_STOCK_CARRIED` its first production reader.** Until this change its only reference in
the whole repository was an assertion in `OrderReplacementTest`, so cancelling a *replacement* order
through any restoring door would have credited goods that never left the shelf — an inflation nobody had
pinned, found by adversarial review of the tests rather than of the code.

The loop stays in the **callers** and deliberately not in `Order::order_status_change()`: that is what
`cancelAndReplace()` calls, and the cancel-plus-reissue pair must net −N.

### Both return arms write `return_status = 1`, not 2

The Flutter app and the webhook both wrote **2 — approved —** and restocked nothing. That is the exact
durable idempotency marker `OrderController::order_return_request` reads before crediting, so an
app-side or courier-side "Return" **disarmed the merchant's subsequent genuine approval**. And there was
no UI-reachable recovery, because both web controls gate on `return_status == 1`: the Approve button was
never offered and the order simply rendered as "Return" with the goods quietly missing.

Both now write `1`. **A courier or an app tap reporting a return is a request, not an approval** — the
goods are on their way back, not checked in. `1` says that, restores the Approve control, and routes the
credit through the one existing restore door rather than adding a fourth beside `status_cancel`,
`order_return_request` and `RefundStock`.

### A fifth defect, in the fix, caught by the tests it was written against

My first version of the webhook guard read `$oldStatus` **inside** the `DB::transaction` closure without
capturing it in the `use (...)` list. PHP warns, Laravel raises `ErrorException`, the outer catch logs it
and answers **500**, and the transaction rolls the whole write back — so every courier-reported
cancellation that would have changed the status returned 500 and wrote *nothing*, not even `cancel_date`.
**Wider than the defect it replaced**, on a webhook a courier retries. One missing `$oldStatus` in a
`use` list. Found because the test's assertions were left unweakened; fixed before anything was pushed.

That is the fifth time in this phase a fix has needed its own review, each for a different reason: a
first-come allocation, a lost bound, a whole-unit truncation, a process-static memo, and now an
uncaptured closure variable.

### P4-F124 — an app-side cancel never reverses the wallet credit (RECORDED, not fixed)

The web cancel writes `payment_status = 'Unpaid'` (`Order.php:712`) and `OrderObserver::updated()` fires
only when `payment_status` changes (`OrderObserver.php:32-34`). The Flutter cancel writes no
`payment_status` at all, so the observer never runs and the order's wallet record is never walked back.

**Not fixed.** Writing `'Unpaid'` over `'Paid'` is a payment-semantics change on a shipped endpoint,
which CLAUDE.md §2 and the Phase 04 directive both put in the escalate-to-owner set — and more than one
answer is defensible, since the web's unconditional `'Unpaid'` may itself be wrong for uncollected COD.
`ApiOrderStatusTransitionTest::test_the_api_cancel_leaves_the_payment_status_alone_p4_f124` pins the
current behaviour in **both** directions, and keeps a sibling-order oracle proving the web really does
write `'Unpaid'`, so the gap cannot quietly survive as a note about behaviour nobody has.


---

## P4-F125 to P4-F129 — found by the P4-F124 ledger inventory

An agent was commissioned to measure how money state is recorded, so that P4-F124 could be *designed*
rather than guessed. It found one defect in the goods and four in the money, none of which the money
question itself would have surfaced.

### P4-F125 — three more cancel doors, and two are P4-F124's mirror image — FIXED

P4-4 wired the shared restore into three doors. Three more cancel an order and were not among them:
`Api\ApiController::order_status_change`, `Api\DashboardController::statusChange` and
`Api\DashboardController::orderCancel`.

**The first two are the exact inverse of P4-F124.** They route through `Order::order_status_change()`,
so they *do* write `payment_status = 'Unpaid'` and `OrderObserver` *does* reverse the merchant's wallet
credit — and then they lose the goods. P4-F124 restores the stock and loses the money; these restored
the money and lost the goods. Same family, opposite halves, and **neither was visible from the other**.

Measured through the real routes: `product_stock` stayed at 4 where 7 was due, on all three, with the
cancel landing in every case. Fixed in `4f804baf`; each call site carries its own replay guard.

### P4-F126 — a merchant may assert `Paid` on a COD order at creation — RECORDED

`OrderController::store:385` and `Api\DashboardController::createOrderViaApi:6739` accept `payment_type`
as a free string and `payment_status` as `Paid|Unpaid`, and neither calls `resolveOrderPaymentStatus()`.
`payment_type = 'cod'` with `payment_status = 'Paid'` is accepted, and `OrderObserver::created()` credits
the wallet at creation — **the literal condition owner decision D-06 forbids**. The code's defence is
that a merchant is asserting an out-of-band fact, which is coherent for a counter sale and is not
coherent for a COD parcel that has not left. Owner decision; see the design document's question 6.

### P4-F127 — a refund moves no money record — RECORDED

`OrderRefundController` contains no reference to `payment_status`, `StoreWallet` or
`OrderFinancialService`. A fully refunded order keeps `payment_status = 'Paid'`, keeps its
`store_order_financials` row at `paid`, and keeps the merchant's wallet credit. `order_refunds.refund_status`
is the only record that money came back. Design document question 4.

### P4-F128 — the wallet can be moved without the order — RECORDED

`StoreFinanceController::updateFinancialPaymentStatus():376-452` calls `markFinancialAsPaid()` /
`markFinancialAsUnpaid()` directly on a `store_order_financials.id` and never reads or writes
`orders.payment_status`. The order and its financial record can diverge permanently, in both directions,
with no reconciliation anywhere.

### P4-F129 — the repository's own vocabulary documentation is wrong — RECORDED

`OrderFinancialService.php:651-659` states `'succeeded'` is written to orders by *"twenty order-write
sites"*, and `docs/finance/PAYMENT-STATUS-BACKFILL-ASSESSMENT.md` builds an impact assessment and
production SQL on that premise. Every one of those assignment sites was classified as `$order = new
PlanOrder()` — the SaaS plan rail, not `orders`. If that is right, the assessment's query over `orders`
returns zero rows. **One read-only production query settles it**: `SELECT payment_status, COUNT(*) FROM
orders GROUP BY 1`. The same document also still says the financial tables do not exist in the test
schema; they were created on 2026-11-02 and are measured present.

---

## P4-3b — order-write integrity (2026-11-16)

### P4-F026 — the storefront order and its four child rows were not one transaction — FIXED

`Api\ApiController::place_order` and `::ordersave` wrote the Order, OrderBillingDetail,
OrderCouponDetail, UserCoupon and OrderTaxDetail with five separate `save()` calls and **no boundary
of any kind**. Measured on `d227b7c0`: `DB::beginTransaction|DB::commit|DB::rollBack|DB::transaction`
matched nothing anywhere in either method.

**The reachable half-write is a money defect.** The write order is OrderCouponDetail and *then*
UserCoupon, and `user_coupons` is the only table either coupon cap counts — `Coupon::usesByCustomer()`,
`PerUsesCouponCount()`, `coupon_uses()` and `UsesCouponCount()` are all counts on it. A throw between
those two saves leaves "the discount is recorded, the redemption is not".

**And the throw is caller-reachable.** `Coupon::find($coupon_data['coupon_id'])` takes the id from the
request and `$UserCoupon->coupon_id = $Coupon->id;` dereferences it unchecked. Posting a real coupon
*code* with a nonexistent `coupon_id` makes the server grant the discount, write the order and the
coupon-detail row, and die on null — measured in `StorefrontOrderWriteAtomicityTest`, where a coupon
limited to one use **paid out twice**.

Fixed: both writers wrap the order, its stock attribution and all four child rows in one transaction.
The intake claim's answer and `Utility::paymentWebhook()` moved **below** the commit.

### P4-F130 — an unconditional `rollBack()` would unwind a caller's transaction — FIXED IN THE SAME CHANGE

Found while building a post-commit probe, not by a failing test. `Connection::rollBack()` with no
argument computes `$toLevel = $this->transactions - 1`, so inside somebody else's transaction a bare
`DB::rollBack()` after our own commit succeeded rolls back **their** work. The catch now captures
`DB::transactionLevel()` before opening the boundary and rolls back only above it.

### P4-F131 — `$order->exists` is not an answer after a rollback — FIXED

The D-13 stock-compensation gate asked `$order->exists`. `Model::performInsert()` sets it and nothing
ever unsets it, so the moment these writers gained a boundary the gate began answering *"an order
claims this stock"* for rows that had just been rolled away — skipping the give-back on every failure
inside the boundary. All seven guards now call `orderRowSurvived()`, which reads the `orders` table on
the query builder and fails closed toward **not** restoring when the probe itself cannot answer.
Pinned by a new `ApiOrderWriterStockCompensationTest` case that fails on both writers under the old
spelling and passes under the new one.

### P4-F132 — `OrderController::store()` billed any store's customer — FIXED

`products.*.product_id` carried an `exists:products,id` rule, which is global, and `customer_id` carried
no ownership predicate at all. The merchant screen's own GET would never offer another store's customer;
the POST never checked. The predicate now uses `resolvedCurrentStoreId()` — **not** `getCurrentStore()`,
whose null return compiles to `where('store_id', IS NULL)` and would have *accepted* every customer row
with a null `store_id`. Both fail-open cases are pinned by their own tests.

### P4-F133 — the web checkout had no duplicate-submission control — FIXED

A second POST to `{slug}/process-order` naming the same cart rows wrote a second order, took the stock
a second time, cleared the cart again and flashed no error — measured at `d227b7c0`. For `cod` that is a
second amount for a driver to collect. The F276 intake claim moved into
`Http\Controllers\Concerns\ClaimsCheckoutIntake` and is now used by both the API and the web door. The
claim is released unless the checkout consumed its own cart rows, which is per-claim evidence rather
than an order count (a count is wrong under concurrency in the direction that refuses an innocent
shopper).

### P4-F134 — `ordersave` recorded NO coupon redemption at all — **MEASURED AND FIXED (2026-11-20)**

The reading was right, and the consequence is worse than "coupon caps never see them".

**MEASURED, through the real route with a real Sanctum token and a real cart**
(`tests/Feature/Commerce/ApiCouponRedemptionRecordingTest`): the complete set of keys `ordersave`
ever puts in `$order_array['coupon_info']` is `message`, `status`, `code`, `discount`,
`discount_string`, `discount_string2`, `price`, `discount_amount` — confirmed by enumerating every
assignment in the method. There is no `coupon_id`, so the gate `isset($coupon_data['coupon_id'])`
was **always false** and `POST /api/{slug}/order-save` wrote neither child row for any order, with
the discount granted. **A coupon configured `coupon_limit_user = 1` discounted TWO orders for the
same shopper.** Every coupon cap is a count on `user_coupons`
(`Coupon::usesByCustomer()`, `PerUsesCouponCount()`, `coupon_uses()`, `UsesCouponCount()`), so the
merchant's own limit could not fire however it was set. The rest of the block was dead code of
F135's shape: had the guard ever been true it would have written every column from `$coupon_data`
and dereferenced `$Coupon->id` from a `Coupon::find()` of a caller-reachable id with no store
predicate.

**FIXED** by gating on the server's verdict (`$verified_coupon` — `apply_coupon()`'s own answer,
empty unless this store's coupon was accepted) and writing through
`App\Services\CouponRedemptionRecorder`.

**WHAT CHANGES FOR SHOPPERS, stated plainly because the original entry flagged it:** a shopper who
could reuse a limited coupon through the API can no longer do so. That is the merchant's configured
setting beginning to apply on a path where it silently did not — not a new rule.

### P4-F135 — a refused coupon burned the shopper's allowance — **MEASURED AND FIXED (2026-11-20)**

Confirmed as read, with **a third defect found in the same block while measuring it**.

`place_order`'s child-row block was gated on `!empty($request->coupon_info)` rather than on whether
`apply_coupon()` accepted anything, and every column came from that request array — so a coupon the
server refused wrote both `order_coupon_details` and `user_coupons`: no discount, and an allowance
spent. It also resolved `Coupon::find($coupon_data['coupon_id'])`, a caller-named id with no store
predicate, so a posted id could name another merchant's coupon.

**AND IT ANSWERED HTTP 500 WITH NO ORDER AT ALL for an honest client.** Measured, not read:
`Coupon::find($coupon_data['coupon_id'])` on a `coupon_info` carrying only the code the shopper
typed raised `Undefined array key "coupon_id"` (ApiController:4149), which Laravel turns into an
`ErrorException` — so `coupon_info[coupon_code]` and nothing else lost the whole checkout. The
handler required the client to post fields the server should derive, and died otherwise.

**FIXED** by gating on the server's own `$coupon_price > 0` and writing through
`App\Services\CouponRedemptionRecorder`, which resolves the coupon by CODE within the request's
store and takes every other value from the coupon row or from the handler's own arithmetic. The
caller's `coupon_info` is now used for exactly one thing: the code to look up.

**EVIDENCE.** 10 driven cases over both writers; 6 were red before the fix, and the reasons differed
by handler — `order-save` reached the redemption assertion with the discount applied and no row,
while `place-order` failed its PREMISE with the 500 above, which is how the third defect surfaced.

Two mutations were then run, each caught by its own cases and nothing else:

| mutation | cases that failed |
|---|---|
| `ordersave`'s gate given back its `isset($order_array['coupon_info']['coupon_id'])` limb (the always-false condition) | the two `order-save` cases: accepted-coupon redemption, and the one-per-shopper cap |
| `place_order`'s gate given back `!empty($request->coupon_info)` **and** the recorder's `$discountAmount <= 0` guard removed — both together, because either alone still blocks the write | `a refused coupon burns no allowance [place-order]` |

**ONE EXISTING TEST WAS INVERTED, NOT REPAIRED.**
`StorefrontOrderWriteAtomicityTest`’s former `test_a_caller_chosen_coupon_id_breaks_the_write_between_the_detail_and_the_redemption`
existed to DEMONSTRATE F135's trigger, and its own docblock said that if it ever failed on its first
premise it was to be read rather than made to pass, because that would mean the handler no longer
reaches the detail write on that input. That is what happened, and for a stronger reason than the one
anticipated: the posted id is not read at all. The case is now
`test_a_caller_chosen_coupon_id_no_longer_breaks_the_write_or_steers_it` — same conservation law
(every surviving discount has a redemption recorded against it), now satisfied the strong way, plus
an assertion that no row exists for the id the caller posted. The WINDOW itself is still measured
without that trigger by the sibling injected-failure case, which was left untouched.

Commerce suite on the fix: **1,182 passed, 3 failed** — all three being data sets of that one
inverted case, now green.

#### The independent review of the fix found two defects IN THE FIX, both now closed

An independent tenant-authz review of the above was run before it was pushed, and it was not a
formality: it found that the first version of the fix **re-opened both findings in the other
handler**. Both are reproduced by test and closed; each was measured, not reasoned.

**(i) `ordersave` recorded a redemption on the very path its own guard REFUSED the discount.**
`$verified_coupon = $apply_coupon;` sat *below* the E6 plausibility guard's `if/else`, so "a coupon
was accepted" and "the guard refused this discounted total" were indistinguishable downstream — and
the gate also read `$order->coupon_price`, which is the coupon's **configured** number. MEASURED,
with no attacker: a `flat` coupon of 100 on a 100.00 basket makes `apply_coupon`'s `final_price`
`"0.00"`, which `!empty()` admits; `$couponedTotal > 0` is then false, so the discount is refused and
the shopper is **charged in full** — while `coupon_price` carried 100 and the redemption was written.
*Full price paid AND the allowance burned*, which is P4-F135's harm arriving in the other handler.
Fixed by assigning `$verified_coupon` only on the applied arm and gating on
`$ssCouponChargedDiscount`, the difference the basket actually loses.

**(ii) `place_order` silently dropped the redemption for an unquoted numeric code.** `apply_coupon`
resolves from `trim($request->coupon_code)`, and `trim()` casts — `trim(2024) === "2024"` — so a JSON
client posting `{"coupon_code": 2024}` against a coupon coded `"2024"` is **accepted** and
discounted. The fix's `is_string()` guard is false for an int, so the recorder got null and wrote
nothing: P4-F134 re-opened on the handler F135 was fixed on, and that coupon uncapped for any JSON
client. Fixed with the same coercion the acceptance uses (`is_scalar` → `trim((string) …)`).

**The recorded discount is now the charged discount, and a test can tell.** The first fixture used a
100.00 basket with a 10% coupon, which makes the configured number and the real discount the *same
figure*, 10 — so no case could distinguish them. A 200.00-basket case now asserts the recorded
discount exceeds the configured number and that the two child rows agree. Three mutation checks, each
caught by its own cases and nothing else: restoring the `is_string` guard fails only
`[place-order]`'s numeric-code case; restoring `$verified_coupon` outside the guard *and* the
configured-number gate fails only the two `[order-save]` cases, with the message *"charged the
shopper the full basket (final_price 100) and recorded a redemption anyway"*.

#### Deliberately NOT changed, and why — recorded rather than silently left

* **`orders.coupon_price` still holds the coupon's CONFIGURED number**, not the amount taken off
  (`apply_coupon:4970` for every type but `fixed product discount`; `ordersave:9840`). That column's
  meaning is pre-existing — P01-SEC-14 D1 shaped it — and other readers depend on it, so changing a
  stored financial column is not this fix's to make. The child rows no longer inherit it, so the
  detail row is now right where the order column is still wrong; **that disagreement is the finding**,
  and it is the next slice's or the owner's. `place_order` never had it.
* **`$order_array['coupon_info']['status']` is still set to `true` on both arms** of the E6 guard, so
  a client is told a refused coupon was accepted. Response-only, pre-existing, and changing a
  client-visible field is out of a bounded fix's scope.
* **LATENT, stated so it is not read as live:** `apply_coupon`'s free-shipping arms hard-set
  `coupon_discount_amount = 0` while the cart allocator still discounts (it never reads
  `free_shipping_coupon` — commented out at `Cart.php:1216,1282`), which would be a discount given
  with the gate false, i.e. F134's direction. Those arms need `\Session::get('shipping_method')`, and
  a token-authenticated API request carries no such session, so they are **unreachable on this
  surface** today. It becomes live the moment a session-bearing path calls either handler.
* **Pre-existing fragility on the path both gates depend on:** `apply_coupon` resolves the coupon
  *trimmed* at `:4531` and *untrimmed* at `:5442`, then dereferences `$coupon->id` — so a code posted
  with surrounding whitespace is accepted by the first lookup and 500s at the second, losing the
  checkout. Not introduced here, and it is why a padded code never reaches the recorder at all.
* **Reporting fidelity, not money:** `order_coupon_details.coupon_final_amount` is the caller's
  post-discount basket **subtotal** — neither `orders.final_price` (which adds tax and delivery) nor
  `product_price − discount`. Both figures are server-derived, so no caller input reaches either; the
  recorder's docblock now says so rather than leaving it to be rediscovered.

---

## P4-6 — refunds and returns (2026-11-16)

### P4-F082 — returning a second line subtracted the first line again — FIXED

`Order::product_return()` sums the `final_price` of every line whose `return` flag is set — a
cumulative figure, correctly, because `orders.return_price` records everything ever returned. It
then wrote `$final_price = ($Order->final_price - $return_price)`, and `$Order->final_price` is the
total **as the previous return already reduced it**.

Measured on two lines of 90.00 and 40.00 with 17.50 of tax, total 147.50:

| | computed | correct |
|---|---|---|
| first return (90.00) | 57.50 | 57.50 |
| second return (40.00) | **−72.50** | 17.50 |

`orders.final_price` is the amount **owed** — on a `cod` order it is the cash a driver collects — so
a negative value is an instruction to hand money over at the door, printed on the merchant's own
order screen. The error is exactly the previously-returned line's value, every time, and compounds
with each further line.

**The method's own docblock already named this** (`app/Models/Order.php`: "recomputes the total from
the CURRENT final_price rather than from an immutable base, so the money half compounds") and then
fixed only the same-line replay, whose guard keys on one line's return flag. Nine existing tests
drive this workflow and **every one returns a single line**, which is how a defect written down in
the source survived all of them.

Fixed by reconstructing the base as `final_price + return_price`, which is the original total by
construction and needs no new column and therefore **no migration**. On a first return
`return_price` is 0, so the behaviour is byte-identical; only second and later calls change. Pinned
by `SecondReturnTotalTest` (4 cases: a positive control, the defect, a no-negative-total property,
and a flat-coupon case that stops the fix being made by breaking the summation instead). All three
failing cases were re-reddened by reverting the one line.

**NOT repaired: orders already driven negative by this defect.** For such a row
`final_price + return_price` is not the original total, and writing a plausible number into a money
column is exactly what this workflow's tax handling refuses to do. Reconciling existing damage needs
a production read first and is an owner item — the same stance as P4-F124.

---

## P4-7 — commerce authorization (2026-11-16)

### P4-F107 — `DELETE /api/admin/deleteorder` had no permission check — FIXED

The TENANT boundary on this handler was repaired earlier and its comment records it. What it never
gained is a PERMISSION check. Measured through the real route with a staff token holding a role with
**no permissions at all**: HTTP 200, `{"status":1,...,"Order deleted successfully!."}`, and the
`orders`, `order_tax_details`, `order_coupon_details` and `order_billing_details` rows gone. There is
no soft delete and no audit row on this path.

Gated with `MerchantPermissions::allowsAny($user, ['Delete Order'], $store->id)` — **not**
`isAbleTo()`, which refuses the platform operator, and **not** `current_store`, because the handler
serves whichever store `?store_id=` names. The four deletes are now one transaction: they were four
autocommitted statements, so a throw part-way destroyed an order's money records while the order
itself survived, pointing at rows that are no longer there.

Falsified both ways: removing the gate re-reddens the permissionless-staff case; spelling it
`isAbleTo('Delete Order')` re-reddens the operator case.

**What it costs, stated rather than discovered in production:** the shipped Flutter app calls this
route and a merchant *owner* does not implicitly hold `Delete Order`, so a merchant whose role lacks
it is now refused. Same trade the web side's S2 records, and the right direction — an
un-permissioned irreversible delete is the worse failure.

### P4-F037 — `api/admin/status-change` and `api/admin/order-cancel` had no permission check — FIXED

Both resolve their order through `resolveChangeableOrder()`, which is a tenant check and a
delivery-driver allowance and nothing else. A permissionless staff member of the merchant's own
tenant could move any of that tenant's orders to Delivered or **cancel** them. Cancelling is
money-bearing: it routes through `Order::order_status_change()`, which writes
`payment_status = 'Unpaid'` and makes `OrderObserver` reverse the merchant's wallet credit, and it
restores the stock.

Gated with a separate `callerMayChangeOrderState()` predicate rather than by changing the resolver,
because the resolver has a third caller that serves a **read**, and gating reads is a different
decision with its own cost in the shipped app that this finding does not claim.

**The assigned driver is deliberately not gated.** A `DeliveryBoy` is not a Laratrust subject —
`MerchantPermissions::names()` returns `[]` for anything that is not a `User` — and carrying the
parcel *is* the authorization, recorded in `orders.deliveryboy_id`. A gate requiring a permission of
every caller would refuse every driver on the platform and take the driver app offline.
`test_the_assigned_driver_is_not_gated()` holds that.

**A measured test trap worth recording.** `statusChange` passes `$request->delivered` as the ORDER
STATUS, and the engine matches it against a word list (`confirmed`, `cancel`, `delivered`, …).
Sending `1` is refused with *"That order status is not recognised"* and changes nothing — so the
first draft of the defect case **passed against the ungated handler**, for the wrong reason. The
suite now sends `confirmed` and asserts `delivered_status === 4`.

---

## P4-3b review round — six defects found in the fix itself (2026-11-16)

An independent `tenant-authz-reviewer` pass over the uncommitted P4-F026 change found **two live
defects introduced by the fix**, three latent ones, and one false sentence in a comment. None was
visible to any test, including the tests written specifically to falsify that fix.

### P4-F136 — the web intake claim read cart ids from a payload where they are a loop index — FIXED

`ApiController::cart_list` writes `['cart_id'] = $value->id`; `Cart::cart_list_cookie` — the GUEST
branch — writes `['cart_id'] = $key`, the index of a `->get()` collection. Measured: `$key` is
0, 1, 2 … for every guest basket.

So on the storefront door real shoppers use:

- a **one-line** guest basket produced `[0]`, which `array_filter` dropped → the release condition's
  first conjunct was false → **the claim was always released**, even after a committed order. The
  duplicate protection did not exist for guests at all.
- a **two-line** guest basket produced `[1, 2]` → `Cart::withoutGlobalScopes()->whereIn('id', [1,2])`
  asked about **whoever owns cart rows 1 and 2** — another tenant, or nobody. On a database with
  history those rows are long gone, so the probe answered "consumed", the claim was kept for 120
  seconds whether or not an order existed, and a guest who abandoned at a gateway and retried was
  refused over an order that was never written.

Fixed by reading the cart row ids from the database, store-scoped and principal-scoped
(`forCustomer` / `forGuestCookie`, both of which compile to `1 = 0` for an unusable identifier), and
binding that real row set into the claim key. `Cart::cart_list_cookie` itself is **not** changed:
`cart_id` is rendered into `data-id` by four storefront views and posted back to the cart remove and
quantity endpoints, so changing what it means is a storefront contract change — recorded below as
P4-F138.

Two guest cases added to `WebCheckoutIntakeIdempotencyTest`, which had **no guest case at all**:
every other case signs a customer in, so the whole branch was unmeasured. The duplicate case goes
red again against the payload-derived ids.

### P4-F137 — two payment arms never return, stranding the claim — FIXED

`PaymentService::redirect_to_merchant()` ends with a bare `exit;` (the AamarPay arm) and the PayTR
arm answers a cURL failure with `die(...)`. Neither is an exception, so the `try/catch` never sees
them and the release block after it never ran: the claim was held for the full 120 seconds with no
order written. The cost was worst on the innocent case — a **transient network error** to PayTR
locked that shopper out of checkout for two minutes, where before this change it cost them one
failed attempt. Fixed with `register_shutdown_function`, which runs on `exit`, `die` and a fatal.

### P4-F131b — `orderRowSurvived`'s typed parameter could throw out of a catch — FIXED

The declared `?Order $order` is **narrower** than the expression it replaced: the old
`isset(...) && instanceof && exists` was total, while a declared class type throws a `TypeError` at
the call boundary — which is inside the D-13 catch, so it would replace the original exception, skip
the compensation and skip the rethrow. Unreachable at today's eight call sites, all of which pass
`new Order()`; but five of those same files hold `$order = new PlanOrder()` in a sibling method.
Signature widened; the `instanceof` line now does the job it reads as doing.

### P4-F139 — a cache read could cancel the stock compensation — FIXED

The F276 claim release runs **first** in the D-13 catch and its `Cache::get()` is unguarded.
Production is `CACHE_STORE=database`, so on the lost connection that `orderRowSurvived()`'s
fail-closed argument is written for, that read throws and the entire compensation never runs. The
ordering is F276's; what made it matter is that P4-F026 moved the question that needs the database
underneath it. Wrapped: a claim that cannot be released costs a refused checkout for 120 seconds; a
compensation that does not run costs inventory.

### P4-F140 — a failed claim write could skip a committed order's webhook — FIXED

Below the commit, an unavailable cache store would throw out of a handler whose order already
exists, answering the shopper 500 and — in `place_order` — skipping
`Utility::paymentWebhook($order)` on the next line, which is silent and permanent for that order.
Wrapped and logged.

### P4-F138 — `cart_id` means two different things on two branches — RECORDED, NOT FIXED

The root cause of P4-F136. Correcting `Cart::cart_list_cookie` to emit the real `carts.id` would
make the payload consistent, but `cart_id` is posted back to the cart remove and quantity endpoints
by four storefront views, so those endpoints must be read first to learn how they currently
interpret a guest's value. Queued for P4-1 with the storefront cart work.

### Two decisions the review surfaced, recorded rather than changed

- **`store_wallets` is now locked for the whole order write.** `$order->save()` fires
  `OrderObserver::created()` → `OrderFinancialService::createForOrder()`, whose
  `StoreWallet::...->lockForUpdate()` used to commit in milliseconds on its own and is now a
  SAVEPOINT inside the order boundary. `store_wallets` has one row per store, so every concurrent
  checkout in a store serialises on it for the duration of the write, and the lock-acquisition order
  is a new deadlock surface against `PaymentService::getProductStatus`'s own boundary. This is the
  honest answer to "what is still inside the transaction that should not be" — not an HTTP call.
  `OrderWriteTransactionTest` cannot see it, because that case scans the method's own source and
  nothing an observer does is spellable there.
- **`cities` is written inside the boundary.** `BillingGeography::cityId()` inserts a row when a
  posted city resolves by neither id nor name, and `cities` is platform-global with no `store_id`.
  Two tenants' checkouts can block each other on it. The rollback direction is an improvement (a
  failed order no longer leaves an orphan city), so it is left in place deliberately.

---

## P4-8 — shipping, tax and inventory totals (2026-11-16)

### P4-F070 — a tax restricted to one jurisdiction was charged to shoppers outside it — FIXED

`Cart::getProductTaxAmount()` walks a store's tax methods in `priority asc`, adds the ones whose
country/state/city match the shopper, and then — in the exclusive branch — had a fallback that
charged a **non-matching** method anyway whenever `price_type` was anything other than `inclusive`.
`$tax_value` is initialised once before the loop and never reset, so it fired for every non-matching
method sorting before the first matching one, and for **all** of them when nothing matched.

Measured, 100.00 subtotal, methods `[Aleppo 3% priority 1, Damascus 5% priority 2]`:

| shopper | charged | owed |
|---|---|---|
| Damascus | **8.00** | 5.00 |
| no address yet | **8.00** | 0.00 |
| Damascus, with a universal 2% added | **10.00** | 7.00 |
| inclusive branch, Damascus against `[Aleppo 3%, Homs 5%]` | **7.67** | 0.00 |

The money moves the wrong way for the shopper: the tax is **overcharged**, and the merchant collects
tax their own configuration says does not apply.

**The priority order is what kept it invisible.** Reverse the two priorities and the same shopper is
charged correctly at 5%. A fixture that happened to order them the other way would report the code
as sound — so the suite pins the order explicitly.

**The widest case is the first page view**: `country_id`, `state_id` and `city_id` are null on a
cart-list call made before an address is entered, so nothing matches and every restricted method is
charged, to every shopper, on the first view of their basket.

**The inclusive branch had the same hole in a different spelling** — `if ($tax_price == 0)` re-walked
every method — and both are removed, because fixing one alone leaves the store that configures the
other exactly as it was.

**This changes what shoppers are charged**, downward, toward the merchant's own configuration. The
affected population is narrower than "every store": nothing seeds `tax_options`, so a store that has
never opened the tax settings form had `isset($settings['price_type'])` false and the restriction
already worked — pinned in both directions by
`test_a_store_with_no_tax_options_still_restricts_by_jurisdiction`. Because `price_type` is validated
only as `required` with no `in:` rule, any other string also opened the fallback; that is pinned too.

Eight cases in `CartTaxJurisdictionTest`, two of them premises (the fixture really saved
`price_type`, and both cart readers really call this function with `$flag = true`). Reverting the
change re-reddens five of them.

---

## P4-5 — payment and callback integrity, continued (2026-11-16)

### P4-F044 — pressing Cancel at the gateway wrote an order and took the stock — FIXED

Stripe, Sofort and Paymera all send the shopper back to the same URL whether they paid or
cancelled, and the cancel leg carries `&return_type=cancel&payment_processor=<x>`. That marker was
**written in eleven places and read in zero** — the only reader anywhere in the repository is in the
vendored `Campaigns` module, on a different surface. The Phase 0 audit recorded this and rated it
P0 with the remediation *"Read return_type"*; this is that remediation.

**The money half was already safe and is not what this closes.** None of these providers is in
`OFFLINE_PAYMENT_TYPES` and no verification record exists on a cancel, so
`resolveOrderPaymentStatus()` returns Pending and no wallet is credited. What the shopper and the
merchant lost was everything else: a phantom Pending order, a **stock decrement with nothing to
claim it and no compensation on this path**, an emptied cart, and a consumed 48-hour gateway-return
claim that then refused the genuine retry.

**"Read return_type" is not the whole fix**, which is the correction an independent review made.
**Four** providers sent byte-identical or unmarked cancel URLs, so for them there was nothing to
read: PayPal (`return_url` and `cancel_url` identical), Sofort (cancel URL carried the slug alone),
PayFast and FedaPay (both identical). All four now mark their cancel leg. PayFast's `notify_url` is
deliberately left unmarked — it is the server-to-server payment notification, not the shopper's
return.

**The refusal is on the marker, never on its absence.** A return carrying no marker is PayPal's
success leg and several other providers'; refusing it would contradict the recorded decision that an
unverified return still writes a Pending order so a shopper who may have been charged has a
reconciliation path. `test_a_return_with_no_marker_still_writes_its_pending_order()` is that control
and is precisely what forced the four URL fixes rather than a stricter reader.

Six cases in `GatewayCancelReturnWritesNoOrderTest`, led by a positive control — without it the two
cancel cases passed **vacuously** while the success leg wrote nothing, which is what the first run
measured. Removing the reader re-reddens both cancel cases.

**One shipped-behaviour consequence, recorded:** `AdminApiTenancyTest::test_delete_order_still_works
_for_the_owning_merchant` began failing when P4-F107's gate landed, because `makeMerchant()` creates
a `type => 'admin'` user with **no roles** while a real self-registered merchant is given the shared
global `admin` role carrying `Delete Order` among ~190 others. The fixture was thinner than
production; it now grants the permission, and the precedent is already shipped — `createOrderViaApi`
carries the same gate and refuses a roleless owner the same way.

### P4-F096 — an incomplete guest billing form answered 500 — FIXED

`handleCustomerRegistration()` returns `redirect()->back()->with('error', ...)` from two validation
failures, and `processOrder`'s `if (! $customer)` does not catch a `RedirectResponse` — an object is
truthy. The next statement read `$customer->id` on it. Measured through the real route: *"Attempt to
read property id on Illuminate\Http\RedirectResponse"*, **HTTP 500**, served to an anonymous visitor
who simply left a required field out of the billing form, where they should have been handed their
own validation message.

Fixed by returning the refusal `handleCustomerRegistration()` already decided on, which carries the
message it chose — smaller than replacing it with a generic one, and a better answer. Pinned by
`WebCheckoutIntakeIdempotencyTest::test_a_guest_with_an_incomplete_billing_form_is_told_what_is
_missing`, which asserts on the MESSAGE rather than the status, because both outcomes are a 302 in a
browser and only the message distinguishes "we told you what was wrong" from "something exploded".
Removing the guard re-reddens it with the measured 500.

Found by the same independent review that produced P4-F136 and P4-F137, as an aside rather than as
part of its brief.

### P4-F032 — a wallet-less store loses its credit permanently — THE SILENCE FIXED, THE POLICY RECORDED

`OrderFinancialService::createForOrder()` opens with
`StoreWallet::where('store_id', ...)->lockForUpdate()->firstOrFail()`, so a store whose
`store_wallets` row does not exist yet throws `ModelNotFoundException` — an `\Exception`, caught by
`OrderObserver::created()`. The order commits, no `store_order_financials` row is written, and the
merchant's credit for that order is lost **permanently**: nothing on any path revisits it.

**The swallow itself is right and is left alone.** Letting it throw would now roll back the whole
order write — P4-F026 gave the two storefront writers a transaction — so a missing wallet row would
stop the store selling. Losing a ledger entry is bad; refusing every order is worse.

**What is fixed is that nobody could tell.** The handler logged `Log::error` with a concatenated
message naming no store, no order and no amount, and the observability census tracks `critical` and
`warning` only — so a merchant could lose every wallet credit they ever earned and the only trace was
one unattributed line nothing reads. It is now a `critical` carrying the order id, the store id, the
amount and the payment status, and it is in the inventory.

**What is NOT fixed, deliberately: creating the missing wallet.** That would start crediting orders
that credit nothing today, changing a merchant's balance semantics mid-stream, and would do nothing
for the credits already lost. Owner decision, same family as P4-F124.

### P4-F141 — the P4-F044 ratchet was blind to three of the shapes it claimed to cover — FIXED

Found by a seven-lens adversarial sweep over the Phase 04 diff, not by running anything. The
`test_every_cancellable_initiation_marks_its_cancel_url` case asserted that two literal spellings
occurred **zero** times — a double-quoted key with a scalar `$slug`, and the array form `[$slug]`.
Measured against the real file, that covered almost nothing:

| shape | example | old ratchet |
|---|---|---|
| single-quoted key, scalar | PayFast, **pre-fix** | **blind** |
| `[$store->slug]` | **CoinGate — still live** | **blind** |
| `->cancel_url = route(...)` | Skrill | **blind** |

The middle row is the one that mattered: **CoinGate was a live, unfixed instance of P4-F044.** Its
`cancel_url` was byte-identical to its `callback_url` and `success_url`, and `processCoingate` does
store the checkout state — so a shopper who pressed Cancel on the hosted page got a phantom Pending
order, a stock decrement with nothing to claim it, an emptied cart and a consumed 48-hour return
claim. Exactly the defect P4-F044 claims to close, on a provider the fix never reached.

The first row is the sharper indictment of the test: **PayFast's pre-fix form matched neither
regex**, so the case could not have failed on one of the four defects it was written alongside.

Skrill is marked too, but its consequence is lower and the difference is recorded rather than
assumed: `processSkrill` never reaches its own `Session::put('request_data', ...)` — both arms of
the branch above return first, so that line is dead — and a Skrill return is therefore refused by
`storedCheckoutState()` **above** the cancel reader. It is marked because a stale `request_data`
from an earlier abandoned checkout in the same session would carry through, and because the dead
code is a bug someone will eventually fix.

**The ratchet is rebuilt as a positive property**: extract every `cancel_url` assignment's `route()`
argument list by balancing parentheses (a regex truncated on the nested `$return_url_parameters(...)`
call and produced two false positives), keep the ones that return to the storefront writer, and
require each to carry the marker. A new provider in a shape nobody anticipated now fails by
construction instead of passing by omission. It also gained the positive control it lacked — the old
version passed having read nothing if the file moved, because `(string) false` is `''`.

Falsified against all three shapes: removing the marker from CoinGate, Skrill or PayFast individually
re-reddens it.

### P4-F142 — two more live unmarked not-paid legs, behind a ratchet that claimed to be exhaustive — FIXED

A **second** adversarial sweep, run over the corrections themselves, found that the P4-F141 rewrite
was still blind. Its docblock claimed *"a new provider written in a shape nobody has thought of is
caught by construction rather than missed by omission."* **That claim was false, and I wrote it.**

Measured: the rewritten scanner enumerated **10 of the 47** `route('store.payment.status')` sites in
`PaymentService.php`, because it still keyed on the literal token `cancel_url`. Behind it:

| provider | key | state |
|---|---|---|
| **PayTR** | `merchant_fail_url` | **live, byte-identical to `merchant_ok_url`** — fixed |
| **Xendit** | `failure_redirect_url` | **live, separable from `success_redirect_url`** — fixed |
| AamarPay | `fail_url`, `cancel_url` | marked; see below |

**The lesson is not "pick a better token".** Enumerating by key name is the bug: a ratchet that only
looks at keys it already knows cannot be exhaustive however the matching inside it is phrased. The
case now enumerates by **destination** — every `route('store.payment.status', ...)`, all 47 — and
classifies each by its key as paid / not-paid / declared-ambiguous. **An unrecognised key fails the
test**, which is the only thing that forces a reader to look at a new provider.

**Two exemptions were removed as unjustified, both mine.** The encrypted-payload exemption claimed
`Crypt::encrypt(['response' => 'cancel'])` was "its own marker". It never was: `Crypt::decrypt`
appears **zero** times in `PaymentController.php`. Both AamarPay legs now carry the query marker too
— an improvement rather than cosmetic, because the reader sits above `getStore($slug)`, so a marked
return answers "your payment was cancelled" instead of the 500 that passing an encrypted blob as the
slug currently produces.

### P4-F143 — Mollie needs a finality check, and must NOT be marked — RECORDED, NOT FIXED

`processMollie` is given **one** URL, `redirectUrl`, which receives the shopper back for paid,
canceled, expired and failed alike. **Marking it would make the P4-F044 reader refuse every
successful Mollie payment** — a shopper charged with no order written, which is worse than the
defect it would be fixing and contradicts the recorded reconciliation-path decision.

Mollie needs a provider finality branch in `getProductStatus` beside PhonePe, toyyibpay and Tap,
polling with the id `processMollie` already stores as `mollie_payment_id`. The material exists and is
simply unread on this path. **Not attempted here**: adding a gateway poll that can refuse an order is
new integration work, not a one-line correction. PayTabs is the same shape (`sendURLs()` gives one
return URL plus a callback) and is declared ambiguous for the same reason.

### P4-F144 — PayHere's `failUrl` is unmarked, and AamarPay passes a blob as the slug — RECORDED

`PayHere::checkOut()->failUrl(route('store.payment.status', $slug))` is a genuine not-paid leg with
no marker. **Not fixed and not disguised**: `RetiredGateways::PROVIDERS` lists `payhere`, so the
provider is retired and the leg unreachable. If PayHere is ever un-retired, this must be marked
first — the ratchet's comment says so at the site.

Separately, AamarPay passes `Crypt::encrypt([...])` as the **storeSlug** route segment, so the store
does not resolve and the handler fails before the order write. That is a 500 rather than P4-F044's
phantom order — a lesser and different defect, recorded rather than fixed on a guess.


---

## Post-closure: the consolidated financial-policy package (2026-11-16)

The six owner-decision findings — **P4-F124, P4-F126, P4-F127, P4-F128, P4-F032, P4-F046** — are now
measured against the owner's six proposed principles in one place:
**`docs/finance/P4-FINANCIAL-POLICY-DECISION-PACKAGE.md`**. That document is the decision record;
this register keeps the findings themselves.

**Three corrections to this register, measured at `50436028`:**

1. **P4-F124's claim that the Flutter admin door leaves `payment_status` untouched is wrong in its
   mechanism.** `DashboardController::updateStatus` *does* assign the column whenever the client
   sends the key, and the shipped app sends it unconditionally. The outcome matches only because the
   app echoes the stored value, so the write is not dirty and the observer is skipped. The test
   pinning this sends no `payment_status` at all — it pins a request shape no shipped client
   produces.

2. **"Six doors cancel an order" is wrong; there are seven.** Four write `'Unpaid'`, three do not.

3. **A same-family gap was not recorded:** `OrderObserver::updated()`'s catch is `Log::error` with
   no order id, store id or amount — below the two levels the observability census tracks — and the
   order save it guards is in no transaction. It is P4-F032's twin on the **reversal** leg.

### P4-F145 — a merchant cannot change a COD order's status from the shipped app — RECORDED

Found while measuring P4-F124. Verified end to end: the app requires and always sends
`payment_status`; the status sheet echoes the order's **current** value; COD resolves to `Pending`
under owner decision D-06; and `updateStatus` validates `in:Paid,Unpaid` — so the echo is **HTTP
422**. A second guard refuses a status change on an already-cancelled order.

**Pre-existing, not a Phase 04 regression:** the validator was present at the Phase 2.5 merge
(`4e878b8d`, 2026-11-12). It is in the decision package because any repair arising from P4-F124
needs merchants able to record a payment correction, and today they cannot on the orders most
affected. **Not fixed** — it awaits the owner's instruction, per the post-closure directive.

### Residual findings, dispositions unchanged

**P4-F134** (ordersave may record no coupon redemption), **P4-F135** (a refused coupon still burns
the allowance), **P4-F138** (`cart_id` means two different things), **P4-F143** (Mollie needs a
finality check and must not be marked), **P4-F144** (PayHere retired; AamarPay blob-as-slug) all keep
their exact recorded dispositions. None was reopened.

### `GAP-389` — the relay checkout's channel gate — CLOSED 2026-11-30

Owner-authorised, and landed in one change with its own register row on the owner's publication
decision of the same day. It is recorded here because its **three** doors are Phase 04 surfaces —
`PaymentController::whatsapp()` (the WhatsApp/Telegram relay order writer, reached by both
`POST {storeSlug?}/telegram` and `POST {storeSlug?}/whatsapp`), `Api\ApiController::ordersave()`
and `PaymentController::getProductStatus()` (`Route::any('{storeSlug?}/get-payment-status')`, the
GENERIC storefront gateway return, authorised separately after the integrator verified it by
execution on the tree that had already closed the other two) — and because a Phase 04 reader
tracing any of those writers needs to know that a refusal there is deliberate.

**The finding, the measured figures and the scope held are in `MASTER-PLAN-GAP-REGISTER.md`'s
`GAP-389` row and in `docs/security/P01-SECURITY-WORK-QUEUE.md`. They are not restated here**, for
the reason CLAUDE.md §4 gives: a duplicated figure is only safe if something checks it, and nothing
would check a third copy. In one sentence: `payment_type` was never checked against the store's own
`is_telegram_enabled` / `is_whatsapp_enabled` row, although the gate already existed on the adjacent
`get-massage` route in the same controller, so all three writers recorded a `Paid` order and credited the
merchant's wallet for a channel the store had never switched on.

**What a Phase 04 reader should take from it.**

1. **A store that HAS the channel enabled sees no change at all.** That was the owner's acceptance
   condition and it is driven end to end on the shipped journey, with the server's own stored state
   and the body `payment/whatsapp.blade.php` really posts — which carries no `payment_type` at all.
   A gate that had read the field from the body would have refused every real relay checkout while
   passing every synthesised one; mutation 11 of
   `tests/Support/bin/mutate-gap389-relay-channel.py` is that mutation, and it is caught.
2. **It is NOT a `payment_type` allowlist.** Only the two relay spellings are judged. `cod`,
   `bank_transfer` and every other spelling in `PaymentController::getValidPaymentTypes()` (50 of
   its 52 entries, measured) behave precisely as before, pinned in the
   direction that matters by
   `RelayChannelOrderGateTest::test_order_save_still_takes_an_ordinary_cod_checkout` and, on the
   generic storefront return, by
   `test_the_storefront_return_is_untouched_for_a_non_relay_payment_type`, which drives `cod`, `payu`
   and `stripe` through the identical stored state differing in that one field. **That is the
   load-bearing half on door 3**, because that one handler is where every legitimate gateway return
   lands: a gate that refused there would stop the whole platform selling, which is worse than the
   defect, and mutation 16 of the harness refuses a non-relay type on purpose to prove the case can
   see it.
3. **It does not touch `PaymentVerificationService::OFFLINE_PAYMENT_TYPES` or decision `I15`.** That
   carve-out decides WHEN a relay order settles; this decides WHETHER the store offers the relay at
   all. `GAP-263` and `TelegramOrderPaymentStatusTest` still own the settlement figures and this
   change restates none of them — that file's fixture now simply switches the channel on, which is
   the premise its subject always assumed.
4. **Eight existing test files gained the same premise**, through
   `SecurityTestCase::enableRelayChannel()`. A fixture that drives either relay route is a fixture
   for a merchant who offers the channel, and it now has to say so.
5. **One sibling defect was measured and deliberately left:** `whatsapp()`'s validator calls
   `Utility::error()` with no `return`, so it has never refused anything. The work queue carries the
   measurement — the only live limb manifests today as an HTTP 500 that writes nothing — and the
   reason it was not folded in.
6. **THE SIBLING GATEWAY RETURNS ARE HELD BY AN EXISTING CONTROL, AND THAT IS MEASURED.** The other
   six first-party gateway-return writers (`authorizenet`, `nmi`, `khalti`, `easebuzz`,
   `paiementpro`, `cinetpay`) each pass their own rail label to `storedCheckoutState()`, and
   `GAP-284`'s `stateBelongsToAnotherRail()` refuses a state stamped for a different rail — which a
   relay checkout always is. Door 3 was the ONE handler that control exempts by name
   (`MULTI_RAIL_RETURN`), which is why it was the third door. Three of the six were driven with a
   real relay state and wrote nothing; the work queue carries the figures and what was NOT read.
7. **AND THE FAMILY IS STILL NOT FULLY REMEDIATED.** One further first-party order writer in the
   same checkout family still accepts a relay `payment_type` for a store that has never enabled the
   channel — measured, by a genuine signed-in shopper. It does **not** reach the money end state
   these three did (that writer assigns an unpaid status literally and never consults
   `resolveOrderPaymentStatus()`, so no wallet is credited), but it writes a phantom relay order and
   takes real stock. It is outside the authorisation that produced this change, it was reported to
   the owner, and **its details are withheld from this public repository pending remediation** under
   the same owner decision that keeps `GAP-390` to `GAP-392` as placeholders. Do not read item 1
   above as closing the family.

---

## P4-7b — admin API authorization: the behavioural census's residual (2026-12-03)

The four `AdminApiRouteBehaviouralCensus{1,2,3,4}Test` files drive three principals over 124
`api/admin/` routes, and their declared-`UNGATED` verdicts were given a disposition each in
`docs/development/evidence/p04-p7-01-p8-02-p8-03-classification-2026-12-01.md` §4.2. Thirteen of
nineteen are correctly ungated and one is gated at field level by something a route-level verdict
cannot express. The rest were reported there as findings, and **four of those routes are closed
here, in the three findings below** — each with the predicate the SAME RESOURCE was already using
somewhere else, a read, a sibling write, or one field of the same handler, so none of these gates
invents a business rule.

**This section does not dispose of every row in that classification.** One further route is held for
an owner decision — its nearest web twin deliberately asks no permission, and which name it should
ask, if any, is a business-rule question rather than an engineering one — so it is neither gated nor
described here. Nothing below should be read as closing it.

All three keep the shape this surface already refuses with: an explicit **403**, never a 401,
because the shipped Flutter admin app force-clears its session on any 401 and would turn one denied
action into a logout. Each is driven with four legs — the platform operator, the store's own owner
and a staff member holding the name, all **admitted**, and an unpermissioned staff member of the
owning store **refused** — because a gate in this family has twice refused the store's own owner,
and a refusal-only case cannot tell a gate from a door that admits nobody.

### P4-F146 — `POST api/admin/updateStoreOwnerInfo` wrote the whole store profile with no permission — FIXED

The handler had four controls and none of them reached the store profile, which is why a reading of
it did not show the gap: `resolveOwnedStore()` settled tenancy — and tenancy admits every employee
of the merchant by design, since `creatorId()` resolves a staff row to their employer;
`mayChangeOwnerIdentity()` (P1-SEC-18) refused a *change* to the owner's name, login e-mail and
mobile; `StoreSettingsAccess::deniesRestrictedWrite()` refused a change to `currency_name` and to
**that field only** (P1-SEC-27 — the handler does not use the whole-post
`refusesRestrictedPost()`); and `ThemeEditorGate::allowsManagement()`, two calls deep inside
`ThemeConfigurationService::writeSettings()`, refused `social_media` by **omitting the key from
`updated_fields`** at the same HTTP 200 — a refusal that is neither a status nor an exception.

Everything else the handler validates and writes had no permission consulted: `store_name` —
`stores.name`, the public shop name every storefront page and every invoice prints — plus
`store_email`, `store_slug`, `custom_store_url`, the address block, `currency_format`, `site_rtl`,
`date_format`, `timezone`, `invoice_logo` and `store_image`. Measured by the census, which pinned
the rename as an ADMISSION and read it back through `DB::table('stores')`.

**Why this was a gap and not a posture.** The predicate already guarded the neighbours on this very
resource: the READ of the same block, `getStoreOwnerInfo()` (`api/admin/getStoreInfo`), is on
`refuseUnlessMayAdministerStoreSettings()`; the sibling WRITE `updateStoreLanguage()` is on
`StoreSettingsAccess::permitsStoreScreen()`; and `currency_name`, inside this same handler, is on
the same service. So the read was gated, a sibling write was gated, one field of this write was
gated, and the public shop name was not.

Gated with **`StoreSettingsAccess::permitsStoreScreen()`** — the WIDER of the two settings
predicates (operator, then tenant owner, then `Manage Setting`, else `Manage Store Setting`) —
placed **below** the tenancy refusal so a foreign tenant's answer is unchanged and the door stays
the non-oracle it documents. The wider predicate is not a concession: `AppSettingController::ThemeSettings()`,
the web Store Setting screen, writes `$store->name`, `$store->email` and `store_slug` behind exactly
it, and `AppSettingController::index()` reads `invoice_logo` and `theme_image` behind
`Manage Store Setting`. A gate asking `permits()` here would have been NARROWER than the product,
which is the failure mode this phase has already hit twice.

**It PRECEDES the three field controls rather than replacing any of them**, and that is asserted:
`AdminApiWithinTenantPermissionTest::test_update_store_owner_info_is_gated_on_either_settings_screen()`
drives a staff member who HOLDS each settings name at the owner's login e-mail and the P1-SEC-18
refusal still answers 403 with the address unchanged. Two neighbouring P1-SEC-18 premise cases —
"a prefilled form may resubmit the owner's stored values" and "staff keep the store-level fields" —
had their actor moved to a principal that can still reach the write, the same repair S45/S46 record
making when P1-SEC-27 landed; both now drive the door's refusal as well, so the narrowing is
measured and not silent.

**What it costs, stated rather than discovered in production.** A staff member holding neither
settings name can no longer save the store-profile screen from the shipped app. That is the web's
own answer for these columns. A merchant *owner* holds no permission implicitly and is admitted by
the predicate's second limb; the platform operator by its first, because `isAbleTo()` alone refuses
the operator and there is no super-admin bypass here.

**Falsified both ways.** Removing the gate re-reddens the refusal leg (the rename lands, 200).
Renaming both permission constants to names no row exists for reddens it on the GRANT leg —
*"staff granted `Manage Setting` was REFUSED, so the refusal leg beside this one has no control"* —
which is the one-sided shape this family exists to rule out.

**Contract.** The census pin was inverted in this same change, and the Contract suite's
`StoreOwnerInfoThemeWriteContractTest` case that drove a zero-permission staff member now asserts
the door's 403 in the envelope this endpoint already used for its three other refusals
(`{status: 'error', message, data: null}`) — a new REASON for an existing shape, which the shipped
app maps to `action_not_permitted` without clearing the session. The original contract it carried —
a *service* refusal reported by omission from `updated_fields` at the same 200 — is not retired with
it: it is now driven on the principal for whom the two gates disagree, a holder of
`Manage Store Setting`, who passes the door and does not satisfy `allowsManagement()`.

### P4-F147 — `GET api/admin/createreview` served the store's staff roster with no permission — FIXED

`Api\DashboardController::CreateReview()` answers the id and name of every `User` whose
`current_store` is the store — the merchant and their whole staff roster — and its only control was
`resolveOwnedStore()`, i.e. tenancy, which admits every employee of the merchant by design because
`creatorId()` resolves a staff row to their employer.

**Low severity, stated plainly.** Names and ids only: no `customers` row is read, no address,
e-mail, mobile or login state is served, and the handler writes nothing. What makes it a finding
rather than a shrug is that the repository had already taken the judgement on this exact data —
`UserController::index()`, the web screen for the same roster, is gated on `Manage User`, and
`UserController::userInfo()` records REMOVING a same-tenant limb for precisely this reason. This
door was that roster, one projection narrower, with no permission consulted at all.

Gated on **`Manage User`** through `callerMayActInStore()`, placed **below** the tenancy refusal.
The name is the web twin's own and is seeded by `Utility.php` in both directions — as a row, and
onto the global `admin` role every self-registered merchant holds — so a merchant can really grant
it, where a name no row exists for would have been a permanent 403. Through `callerMayActInStore()`
rather than a bare `isAbleTo()` because its owner limb keeps the store's own owner admitted (a
merchant holds no permission implicitly, and refusing the owner is the regression this family has
already produced twice) and its `MerchantPermissions` limb answers the platform operator the
wildcard, which `isAbleTo()` alone REFUSES.

**The review form's own WRITE is a different name and stays one.** `AddReview()` asks
`Create Testimonial`, read from `TestimonialController::store()`. This gate is about the roster this
handler discloses, not about publishing a review: the web's testimonial create screen
(`TestimonialController::create()`) serves the category tree and no roster at all, so there is no
web path on which `Create Testimonial` buys a staff member these names.

**The two refusals stay distinguishable**, which every pin here depends on: the tenancy limb above
answers `error()` — HTTP 200 with `{status: 0}` and `Store not found!` — while the permission gate
is an explicit 403. No leg keys on a status code both controls could produce.

**What it costs, stated rather than discovered in production.** The shipped admin app declares this
endpoint as `createReviewUrl` in `base_api.dart` and the field is **commented out** there, which the
generated contract manifest records (`commented: true`) — so no live app call changes behaviour, and
`tests/Contract` is unaffected. Were the field restored, a staff member holding neither `Manage User`
nor an owner/operator identity would see the 403 instead of the roster, which is already the web's
own answer at `UserController::index()`.

The four legs are
`AdminApiWithinTenantPermissionTest::test_createreview_is_gated_on_manage_user()` — the platform
operator, the store's own owner and a named colleague holding `Manage User` all admitted with the
roster present, and the colleague's unpermissioned counterpart refused with it absent.

**Falsified both ways.** Removing the gate statement re-reddens the refusal leg (the roster comes
back at HTTP 200). Renaming the permission to one no row exists for reddens it on the GRANT leg —
*"staff granted `Manage User` was REFUSED, so the refusal leg beside this one has no control and
proves nothing: a gate that admits nobody passes it"* — which is the one-sided shape this family
exists to rule out.

**The census pin was inverted in the same change.** `createreview` was one of census 1's six
`UNGATED` rows and is now one of its twenty-six gated ones, asserted with the owner's admission
beside the refusal so that "nobody got in" cannot pass for a gate. Its catalogue row named
`Manage Review` — a permission **no row exists for**, inert while the row was ungated because the
permitted-principal drive is made only for a gated row — and now names what the handler asks for,
the same correction `deletereview` needed when it was gated on 2026-11-25.

### P4-F148 — `GET api/admin/categoryproduct` and `GET api/admin/createproduct` served catalogue lists that are gated one route away — FIXED

Two read doors in `Api\DashboardController` whose only control was `resolveOwnedStore()`, i.e.
tenancy, which admits every employee of the merchant by design:

- **`CategoryProduct()`** answered `Product::select('id', 'name')` for a category of the store. The
  same `products` rows unfiltered are `ProductList()`, which has asked **`Manage Products`** since it
  was written, and `VariantList()` asks it too. A per-category projection of a gated list cannot be
  weaker than the list, so this door now takes the list's own name.
- **`CreateProduct()`** answered the store's whole category tree (id and name) and every
  `ProductVariant` row (id and variant). **Both** lists are gated elsewhere on this very surface —
  `CategoryList()` on `Manage Product Category` since 2026-11-25, `VariantList()` on
  `Manage Products` — so the form that bundles them was the weakest door to the same two sets.

**`CreateProduct()` takes `Create Product`, which is neither of those two, on purpose.** It is the
API's half of `ProductController::create()`, the web product form, which renders the same screen's
categories, taxes, shipping, brands and labels behind `Create Product` — *deliberately the same
permission its own `store()` write uses*, because a read path must not allow what the write path
forbids (F160, following F157). The API's own write twin `AddProduct()` asks `Create Product`
through the same helper. So this read is exactly as narrow as the write it feeds, and it takes its
name from the screen rather than from the two lists. An any-of gate naming the two list permissions
would have been **wider than either list**: `callerMayActInStore()` is an any-of, so a holder of
`Manage Product Category` alone would have read the variant rows `VariantList()` refuses them.

**`Create Product` is singular, and the plural is not a permission in this product.**
`Utility::addNewData()` seeds `Create Product` beside the plural `Edit Products` and
`Delete Products`; `Create Products` occurs nowhere in the seeds. Census 1's catalogue row had named
the plural, which was inert while the row was `UNGATED` (the permitted-principal drive is made only
for a gated row) and would have become a permanent 403 the moment the door was gated — the same
correction `deletereview` needed on 2026-11-25 and `createreview` needed here.

**Both gates use `callerMayActInStore()`, though `ProductList()` and `VariantList()` use
`refuseWithoutPermission()`.** That helper has no owner limb, which is why the census records
`couponlist` and `Top_orders` refusing the store's own bare owner; reproducing a known defect on a
new door would be shipping it on purpose. The owner-limbed helper also answers the platform operator
the wildcard, which `isAbleTo()` alone refuses.

**Placement.** Below the tenancy refusal, so a foreign tenant keeps the answer it already gets and
the two refusals stay distinguishable (`error()`'s HTTP 200 with `{status: 0}` above, an explicit 403
here); and **above** `CategoryProduct()`'s validator, like `AddProduct()`'s gate on the same
resource, because whether a caller may read the catalogue does not depend on the shape of their
input — and a validator sitting above a gate is one of the ways a refusal test passes for the wrong
reason.

**Counter-evidence, recorded rather than resolved silently.** `categoryproduct`'s nearest web
analogue is not only `ProductController::index()`. `TestimonialController::get_product()` serves the
same per-category product list on the web behind **a store predicate and no permission at all**, and
its own comment says so deliberately: three features share that dropdown and any single permission
name picked there would break it for the other two, so the question of which name it should ask, if
any, is recorded for the owner. That is a reason not to reach for a name on *that* handler, and it
does not transfer to this one: the API route is in no shared screen, its sibling list routes in the
same controller already ask `Manage Products` for the same rows, and leaving it open would have made
the API the weaker of two doors to one dataset. If the owner later rules on the web dropdown, this
gate is the row to revisit with it.

**What it costs, stated rather than discovered in production.** A staff member holding neither name
can no longer populate a category's product picker or open the product-create form from the shipped
app. That is the web's own answer for both screens (`ProductController::create()` refuses the form
outright without `Create Product`). The store owner is admitted by the helper's owner limb and the
platform operator by its wildcard limb. The two doors differ in exposure and the generated contract
manifest says which: the shipped app declares `createProductUrl` and calls it (not commented out),
so the product-create form is a live path and a staff member needs `Create Product` — the same name
the web form has required since F160 — while `categoryproduct` is in **no** field of the app's
`base_api.dart` at all, so that gate changes no live client call.

**Falsified both ways, separately for each door.** Removing either gate statement re-reddens that
door's refusal leg and leaves the other green — measured one at a time, because a single revert that
reddens both cases proves neither. Renaming either permission to one no row exists for reddens that
case on the **grant** leg — *"staff granted `Manage Products` was REFUSED, so the refusal leg beside
this one has no control and proves nothing: a gate that admits nobody passes it"* — and the gate
statement's uniqueness was asserted at each site before it was touched, since both permission names
occur more than once in the file.

**Census 1's two pins were inverted in the same change.** Its `UNGATED` set goes from six at the
start of the day to **three** (`base_url`, `countries`, `get-currency-rates`, each open for a stated
reason) and its gated set to twenty-eight. Each inverted pin asserts the refusal **with** the
subject of the door read back — the product name, the category name and the variant name absent from
the refusal and present for the owner — so neither case can pass on a payload that never carried the
data.

## P04-P2-03 — preview versus charge, swept across every coupon type (2026-12-06)

Owner instruction, after three divergences had been found in this one pair of handlers — scope,
exclusions and amount, each invisible until both sides were driven on the same basket:

> for each coupon type the product supports, drive `apply_coupon()` and the charge path on one
> identical basket and assert they agree, on both the figure and which lines carry it. Enumerate the
> types from their own definition rather than a list you write by hand … Where a type diverges,
> report the figures before changing anything … Where a type agrees, the agreement is the deliverable
> and a passing case is the evidence.

**THE ENUMERATION.** There is no `Coupon` constant and no enum column — `coupons.coupon_type` is a
`string` whose migration comment says *"percentage / flat"* and is already short by one. What a
merchant can create is the `Form::select('coupon_type', [...])` option list in
`coupon/create.blade.php` and `coupon/edit.blade.php`, so **both** are parsed by balanced brackets,
compared with each other, and compared with the test's own case map:
**`percentage`, `flat`, `fixed product discount`** — three, confirmed against a census of every
`coupon_type ==` arm in `app/` and `packages/workdo/`, which recognises no fourth string. A type
added to either form now reddens `PreviewAndChargeAgreePerCouponTypeTest::test_premise_the_types_are_enumerated_from_the_merchant_forms_and_not_by_hand`
(mutation-proved: a fourth option in the create form fails it, naming the type and the form that
disagrees). **The first version of that parser took a fixed-length window after `'coupon_type'` and
read the control's ATTRIBUTE array too, reporting `class`, `id` and `data-role` as coupon types** —
a census matching more than its subject, caught by its own form-against-form comparison.

**THE BASKET, identical for every row below:** two 100.00 lines at quantity 1, 10% tax exclusive, so
the pre-coupon basket is **220.00**. The charge is `POST api/{slug}/cart-list`'s
`total_coupon_price` (what every order writer reduces the basket by); the preview is
`POST api/{slug}/apply-coupon`'s `amount` (what the shopper and the shipped Flutter app are shown).

### The three agreements — the deliverable

| type | coupon | charge | preview | note |
|---|---|---|---|---|
| `percentage` | 10% | **22.00** | **22.00** | and the BASE agrees: both take 10% of 220.00, tax inside. A preview taking 10% of the 200.00 of goods would read 20.00 |
| `flat` | 30.00 | **30.00** | **30.00** | once per basket, where the basket can afford it |
| `fixed product discount` | 10.00, one line named | **10.00** | **10.00** | bought by the two rulings of 2026-12-06 rather than found |

Falsified: dividing the preview's percentage base by 200 instead of 100 reddens two cases.

### P4-F149 — a `flat` coupon larger than the basket: the charge caps it, the preview does not, and the preview publishes a negative figure

MEASURED on a 5000.00 flat coupon against the 220.00 basket:

```
charge  total_coupon_price      220.00    the P4-2 cap, min(basket, discount_amount)
preview amount                 5000.00
preview coupon_discount_amount 5000.00
preview discount_price        -4780.00    (220.00 - 5000.00)
preview final_price               0.00    in the same payload as the -4780.00
```

So the response contradicts the charge **and itself**: it says the shopper pays nothing and that the
discount is negative four thousand. This is **`P4-F120`'s first half arriving on the preview** — same
root expression, the raw `$coupon->discount_amount` — and the owner's 2026-12-06 `F120` ruling was
about the ORDER columns and does not reach this payload. The charge is safe (`P4-2`'s cap holds, and
`ordersave()` refuses a figure larger than the basket), so no money moves wrongly; what is wrong is
what the shopper is told and a negative money field reaching the shipped app.

**RULED BY THE OWNER 2026-12-06 AND FIXED.** Verbatim: *"the preview carries the charge's cap …
Apply the same cap to the preview, and let a discount never exceed the basket."* The cap was lifted
out of `CouponBasketAllocator::forBasket()` into **`CouponBasketAllocator::basketDiscountFor()`**, so
there is **one expression and not a second `min()`** — the preview and the charge now call the same
function, and a change to the cap cannot reach one side only. Re-measured on the same basket after
the fix:

```
charge  total_coupon_price      220.00    unchanged
preview amount         5000.00 ->  220.00
preview discount_price -4780.00 ->    0.00
preview final_price        0.00    now consistent with both
```

`coupon_discount_amount` is deliberately **left at 5000.00**: it is `P4-F150`'s key, it is a contract
question routed to `CR-01`, and no key was renamed or removed by this fix. Pinned by
`PreviewAndChargeAgreePerCouponTypeTest::test_a_flat_coupon_larger_than_the_basket_is_capped_on_both_sides`.
**Mutation-proved:** restoring the pre-fix uncapped expression at both preview sites reddens exactly
that one case, *"Failed asserting that 5000.0 is identical to 220.0"* — and the `percentage` case
stays green under the same mutation, because 10% of 220.00 never reaches the cap, which is why this
was invisible on two of the three types.

### P4-F150 — on a `percentage` coupon the preview publishes the configured RATE in a money-named field, beside the money

MEASURED, same basket, 10% coupon: `amount` **22.00** (agrees with the charge) while
`coupon_discount_amount` is **10.00** — the percent. Both are true to their own source:
`apply_coupon()` assigns `$coupon_array['coupon_discount_amount'] = $coupon->discount_amount` on the
non-fixed arm and `$coupon_array['amount']` after the percentage has been resolved to money, so one
response carries two different numbers for one discount. `coupon_info.coupon_discount_amount` is
built from the same value and **that is the field a client posts back to `order-save`** — harmless
for the charge, because `P01-SEC-14` D1 writes the money from the server's own verdict, and a
display question otherwise.

**RULED `D-28` BY THE OWNER 2026-12-06 — CANDIDATE (B), AND IMPLEMENTED IN FULL.** Verbatim: *"add
`coupon_applied_amount` carrying the money. Do not change what `coupon_discount_amount` returns."*
The money is published as **`coupon_applied_amount`**, at the top level and inside the `coupon_info`
a client round-trips to `order-save`, derived **once** from `$coupon_array['amount']` immediately
before `apply_coupon()`'s single return — not copied onto each of the six arms, because a sixth copy
of a figure in this method is what `P4-F118` (three copies, two signs) and `P4-F152` (four copies,
three missing guards) were both fixed under. The payload's docblock now states where a reader meets
the key that `coupon_discount_amount` is the configured **RATE** for `percentage` while
`order_coupon_details.coupon_discount_amount` — the column of the same name — holds **money**, the
configured value living in that table's `coupon_discount_number`. **The decision did NOT need the
client measurement finished, which is the transferable part:** the shipped admin app reads neither
key (zero and zero), the storefront themes and Lynomia were never measured, and *"no money is wrong
on the wire — only the NAME is"*, so candidate (A) would have silently re-priced every unmeasured
reader while (B) cannot. Pinned by
`PreviewAndChargeAgreePerCouponTypeTest::test_the_preview_publishes_the_rate_and_the_money_in_one_response_for_a_percentage_coupon`:
10.00 against 22.00 on one basket, both new keys asserted present and equal to the money, **and the
two keys asserted to be DIFFERENT numbers** so they cannot be merged into one later — a 10%
coupon is the cheapest fixture on which they cannot be confused, since `flat` and
`fixed product discount` both make them coincide. Mutation-proved in both directions: wiring the new
key to the configured value fails *"10.0 is identical to 22.0"*; removing the keys fails
*"`coupon_applied_amount` is missing"*. **No key removed, no key renamed, no status code moved.**
**Still unmeasured and recorded rather than closed with the row:** whether any storefront theme or
the Lynomia surface reads `coupon_discount_amount` today — if one does it is reading a rate as money
on every `percentage` coupon, which is a client display defect and not a question about this payload.

**THE ESCALATION AS IT WAS PUT, kept because the ruling's ground is in it:** Verbatim:
*"If it renders money, the value becomes the component … If it renders a rate, the key keeps its
value and the component arrives under an unambiguous new name. Either way no key is removed or
renamed, and no path gains a 401."* The question, both candidate fixes and the evidence a client lane
must bring are written up as **`CR-01` in `docs/development/BACKEND-CONTRACT-REQUESTS.md`**, a file
opened for this row. **No code changed.**

Two measurements taken here so the answering lane does not repeat them. (1) **The name already means
MONEY one layer down:** `order_coupon_details` carries **both** `coupon_discount_number` (the
coupon's configured value — a rate for `percentage`) and `coupon_discount_amount` (the money), so the
payload key and the identically-named column disagree today; `App\Support\Commerce\PrintedCouponFigures`
exists because printing the wrong one of that pair produced *"-22%"* for a 10% coupon. (2) **The
shipped ADMIN app is not a consumer, both halves measured** in `/home/user/StoreSyria_app98/lib`:
`coupon_discount_amount` occurs **0** times and `apply-coupon`/`applyCoupon` **0** times — consistent
with `CLAUDE.md`'s note that `api/{slug}/…` has no first-party client, but **not** a closure of the
row, because the storefront themes and the Lynomia chat surface are separate clients and a zero in
one repository is not a zero in all of them.

### P4-F151 — `coupons.sale_items`, the merchant's "do not stack on flash-sale products" switch, is honoured by the PREVIEW ALONE

**CENSUS, not a reading of one handler:** with comments stripped, `sale_items` occurs in `app/` in
exactly two files — `Api\ApiController::apply_coupon()` (five arms) and `CouponController`'s two
writers. **`Cart`, which is the whole of the charge arithmetic for every order writer, never
mentions it.** `DiscountStackPolicy` calls the flag *"the approved business flag"* for precisely this
purpose. The set of two is asserted, so a third file — the fix, or a second copy of the flag's
meaning — reddens it.

MEASURED on this basket with `sale_items = 1` and an active flash sale:

| flash sale covers | coupon | preview | charge |
|---|---|---|---|
| both lines | `flat` 30.00 | **REFUSED**, *"This coupon has expired."* | **30.00** |
| both lines | `fixed product discount` 10.00 | **REFUSED**, same message | **10.00** |
| the named line only | `fixed product discount` 10.00 | **REFUSED**, *" Sorry, this coupon is not applicable to selected products."* | **10.00** |
| the named line only | `flat` 30.00 | 30.00 | 30.00 (agrees — the flat arm uses the sale set only for the whole-basket refusal) |

**THE DIRECTION IS THE OPPOSITE OF THE OTHER THREE DIVERGENCES AND THAT IS WHY IT IS ITS OWN
FINDING:** here the shopper is told the coupon is dead and is then charged as though it applied, so
the **MERCHANT** pays a discount their own coupon excluded. Scope, exclusions and amount all
overstated what the shopper would receive; this one understates it and costs the merchant. The
refusal wording is reported with the figures because *"This coupon has expired."* is what the
shopper actually reads about a coupon that is live.

**RULED BY THE OWNER 2026-12-06 AND FIXED. The ruling is a THIRD thing, neither of the two the code
implemented.** Verbatim: *"`sale_items` narrows the applicable line set. It does not refuse the
coupon. … A basket with one sale line and one ordinary line gets the discount on the ordinary line.
A basket where every line is excluded gets no discount and a sentence saying why — 'this coupon does
not apply to items on sale' — not an expiry claim."*

**THE OLD REFUSAL WAS NOT EVEN THE REFUSAL IT LOOKED LIKE, and this is the sub-finding worth
carrying:** the preview tested **set equality** between the basket's product ids and the flash-sale
set, not eligibility. So a basket that was a strict **subset** of the sale set — every single line
excluded — fell through the comparison and was discounted **in full**. The flag refused the baskets
it could prove nothing about and admitted the ones it was written to stop.

Built as **one shared predicate**, per the ruling, in `App\Support\Commerce\FlashSaleExemption`:
`excludedProductIds()`, `excludesLine()`, `eligibleSubtotal()`, `eligibleLineExists()`. Every side now
asks it — `Api\ApiController::apply_coupon()` (every arm that read the flag), `Cart::getCouponTotalAmount()`,
`Cart::cart_list_cookie()` and `CouponBasketAllocator::{forBasket,discountForLine}` — so the two-file
census stays the guard rather than becoming the thing to work around: it now asserts `sale_items`
in exactly `CouponController` + `FlashSaleExemption`, and `FlashSaleExemption` referenced by exactly
the four files above. Re-measured on the same basket after the fix:

| flash sale covers | coupon | preview | charge |
|---|---|---|---|
| both lines | `flat` 30.00 | REFUSED, ***"This coupon does not apply to items on sale."*** (was *"This coupon has expired."*) | **30.00 -> 0.00** |
| both lines | `fixed product discount` 10.00 | REFUSED, *" Sorry, this coupon is not applicable to selected products."* — truthful, and asserted **not** to contain *"expired"* | **10.00 -> 0.00** |
| the named line only | `fixed product discount` 10.00 | REFUSED, same truthful message | **10.00 -> 0.00** |
| the named line only | `flat` 30.00 | **30.00** | **30.00**, and the allocator puts **0.00 on the sale line and 30.00 on the ordinary line** |

**The money leak is the charge column: a merchant with this flag on was paying the discount their own
coupon excluded, on every such basket, and the figure is the whole coupon.** The new refusal string is
translated in both catalogues (`en.json`, `ar.json`), asserted by
`::test_the_new_refusal_is_translated_in_both_catalogues`.

**A PER-LINE PREDICATE ALONE IS NOT ENOUGH FOR `flat`, AND THE HALF-FIX THROWS AWAY THE COUPON.** With
only `excludesLine()` in place, the one-sale-line basket gave the eligible line
`30.00 x 110/220 = 15.00` — the pro-rata denominator was still the WHOLE basket, so half the coupon
evaporated against an excluded line. The fix narrows **both** the flat budget and the pro-rata
denominator to `FlashSaleExemption::eligibleSubtotal()` (`CouponBasketAllocator::$flatBase`), which
produces the ruling's 30.00. The spend range is still judged on the **whole** basket, deliberately: a
minimum-spend condition is about what the shopper is buying, not about what the coupon may discount.

**AND THE FIX'S OWN FIRST VERSION CARRIED A SECOND MONEY DEFECT, CAUGHT BY ARITHMETIC RATHER THAN BY
A TEST — BOTH HALVES WERE GREEN.** It handed the allocator and the preview arm the SAME narrowed
figure, re-summed out of whichever line array each site happened to hold. There are **two bases, in
different units**, and this fixture cannot tell them apart because on it they are both 220.00:

| what needs it | the right figure | what the wrong one does |
|---|---|---|
| the **pro-rata denominator** (`CouponBasketAllocator::discountForLine()` divides a line total by it) | the eligible **LINE MASS**, 110.00 on the one-sale-line basket | **the two forms COINCIDE at 110.00 there, so the swap reddens nothing — measured.** They part once the baseline holds anything in no line (carriage): at a 240.00 baseline over two 100.00 lines with one excluded the denominator is 100.00 against `baseline - excluded` 140.00, and a flat 30.00 coupon pays the surviving line 30.00 × 100/140 = **21.43**. A constructed figure, stated as one |
| the **percentage base** in the preview | the caller's own `$spendBaseline` (`cart_list`'s `total_final_price`) **less** the excluded mass | a re-sum of `product_list` agreed at 220.00 **by luck** and moves the base on any basket where the two differ — a silent re-pricing of every percentage coupon |

So `FlashSaleExemption` carries **both**: `eligibleSubtotal()` (line mass, for the denominator) and
`eligibleBaseline()` (subtraction, for the base), with each one's docblock naming the figure the
other would produce. The subtraction form is also what makes the flag-off case *provably* inert —
nothing excluded, so the caller's own figure comes back unchanged, and no live basket can move.
Pinned by `::test_the_pro_rata_denominator_and_the_percentage_base_are_two_different_figures`, which
drives both predicates on a baseline deliberately **unequal** to the line sum (240.00 against
200.00) and asserts they answer different numbers, so the coincidence that hid the substitution
cannot come back. **AND THE TWO MUTATIONS SAY OPPOSITE THINGS, WHICH IS THE WHOLE REASON THE DIRECT
CASE HAD TO BE WRITTEN:** making `eligibleBaseline()` re-sum instead of subtract reddens it at once
(*"Failed asserting that 200.0 is identical to 240.0"*), while handing the ALLOCATOR the baseline
form in the integration case reddens **nothing** — 14 passed — because there the two figures are the
same 110.00. An integration fixture whose two candidate bases coincide cannot test which one a call
site uses, however much money depends on the answer. **A second premise in the same case:** `sale_items` is **not** in
`Coupon::$fillable`, so `new Coupon(['sale_items' => 1])` silently drops it and every flag-on
assertion would read the flag-OFF answer — the flag is set directly and asserted before it is
relied on.

**Mutations, each reddening exactly one case:** (A) dropping `Cart::getCouponTotalAmount()`'s per-line
guard, (B) dropping `discountForLine()`'s early return, (C) not passing the eligible subtotal to
`forBasket()`. **(A) initially reddened NOTHING** — 12 passed — because every live path reaches that
function through the allocator, whose own check fires first; `::test_the_per_line_charge_function_refuses_an_excluded_line_by_itself`
was added to drive it directly (110.00 for the excluded line against 80.00 for the ordinary one), and
then mutation A reddened exactly that case. A guard whose mutation is green is either dead or
shadowed, and finding out which is the point.

### P4-F153 — `coupon_limit_x_item`, the merchant's per-item limit, is enforced where the shopper is SHOWN a figure and inert where they are CHARGED

**Found by building, not by reading:** `P04-P2-03`'s residual named `coupon_limit_x_item` as *"out of
scope in `FixedProductDiscountScope`'s docblock"*, which is an **engineering note and not an owner
decision** — so the owner's 2026-12-06 instruction was to measure whether the field is configurable
before accepting that reading.

**IT IS FULLY CONFIGURABLE.** The control is on `coupon/create.blade.php` and `coupon/edit.blade.php`,
labelled *"Limit usage to X items"* with translations in **both** catalogues, and
`CouponController` writes it on store **and** on update. A merchant can set a limit, reopen the edit
screen and read it back, and watch the storefront quote it. **And `Cart`,
`CouponBasketAllocator` and `PaymentService` held ZERO occurrences of the column**, so the limit was
honoured by `apply_coupon()` alone. MEASURED on a 10.00 `fixed product discount` naming one line,
limit 1:

| basket | charge | preview |
|---|---|---|
| two qty-1 lines, one named | **10.00** | 5.00 |
| the **named** line at qty 2 | **10.00** | 3.33 |
| two qty-1 lines **plus a third unrelated** | **10.00** | 3.33 |

**THREE DEFECTS IN ONE TABLE, AND ONLY THE FIRST IS THE ONE THE RESIDUAL NAMED.** (a) The charge
column never moves: the limit is inert exactly where money is, so the merchant pays for two items
having allowed one — `P4-F151`'s direction, in a second limb of the same family, and the second time
in one day that a limb which looked like it was already guarding turned out to guard only the
display. (b) Row three shows the **shopper's unrelated purchase shrinking the merchant's allowance**
(5.00 → 3.33), because the shipped clause divided by `array_sum($quty)`, the whole basket's quantity,
qualifying or not. (c) Rows two and three are **the same figure from different causes**, which is the
proof that the old divisor was not asking about the coupon at all.

**FIXED, through the existing pricing path and as one expression**, per the instruction *"never as a
second engine"*: `FixedProductDiscountScope::qualifyingUnits()` counts the units the coupon may
discount (asking `appliesTo()` and `FlashSaleExemption::excludesLine()`, so the rule is not copied)
and `::itemLimitFactor()` answers what fraction the coupon keeps. The charge's allocator takes it as
`CouponBasketAllocator::$itemLimitFactor`, derived once in `forBasket()` because a per-line call
cannot see the basket's quantities; both preview arms call the same two functions. AFTER:
**10.00 / 5.00 / 10.00**, the two sides agreeing on every row.

**THE ONLY CHARGE FIGURE THAT MOVES is 10.00 → 5.00 on a qualifying line of two units against a
limit of one** — the merchant's own limit binding for the first time. Every basket with no limit set
is untouched by construction: the factor is **1.0** for a null or non-positive limit and for every
coupon type but `fixed product discount`, and a caller that passes no unit count gets 1.0, so an
un-updated call site cannot start capping silently either.

**ONLY `fixed product discount` IS AFFECTED, and that is a reasoned scope rather than caution.** A
`flat` coupon is one amount per basket and a `percentage` is a proportion of one; neither has a
per-item quantity for a per-item limit to bind on, and the shipped clause sat in the fixed-product
arm alone. Scaling those two would re-price every such coupon on an unruled reading of a field that
means nothing to them.

#### Two things escalated rather than guessed

**(1) THE UNIT OF THE LIMIT — ESCALATED, THEN RULED THE SAME DAY: UNITS.** The column is
`coupon_limit_x_item`, the label says *items*, and the only shipped implementation summed
`$item->qty`, so **units** is what the product says and that is what was implemented. But the
owner's amount ruling had made the discount **per LINE**, so the two readings diverge on a
qualifying line of quantity 2 with a limit of 1:

```
reading "units":  2 qualifying units > 1  ->  the coupon keeps 1/2  ->   5.00   <- RULED
reading "lines":  1 qualifying line  <= 1  ->  no cap at all        ->  10.00
```

**RULED 2026-12-06, verbatim:** *"`coupon_limit_x_item` counts UNITS, not lines … a merchant reading
'Limit usage to X items' on a qty-2 line expects one item discounted, not two."* With the ground that
settles the apparent conflict: *"My earlier per-LINE amount ruling was about where the discount
ATTACHES, not about what the cap COUNTS; it does not extend here."* So the implementation stands and
the **reasons** were added to `FixedProductDiscountScope::itemLimitFactor()`'s docblock, including
that per-line was considered and that the two differ by the whole cap — **because a basket of qty-1
lines makes the readings coincide**, and the ruling was made explicit so whoever meets such a fixture
does not re-litigate it. That is this family's standing lesson again: a fixture whose two candidate
bases agree cannot test which one a call site uses.

**(2) THE `D-18` BOGO ORDERING, AND THE ENGINE IT NAMES IS VENDORED.** There is no buy-X-get-Y
feature of this project's own; the engine is **`packages/workdo/ProductPricing`**, whose rules carry
`buy_quantity` / `get_quantity`, and it is the same module `P4-F069` is about.

**A NAMING MISMATCH, REPORTED AND NOT RESOLVED HERE, BECAUSE RESOLVING IT WOULD MEAN INVENTING
SOMETHING.** The BOGO ordering was handed to this lane as decision **`D-18`**, while `D-18` in this
repository's own registers names a different decision entirely — the `$plan` fix hold. So the
ordering decision is real and was quoted verbatim, but its id does not resolve against the registers
here, and nothing in this entry depends on which id it carries. Recorded so that a reader who greps
`D-18` and lands on the `$plan` hold knows the two are not the same decision, rather than concluding
one of them is misfiled. It rewrites the LINE
PRICE inside both cart readers and leaves the cart row's `qty` unchanged, so a unit it has made free
is still a unit. With the limit counted in units, **a free unit consumes part of the merchant's
per-item coupon allowance**:

```
one qualifying line, qty 2, BOGO makes the 2nd unit free, coupon limit 1 item
  units counted  = 2  (the free unit included)  -> the coupon keeps 1/2
  units "bought" = 1                            -> the coupon keeps all of it
```

So `coupon_limit_x_item` and *"BOGO resolves BEFORE a coupon"* can disagree on a real basket.
**ESCALATED ON A CENSUS, THEN RULED AND THEN DRIVEN — in that order, and the order matters because
this entry twice claimed the measurement was out of reach.** The census, over the comment-stripped
vendored `ProductPricingRule.php`: `productPricingApply()` assigns exactly **two** keys —
`final_price` and `product_discount_price` — and writes a quantity **nowhere** (zero `$item->qty =`,
zero `$cart_value->qty =`, zero `$product_list_values['...qty...']` targets, zero `->update(`). At
the other end `ApiController::cart_list()` consumes only `product_discount_price`, `final_price`,
`sale_price`, `apply_conditions`, `qty_json` (client display metadata) and `totalQtyDiscount` —
**never the line's `qty`** — while `qualifyingUnits()` reads `qty` off the cart line.

**RULED 2026-12-06: the free unit DOES consume the allowance**, on two grounds, the second of which
is the census above. *"(a) The cap is the merchant's limit on how many items one coupon may discount;
a unit the pricing engine made free is still an item in the basket the coupon would otherwise have
discounted. (b) There is no authoritative 'units bought' figure to read … counting units-bought would
mean DERIVING a second quantity basis beside the cart's — a parallel pricing engine, which §9
forbids."* Both are in `itemLimitFactor()`'s docblock.

**AND NOW DRIVEN RATHER THAN READ**, per the instruction, using the premise work below:
`PricingModulePremiseTest::test_a_bogo_free_unit_still_consumes_the_per_item_coupon_allowance()`
loads `ProductPricing`, runs the module's own migration, sets `all_rules_condition` and fires a
`buy_x_get_x` rule making the second unit free. MEASURED: `product_discount_price` **100.00**,
`sub_total` **220.00 → 120.00**, the line's `qty` still **2**, and the coupon at **5.00** of its
10.00 — the ruling, on a real basket. **Three ways that case could have passed for the wrong reason
are each closed by an assertion of its own:** the engine not firing (proved load-bearing — setting
`all_rules_condition` to `none` reads 0.00 against the expected 100.00), the line's quantity having
been rewritten after all, and the unit count being a line count (mutating `qualifyingUnits()` to
`$units += 1` reddens it). **A fourth was met while building it and is recorded in the case:** listing
BOTH modules in the plan column opens the `WholesaleProduct` gate too and the reader answers HTTP 500
on a class that is not loaded — leg 4 of the premise arriving as an obstacle in the first real use of
the premise.

**Pinned by** `PreviewAndChargeAgreePerCouponTypeTest` — eight new cases: the limit binding on the
charge, the halving on two qualifying units, the unrelated product that must not move the figure, the
**doubling** a limit larger than the basket would produce without the clamp, a **no-limit control**
proving the new expression bought nothing, a comment-stripped census asserting that only
`CouponController` and `FixedProductDiscountScope` may name the column, and **two on the guest
reader** (see below). The
`sale_items` referrer census moved 4 → 5 files **and said so**, which is the guard working:
`FixedProductDiscountScope` now asks the exclusion predicate, as a consumer rather than a second
copy — it names no column of its own, so the writer census still reads exactly two.

**Mutations, and the no-op one CHANGED THE CODE.** Removing the unit count from the signed-in charge
reader reddens the halving case (*"10.0 is identical to 5.0"*); making `qualifyingUnits()` stop
filtering to qualifying lines reddens **four** cases at once; inverting the ratio reddens with
*"20.0 is identical to 5.0"*. **But changing `<=` to `<` at the boundary reddened NOTHING** — with
units equal to the limit the fall-through returns `limit / units` = 1.0. **THAT IS NOT A DEFENSIVE
GUARD, IT IS THE CAP WRITTEN TWICE**, and the standing rule is that two guards covering for each
other are one assertable decision and one decoration. So the comparison was **deleted** and the
ratio is now clamped once, `min(1.0, (int) $limit / $qualifyingUnits)`. **Behaviour is identical in
all three regions** — units below, at and above the limit — so no figure moved; what moved is that
the cap is now assertable, and a new case holds it: ONE qualifying unit against a limit of TWO,
where the unclamped ratio is **2.0** and would turn the merchant's limit into a **doubling**, 20.00
off a 10.00 coupon. Re-measured after the collapse: `min` → `max` reddens **two** cases (the
doubling and the halving), dropping the clamp reddens **one** (the doubling, exactly and only).
That is the second time in two days a mutation which cannot fail read as a caught mutant — the first
was `(array) $decoded` — and the first time the response was to remove the thing that could not
fail rather than to find a sharper mutation.

**THE GUEST TWIN IS NOW DRIVEN, AND "WIRED IDENTICALLY" IS WHY IT HAD TO BE.** The first version of
this entry recorded the guest reader as a coverage limit: `Cart::cart_list_cookie()` takes the same
fourth argument, and the only thing said about it was that it LOOKS like the path next door — which
is a money path whose evidence is a resemblance. Two cases now drive the guest reader itself: the
limit binding (**5.00** on two qualifying units against a limit of one) and the unrelated guest line
that must not move the figure (**10.00**). **Mutating the guest call site ALONE — dropping its unit
count and leaving the signed-in one intact — reddens exactly one case and nothing in the signed-in
set**, which is the proof that the two readers are each covered by their own evidence rather than one
covering for the other. The unrelated-line case does **not** redden under that mutation, correctly:
with one qualifying unit the factor is 1.0 either way, so it guards the divisor rather than the
pass-through, and that is stated rather than left as an apparent gap. **And its premise assertion
earned its place immediately:** the helper first read `product_list` off the top level, where
`cart_list_cookie()` returns the WRAPPED `{status, message, data}` payload, so both cases were
reading a key that does not exist — the premise check failed instead of agreeing with the
expectation.

### P4-F152 — the first `sale_items` arm still spreads an unguarded `array_merge`

`apply_coupon()`'s earliest flash-sale block builds `array_merge(...$saleEnableArray)` from
`json_decode($sale->sale_product, true)` with no `is_array()` guard, so a `flash_sales` row whose
`sale_product` is null or not a JSON array is a **TypeError**, not a refused coupon. The same
expression inside the `fixed product discount` arm was guarded while unifying the scope rule; this
copy was not, because it is in a different arm of the same method. Not a divergence and not a figure
— a crash.

**RULED BY THE OWNER 2026-12-06 AND FIXED, in the same change as `P4-F151`:** *"fix the crash … Guard
both arms the same way."* **There were FOUR copies of the collector, not two, and THREE were
unguarded** — found by replacing all four with one call to
`FlashSaleExemption::excludedProductIds()`, which does `if (! is_array($decoded)) { continue; }`
before collecting, so the guard exists once and the arms cannot drift again. A second measured
hazard went with it: the ids are **strings** in `flash_sales.sale_product` and **integers** in the
basket, so the membership test is normalised in the predicate rather than at four call sites. Pinned
by `::test_a_flash_sale_row_with_no_products_is_skipped_rather_than_fatal` (both sides 30.00, no
TypeError). **Mutation-proved, on the second attempt:** replacing the guard with `(array) $decoded`
reddened nothing, because the cast is a behaviourally equivalent guard for `null` — a no-op dressed
as a mutation. Restoring the real pre-fix expression, `array_merge($ids, ...[$decoded])` over a null
row, reddens that case with a `TypeError`. **A mutation that does not redden is not evidence until
you have checked it is actually a mutation.**

**Pinned by** `tests/Feature/Commerce/PreviewAndChargeAgreePerCouponTypeTest` — **22 cases / 177
assertions** (13 / 112 before `P4-F153` and `D-28`; 8 / 71 when the three divergences were still
measurements): the type enumeration, the
three agreements, the `sale_items` two-file census, the three ruled cases above with their post-fix
figures, and the two mutation-exposed cases the live paths shadow. Every divergence case stated
*"MEASURED, NOT WANTED"* and named the figure a fix would produce — which is what made closing each
one a one-line expectation change with the ruling in hand, rather than a re-derivation. `P4-F150` is
the only row still in that form, because it is the only one not ruled on the code.

---

## `P4-F069`'s premise — built 2026-12-06, and it is a disposition on the PREMISE, not on the finding

`P4-F069` says the two vendored pricing modules rewrite the cart line price in both readers with
**zero test coverage**. The owner's instruction was to build the premise a real pricing test needs,
because CLAUDE.md records the trap in the abstract — *"`ActivatedModule()` answers a dashboard
redirect at HTTP 200"* — and nothing in this repository had measured it on the **storefront slug**
path the cart readers actually use. `tests/Feature/Commerce/PricingModulePremiseTest` is that
measurement. **Its own docblock says plainly that it is not coverage of the arithmetic `P4-F069`
names**, so nobody can read it as closing the finding.

**FIVE LEGS, and three of them are not what CLAUDE.md describes for this path.**

1. **`Module::has()` is TRUE with no activation rows at all**, because it reads the filesystem. A
   test that asks "is the module there" gets yes and learns nothing about reachability.
2. **The row count and the gate's own lookup disagree inside one process.** With both rows inserted,
   `Module::getByStatus(1)` answers **2** while `Module::find('ProductPricing')->isEnabled()`
   answers **false** — `find()` is `Cache::rememberForever`, so the gate reads a value memoised
   before the insert. `Cache::flush()` reconciles them. This is the sibling hazard the instruction
   named, measured in both directions rather than quoted.
3. **A storefront slug route never consults the activation table.** `module_is_active()` has two
   resolution paths: with a `storeSlug`/`slug` route parameter it resolves the **store owner** and
   reads **`plans.modules`**; only with no slug does it fall through to `Auth::check()` and
   `ActivatedModule()`. On the seeded fixture `plans.modules` is **NULL**, so with both rows
   inserted and the cache flushed the cart still answers **HTTP 200 with 110.00** — the
   module-absent arithmetic wearing a success code. **This is the trap CLAUDE.md records arriving
   through a mechanism CLAUDE.md does not mention**, and it is why the case asserts the landed
   figure rather than the status.
4. **Satisfying every leg reaches a class the row does not load.** With the rows in, the cache
   flushed and the plan column populated, the reader answers `Class
   "Workdo\WholesaleProduct\app\Models\WholesaleProduct" not found` — a measured **HTTP 500** in a
   clean process. So the `add_on_managers` row is **reachability** and the provider/autoloader is
   **loading**, independently. **ASSERTED AS AN INVARIANCE, NOT AS `false`, AND THE REASON IS THE
   MOST USEFUL THING THIS SLICE FOUND:** the first version asserted `class_exists(...) === false`,
   **passed alone, and FAILED in a run of the whole `tests/Feature/Commerce` directory** (1 failed,
   3,888 passed) — because the sibling test in leg 5 loads the module by reflection and a Composer
   `ClassLoader` registered that way is **process-global**. A premise harness that is itself
   order-dependent is worse than none, so the case now asserts that the rows, the plan column and a
   flushed cache change **nothing** about whether the class resolves, which holds whichever state
   the process starts in. The 500 is recorded in the docblock rather than asserted, precisely
   because it is reachable only in a process nothing has polluted.

5. **AND THE CLASS DOES LOAD, BY A DIFFERENT MECHANISM, SO `P4-F069` IS WRITABLE TODAY.** This is
   the leg the first version lacked, and its absence is what let an earlier draft of this very entry
   claim *"the module cannot be driven here"* — **which is false.**
   `PackageServiceProvider::loadAddons()` resolves the provider and the class, and
   `tests/Feature/Commerce/Price002WholesaleTierLayerMeasurementTest` **already drives the loaded
   module end to end**, its own migration included, and its helper's docblock already states the
   reachability-versus-loading distinction in those terms. So this premise work's real deliverable
   is a CITATION: the recipe exists next door and should be copied rather than re-derived.

**DISPOSITION, AND IT IS BETTER THAN THE ONE THIS SECTION FIRST CARRIED.** `P4-F069` stays
**CONFIRMED and uncovered**, and the remedy is still a test, because the code is vendored. What
changed is that **nothing structural is in the way**: the five legs are named and asserted in both
directions, and the loading obstacle — the one every reader reaches for first — is already solved in
this same directory. An earlier draft of this entry said the opposite, that the arithmetic could not
be driven here at all; it was refuted by running the directory rather than the file, and the
refutation is kept because a disposition that overstates an obstacle parks a buildable requirement.

**6 cases / 29 assertions.** Built with `SecurityTestCase` for `satisfyUpdaterGate()`, per the
instruction.

---

### P4-F154 — the merchant's configured return window bounded the WEBSITE and not the API the storefront and the app call

**CONFIRMED, FIXED and mutation-proven, 2026-12-06.** Owner Decision 10 (`P04-RET-02`).
`ReturnWindowApiDoorTest` — **11 cases / 57 assertions**.

**The shape is the third instance of this lane's signature class**, after `P4-F151`
(`coupons.sale_items`) and `P4-F153` (`coupon_limit_x_item`): **a setting that is fully
configurable, fully documented, and read by only one of its two readers.** Here the two readers are
two SHOPPER DOORS.

| | the web door | the API door |
|---|---|---|
| route | `POST /{slug}/order-refund-request/{id}` | `POST api/{slug}/product-return` |
| handler | `AccountProfileController::order_refund_request()` | `Api\ApiController::product_return()` |
| what it does | creates an `order_refunds` row (a *request*) | **performs the return**: credits `products.product_stock`, writes `orders.return_price`, reduces `orders.final_price` |
| window consulted | yes, since Decision 10 | **no — zero occurrences on the whole path** |
| who calls it | the storefront website | the storefront **and the shipped app** |

**THE PREMISE WAS TRUE AND THE CONCLUSION DID NOT FOLLOW**, which is the part worth carrying. The
web door's own docblock said

> *"THIS IS THE ONE PLACE IT IS ENFORCED, and the choice is deliberate. This is the shopper's own
> door — the only one that creates an `order_refunds` row from a shopper's request"*

and that sentence is *accurate about refund rows*. The API door creates none; it does something
**larger**, and a reader checking whether a second door needed the gate would have stopped at the
word "ONE". **A false survey is worse than no survey**, so the sentence is corrected in
`AccountProfileController::order_refund_request()` as part of this fix rather than only noted here,
and it now carries the census (below) instead of a claim about it.

**MEASURED BEFORE THE FIX**, a shopper's own Sanctum token, 60 days after delivery, the merchant's
window at the default 14 days: `status: 1`, `products.product_stock` **5 → 7**, `orders.final_price`
**50.00 → 0.00**. No permission failed, nothing was logged, and the shopper's own app showed success.

**THE CENSUS OF THE LINE-LEVEL WRITER, which is what makes "two doors" a fact rather than a guess.**
`Order::product_return()` has exactly **three** callers besides the one fixed here, and all three are
PANEL doors: `OrderController::order_return()` (`order.return`, the admin AJAX door —
`routes/web.php`'s own evidence block records that no shipped theme references it and every caller is
an admin view), `LotteryOrderController::order_return()` (vendored, inside the admin group), and
`Order::order_status_change()`'s `returned` word. **None of them is gated, and that is the decision,
not an omission:** accepting a late return is a merchant's prerogative, and refusing it there would
be a new restriction on the merchant dressed as a customer protection — the web door's reasoning,
carried over verbatim. The exchange path was checked in the same pass: there is **no
shopper-initiated exchange door at all** (`routes/web.php`'s `order-exchange` and
`order-exchange-collection` are admin; the shopper's only exchange route is
`exchange-payment-response`, *answering* a merchant's payment request), so the window — a bound on
the shopper's discretionary period — has nothing to bind there.

**THE THREE DECISIONS TAKEN UNDER LANE AUTONOMY**, each recorded in the handler beside the code:

1. **The window binds the SHOPPER ARM of this door and not the panel arm**, and the arm is read from
   the authenticated principal through the shared `resolveStoreCustomer()` predicate — never from
   request input. `custom.auth` logs exactly one guard per tokenable class, so a merchant's token
   leaves `auth('customers')` null and skips the gate: **the CLAUDE.md trap used in the intended
   direction rather than tripped over.**
2. **An unstated reason is DISCRETIONARY, so the window applies.** *"Every uncertainty favours the
   shopper"* governs evidence about the **order** — no snapshot, no delivery date — and not a claim
   the shopper never made: a statutory exemption attaches to a **stated** reason, and the web door
   requires one. Reading silence as protected would have made the gate a no-op and left the setting
   bypassable by posting to the other door, which is the one outcome that cannot be right.
3. **`return_reason` is the field and the web door's `refund_reason` is honoured as an alias.** Two
   spellings are normally a smell; this one is kept because it is **monotone in the shopper's
   favour** — a reason is protected or it is not, a non-protected reason behaves exactly like none,
   so the alias can only ever turn a refusal into a permission and never the reverse.

**NULL-SAFE AND NON-RETROSPECTIVE BY CONSTRUCTION, asserted in four cases:** `refusalFor()` permits
when the snapshot table does not exist (production until an owner runs the migration), when the
order has no recorded policy (*"no retrospective denial of existing legitimate return rights"*), when
the delivery date is not recorded (*"do not invent a delivery date for historical orders"*), and for
the three statutory reasons. So the gate can only refuse an order whose terms were recorded, whose
delivery is evidenced, and whose reason is discretionary. The transport is unchanged —
`ApiResponser::error()`'s **HTTP 200 with `status: 0`**, never a 401, which the shipped app treats as
a session loss.

**EVERY REFUSAL ASSERTION IS KEYED ON THE SENTENCE, NOT THE STATUS, and that is forced rather than
stylistic:** *five* different refusals on this path answer HTTP 200 with `status: 0` — `Order not
found.`, `You do not have permission to perform this action.`, `The product has not been
delivered...`, `The product has already been returned.`, and now the window's own
`MESSAGE_CLOSED`. A status assertion cannot tell them apart, and `assertRefusedByTheWindow()` says so
in its failure message so the next reader does not have to re-derive it. Every acceptance is keyed on
the three WRITES, read raw because `Order` and `Product` are both `Cachable`.

**MUTATION-PROVEN, AND ONE GUARD WAS DELETED FOR FAILING TO BE.** Three limbs of the fix were
mutated individually: gating every caller instead of the shopper arm reddens exactly the merchant
case; dropping the `refund_reason` alias reddens exactly the alias case; dropping the `is_string()`
that keeps `trim()` off a non-string reddens exactly the posted-array case. **A fourth mutation
survived:** `is_string($reason) ? $reason : null` on the call into the policy changed nothing,
because `ReturnWindowPolicy::isStatutoryProtected()` opens with that same test. That is the
standing rule — *a guard that cannot be mutated is not a guard* — so the duplicate was **deleted**
rather than kept, the service's own guard is the one the test asserts end to end, and the deletion
is recorded where it was, with the measurement.

**One test-health note, pre-existing and not from this change:** at this branch tip
`tests/Feature/Tenancy` carries **4 red** — `app/` raw `DB::` entry points read 405 against an
asserted 404 (`orders` 17 → 18, its **no-`store_id` count unchanged at 2**, attributable to
`df1bde86f`'s `DB::table('orders')->where('store_id', $store)` in the ORD-008 pick list) and
`AnalyticsTenancyCensus::NOT_WATCHED` still exempts `ShippingMethod`, which the censused files no
longer read. Verified pre-existing by stashing this slice and re-running: the identical four fail.
Reported rather than resynced — the figures are the integrator's to set.

---

### P4-F155 — the return window was shown everywhere except the form where the shopper decides

**CONFIRMED, FIXED and mutation-proven, 2026-12-06.** Owner Decision 10 (`P04-RET-02`), the
*"expose the policy consistently through the storefront"* clause.
`ReturnWindowOnTheRefundFormTest` — **8 cases / 49 assertions**.

**MEASURED BEFORE THIS SLICE.** The window was on the shopper's order **list**
(`front_end/pages/order_list_filter.blade.php`), on the merchant's order screen
(`order/view.blade.php`), in `Order::order_detail()`'s payload and in the admin API — and
**nowhere on `front_end/pages/refund_order.blade.php`**, which is the one screen where the shopper
picks a reason, enters quantities, attaches evidence and submits. So the journey was: see the
window on the list, click through, fill the form in with no indication of the policy, submit, and
meet *"The return window for this order closed on …"* as a flash error afterwards.

**AND ON THIS FORM THE LINE IS NOT MERELY EARLIER NOTICE — IT IS THE INSTRUCTION FOR THE FIELD
UNDERNEATH.** The reason select immediately below decides the outcome: a discretionary reason is
refused once the window closes and a statutory one is not. A shopper shown nothing cannot choose;
a shopper shown only *"closed"* concludes they have no rights at all, which is untrue and which
Decision 10 forbids the setting doing. The partial already prints the carve-out sentence beside
every "closed", so including it put the right two sentences above the right field. The include is
placed **above** the reason, deliberately, so it is read before the choice it governs.

**ONE RENDERER, TWO SOURCES — and the second source is not indirection, which the mutation
settled.** The partial now takes an optional `$returnWindow` (`ReturnWindowPolicy::forOrder()`'s
own array) and falls back to asking the policy when handed a model, so the five sentences, the
five-way switch and the legal carve-out stay in **one** file. The refund form passes
`Order::order_detail()`'s own window keys rather than letting the partial re-derive, for two
measured reasons — **the second of which was found by the premise case failing, not by reading**:

1. the payload's `delivery_date` is `Order::getDeliveryDateAttribute()`'s value, and that accessor
   suppresses the column for any status but delivered;
2. **the payload does not carry `delivered_status` at all** — it speaks `order_status` and
   `order_status_text` — so the policy reads a null status before it ever reaches the suppressed
   date.

On a delivered, window-closed, then returned order the model answers `closed` and the payload
answers `not_delivered`. **The mutation then showed how wide the mistake would have been:**
because reason 2 holds for *every* order, swapping the include to `['order' => $order]` reddens
**seven of the eight cases** — the form would have told every shopper, including one whose window
is open and one whose window closed yesterday, that *"the return window starts when this order is
delivered."* Deleting the include outright reddens the same seven. Only the source-level
direction-safety case stays green in both, which is the measurement that says it is a census and
not a control.

**BILINGUAL AND BIDIRECTIONAL, and the Arabic case cost two wrong instruments before it measured
anything** — both recorded in the case, because each looked right:

- `app()->setLocale('ar')` in the test body. `themelanguage` runs on this route and resolves the
  locale **per request**, so anything set beforehand is overwritten: a test that sets the locale
  itself cannot tell a translated view from an untranslated one.
- `?lang=ar`. That parameter is honoured **only on indexable public SEO routes** —
  `PublicLocales::forRequest()` returns null for any other route name, and `order.refund` is not
  one, so the query string was simply ignored.

The case now sets `stores.default_language = 'ar'`, which is an Arabic merchant's real storefront
and the last durable rung of `ThemeLanguage`'s ladder. All six sentences were already in **both**
catalogues, so this slice adds no string and the fix is bilingual by construction. A third
instrument lesson came with it: the liveness marker had to stop being the English label
`Order Refund Reason`, because the Arabic case then failed on its **premise** rather than its
subject — **a locale-dependent liveness control stops working in exactly the case that needs it
most** — so it is the form's `id` attribute, which reads the same in both languages.

**DIRECTION AND DARK MODE ARE ASSERTED AS PROPERTIES, NOT AS SCREENSHOTS.** Direction: a
comment-stripped census over the partial's own source refuses `ml-`, `mr-`, `pl-`, `pr-`,
`text-left`, `text-right`, `float-left`, `float-right`, with a positive control so a partial
emptied of classes could not pass. Dark mode: every state is carried by a **full sentence** and the
state is also marked as `data-return-window="…"`, so the line is readable with no stylesheet at all
and no meaning rests on a colour — the shape Claude B's 1.00:1 white-on-white finding is an
instance of.

**THE MERCHANT HALF, SAME DAY, SAME ROW.** `resources/views/order/refund_details.blade.php` — the
screen the merchant approves or declines on — printed the shopper's REASON and nothing about the
policy, while `OrderRefundController::show()` had already called `Order::order_detail()` and so held
the five window keys all along. So the merchant could not see whether the request arrived inside the
window **they themselves configured**, nor whether the stated reason is one the setting cannot
bound. `ReturnWindowOnTheRefundDecisionScreenTest` — **7 cases / 41 assertions**.

**A DIFFERENT STATEMENT, NOT A SECOND COPY OF THE SHOPPER'S.** Two reasons and the second is the
real one: the storefront partial is Tailwind and this is the Bootstrap 5 WorkDo admin, and the
merchant is reading *"was this request within the window, and does the window even apply to the
reason given"* — two facts for a decision — rather than *"when may I return this"*. So it is not the
five-way switch `order/view.blade.php` carries, and `not_delivered` / `policy_not_recorded` print
nothing there on purpose.

**THE SCREEN JUDGES EXACTLY WHAT THE DOORS JUDGE, AND AN EARLIER DRAFT OF MY OWN DID NOT.** The
first version read `custom_refund_reason` when the select said `Other` — and both shopper doors pass
the STORED SELECT VALUE to `ReturnWindowPolicy::refusalFor()`, so that draft would have told a
merchant a request was statutorily protected **where the server had refused it**: the screen looser
than the door, which is worse than no line at all. Corrected to `refund_reason` alone, with the
reason recorded at the site. **The mutation fails in both directions**, which is why that case is
worth having: judging the free text instead reddens the free-text case (too loose) *and* the genuine
statutory case (the `x` in the free-text box shadows a real protected reason). Removing the block
reddens five of seven; forcing the statutory flag true reddens two.

**ONE NEW STRING, IN BOTH CATALOGUES, WITH A REAL ARABIC TRANSLATION** — and a case asserts both
halves plus that the Arabic value is not the English sentence and carries Arabic script, because an
untranslated value in `ar.json` is a visible defect rather than a missing nicety. It appends at the
end of each file, which is this project's convention (neither catalogue is sorted), and it does not
move `EnglishValueInventoryRatchetTest`'s two figures because its English value equals its key.

**TWO INSTRUMENT LESSONS FROM THE MERCHANT SIDE, both diagnosed rather than guessed.** (a) The
screen answered **302 to `http://localhost` with the flash `Something Went wrong.`** — `show()`
catches every throwable, so an incomplete fixture reads as an absent sentence in both directions
rather than as an error; the cause was the `products` row the refund line names not existing, and
the premise is now asserted on a MARKER (`data-merchant-return-window`) rather than a label, since
every label on that screen is translated. (b) `order_refunds.refund_status` is NOT NULL, and a raw
insert without it fails inside a case about wording.

**AND ONE PRE-EXISTING GATE FIRED CORRECTLY, MID-EDIT, WHICH IS WORTH RECORDING AS A SUCCESS RATHER
THAN A FLAKE.** `Unit\Ui\RefundActionBarHierarchyTest::test_the_view_introduces_no_untranslated_string`
went red during the long gate run: the new sentence was in the view before it was in the catalogues,
and that test scans exactly that view for exactly that. It is green on the settled tree (24 passed /
181 assertions). The run itself was also the hazard CLAUDE.md records — PHPUnit reads source lazily,
so a suite spanning an edit measures a mixture of trees; the single failure was re-verified
individually before anything was concluded from it.

**AND THE SHOPPER'S OWN ORDER PAGE WAS THE THIRD SCREEN WITH THE SAME HOLE.**
`front_end/sections/order_view.blade.php` — the page a shopper opens to ask *"can I still send this
back?"* — included the INV-008 parcels partial and not the window one. Fixed with the same include
and the same three payload keys, placed directly after the parcels (both answer what happens next to
this order) and before the totals (which answer what it cost). So the shopper's journey now states
the policy at the list, at the order, and on the form, and the merchant's at the decision.
`ReturnWindowOnTheRefundFormTest` covers both shopper screens from one fixture — **11 cases / 58
assertions** — because a third file would have been a third copy of the same order, shopper and
policy setup.

**MUTATION, ON THIS SITE TOO, BECAUSE A SECOND INCLUDE IS A SECOND CHANCE TO PASS `$order`:**
removing the include reddens exactly the three order-page cases, and swapping it to
`['order' => $order]` reddens the same three — including the OPEN-window one, which is the second
confirmation that the payload derivation is wrong on *every* state rather than only on a returned
order.

**ONE MORE FIXTURE LESSON, AND IT COST A WRONG FIRST DIAGNOSIS.** The new order-page cases first
answered **HTTP 500**, which looks exactly like a broken include. It was not: `customerorder()`
opens with `Crypt::decrypt()`, so a plain order id raises `DecryptException: The payload is
invalid.` — surfaced only with `withoutExceptionHandling()`, and proved not to be the include by
stashing the view change and re-running (still 500). **A 500 from a route's own id decoding is
indistinguishable from a 500 in the markup you just added, and the cheap discriminator is to stash
the change rather than read it.** (The encryption there is an ENCODING, not a control — CLAUDE.md
records that `APP_KEY` is in git history and unrotated — so the test spells it that way to match the
route and says so.)

**Compiled-view lint, per CLAUDE.md's Blade-compiler rule:** every compiled template the suite
produced passes `php -l`, and all four edited Blades were checked for the three comment traps (a
raw-PHP directive NAME inside a `{{-- --}}` comment, a nested delimiter, an unbalanced open) —
0 risks, 25 comments, balanced.

### P4-F156 — two built, tenant-safe, tested shopper screens with no entrance anywhere in the product

**Status: FIXED (`P04-RET-03`).** Found while closing `P4-F155`; reported in that slice's commit
message and deliberately not fixed there, because an account-sidebar entry and a page route are a
navigation surface rather than an include.

**THE MEASUREMENT.** The route names `order.return.list` — the shopper's own returns and exchanges
list — and `reward.list` — their reward-point history — were referenced by **nothing**: zero
occurrences across `resources/`, `themes/`, `public/` and `app/`. Neither had a page route. Both
answer `response()->json(['html' => ...])`, so neither is a document a shopper can open. And
`front_end/common/account-tab.blade.php` offered Orders, Address, Wishlist, My Account, Support
Ticket, Communication preferences and Logout — no Returns and no Rewards.

Both handlers were already *correct*: `AccountProfileController::order_return_list()` carries the
`P1-ORD-07` customer predicate (the recorded defect where this store-scoped list had no customer
predicate at all, so one shopper read every other shopper's refund reasons), the `J41`/`RET-003`
exchange reads and the `J330` settlement reads. Two security fixes and three feature slices had been
spent on a screen a shopper could reach only by typing a URL that did not exist. That is the
directive's own definition of an unfinished feature: *a controller, an endpoint, a table or a
backend alone is not a finished feature.*

**AND THE PAGE ROUTE ALONE WOULD HAVE SHIPPED A REACHABLE SCREEN THAT STILL DID NOT WORK.** Both
fragments were written for the merchant-admin parent, not the storefront. Five separate defects,
every one invisible to a status assertion:

| | what | measured |
|---|---|---|
| 1 | the pagination controls called `get_order(url)` / `get_reward(url)` | **neither function is defined anywhere in the repository** — those two files hold the only occurrences of either name; a click raised a ReferenceError |
| 2 | the previous-page URL was computed under `currentPage() < 1` | never true, so Back was the empty string on every page — **supplying the missing function would not have fixed it** |
| 3 | `order-history-tbl`, `right-result-tbl`, `form-container`, `d-flex`, `btn-primary`, `me-2`, `continue-btn` … | all defined in `public/css/custom.css` / `rtl-custom.css`, which only `layouts/app.blade.php` and `layouts/guest.blade.php` — the **admin** layouts — load; no storefront layout loads either, so the table and both buttons were styled by nothing |
| 4 | the row's only control was `<i class="ti ti-eye text-white">` in a button with no text | `ti` is the Tabler font, which the admin loads and no theme does: a shopper saw a **blank button** and a screen reader announced `button` |
| 5 | `text-right` on the summary line | this one **did** apply — it is a real Tailwind utility and the storefront loads the runtime JIT build, which picks up classes on nodes inserted after load — on the wrong side of every Arabic page |

**THE PARENT WAS DELETED RATHER THAN BUILT.** The instruction was to say so if a fragment assumed a
parent that does not exist, rather than building one around it. So the undefined-function contract
is **gone**: both fragments now paginate with anchors inside `.pagination`, which is what
`front_end/pages/order_list_filter.blade.php` — the one account fragment that was already reachable
— does, and which its host intercepts with `$(document).on('click', '.pagination a')`. An anchor
needs no host function to exist, is focusable and activable by keyboard with no `tabindex`, and
shows where it goes. The presentation follows `front_end/pages/account.blade.php`'s table, whose
utilities are in the fixed set `public/css/storefront-appearance.css` already re-points to tokens
under `[data-ss-theme="dark"]` — so dark mode is **inherited**, and that file, whose own header
records that no rule in it touches light mode, needed nothing added.

`order_list_filter.blade.php` is deliberately **not** converted to the shared partial: it is a
reachable, tested surface, and refactoring live code inside a slice whose purpose is to make two
other screens reachable is the wrong risk. The duplication is one pattern in two places, not a
duplicated figure.

**THE SIDEBAR ENTRIES ARE NOT BEHIND A THEME SETTING**, and that is the decision rather than an
omission — the same one `MKT-009(d)` recorded for Communication preferences. Every sibling item is
gated on an `account_tab_<x>_status` flag with its label in `account_tab_<x>_title`; a new flag is
**absent from every store created before this change**, so it reads as off and the entry would still
be unreachable for all of them — the defect re-created by the mechanism meant to fix it. Signed-in
only, because both pages sit behind `EnsureCustomerAuthenticated`.

**`{storeSlug}` IS REQUIRED ON BOTH ROUTES**, unlike nearly every sibling in `routes/customer.php`.
With an optional slug the bare `/returns` is a valid URL *and* the one `route('returns')` builds with
no argument, and for that shape `EnsureCustomerAuthenticated` has no slug to build the **store's**
customer login from and falls back to `route('customer.login')`, i.e. `/login`, which
`routes/auth.php` claims first and which is the **merchant** login. That is the correction the D8-3
review made to `marketing.preferences.show` after the fact; here it is applied up front. The
assertion is keyed on the route's declared URI, because no driven request can reach the defect —
every case builds the URL *with* a slug.

**EVIDENCE.** `tests/Feature/Commerce/ShopperReturnsNavigationTest` — **14 cases / 76 assertions**.
The sidebar is rendered directly (one copy of the partial, no theme overrides it) from a fixture
store that predates the feature, so every negative case has a control. The page cases then **follow
the href**, so "reachable" rests on the real chain. The page assertions are keyed on the **fragment
route URL** rather than the status, because a page that renders a heading and names no fragment is a
200 with an empty panel — the exact shape CLAUDE.md records a status assertion photographing as
success.

**Both source censuses are comment-stripped**, via `Tests\Support\StripsSourceComments`: this
finding's own subject is a pair of function names, and the ported fragments' docblocks *name* them
while recording that they are gone. A census over raw source would have been satisfied by the prose
about its own subject, in both directions — CLAUDE.md's census-reads-comments trap, which this
register now records being met for the ninth time.

**MUTATION — seven, all caught, baseline restored and re-measured at 14 passed:**

| mutation | result |
|---|---|
| the two sidebar entries removed | **3 red** |
| the entries offered to a signed-out visitor | **1 red** (the guard case; the order-link control holds) |
| the returns page stops naming the fragment route | **1 red** |
| the broken pagination restored (`get_order` + `currentPage() < 1`) | **3 red** |
| the admin icon button restored with no label | **3 red** — the row-action case on the missing label, and the direction census on `me-2` |
| `{storeSlug?}` on the returns route | **1 red** |
| a hardcoded side back in the pagination partial | **1 red** |

**The shared output-escaping census moved and was updated in both places it is quoted**, per its own
convention: `UnescapedOutputCensusTest`'s Blade-file figure **1,414 → 1,417** (three new views) with
a dated note, and the same figure in `docs/security/J43-OUTPUT-ESCAPING-CENSUS.md`. `scannableFiles`
standing still at **503** is the census's own confirmation that none of the three carries a raw
print, which was deliberate: every interpolated value in them is a route URL, a translated label or
a paginator integer. Per that file's `ORD-008` note, none of the three docblocks spells the
unescaped directive out in prose either — the pre-filter reads **raw** source, so a sentence saying
"no raw print here" is counted as one.

**Suites run:** `tests/Unit/Seo` + `Unit/Ui` + `Unit/Localisation` **2,479 passed**;
`tests/Unit/Security` + `Unit/Tenancy` + `Unit/Governance` **621 passed, 1 skipped** (the accepted
one); `tests/Unit/Routing` + `Unit/Seo` **73 passed**; and the eight Feature files that drive the two
fragments, the sidebar and the SEO classification — `StorefrontOrderRefundOwnershipTest`,
`ShopperSeesTheirExchangeTest`, `J330ExchangeCollectionDoorTest`, `CustomerAccountBoundaryTest`,
`UnauthenticatedRouteBoundaryTest`, `CommunicationPreferencesAreReachableTest`,
`StorefrontSeoIndexingTest` and the new file — **199 passed, 1 skipped**, plus
`CustomerJourneyTest` and `JourneyCrossTenantSweepTest` **15 passed**. Every compiled template
passes `php -l`.

**BOTH NEW ROUTE NAMES ARE CLASSIFIED IN `StorefrontSeo::WITHHELD_ROUTES`**, which is not optional:
the default for an unlisted storefront route is `noindex` and `StorefrontSeoRouteCensusTest` turns a
blocking Unit gate red until a new one is ruled on either way. Withheld for the same reason as
`order` and `my-account.index` — per-visitor state behind the customer session, so a crawler gets a
login redirect and indexing the URL would publish nothing but that.

### P4-F157 — three rails parse the provider's own capture reference and then throw it away

**Status: FIXED (`P04-PAY-01`).** Lane D measured this defect class LIVE on the SaaS side of the
house: `SspayController` and `ToyyibpayController` never set `plan_orders.txn_id`, which is
`NOT NULL`, and with `'strict' => false` MySQL stored `''` and said nothing — so the provider's
reference for a real plan payment was lost on every one of those payments and no test could see it.
This row is the same defect on the storefront side, where the money is a shopper's.

**THE MEASUREMENT, AND HOW THE SAFE SET WAS BUILT.** The temptation is a list of field names a
reader thinks a gateway sends. That is the dangerous-spellings shape CLAUDE.md warns about — always
short by the one nobody thought of — so the safe set was enumerated instead: each candidate
handler's own `$request` / `$response` reads, extracted with `token_get_all()` and with comments
dropped **before** the brace walk. (A first pass with a Python brace walker returned 28-line bodies
for several controllers, because comments contain braces: a false measurement that would have made
these handlers look like thin wrappers.) Of the eight guarded `claimGatewayReturn()` labels plus the
extra storefront return handlers, **three already persist** the reference, **three were parsing it
and dropping it**, and the rest parse none here:

| rail | the reference | disposition |
|---|---|---|
| khalti | `payload.token` | **already persisted** — `gatewayTransactionIdentity()` |
| cinetpay | `cpm_trans_id` | **already persisted** — same |
| storefront-return (tap / benefit) | `tap_id` | **already persisted** — same (`GAP-285`) |
| **authorizenet** | `$tresponse->getTransId()` | **NOW PERSISTED** — was parsed into the free text of a verification MESSAGE and nowhere else |
| **powertranz** | `$request->SpiToken` | **NOW PERSISTED** — was POSTed to the provider, then dropped at the redirect |
| **senangpay** | `$request->transaction_id` | **NOW PERSISTED** — the PLAN branch of the same method stores it as `plan_orders.txn_id`; the storefront branch dropped it |
| paymera | — | not persisted: the field NAMES are config-driven and the repository records them as not knowable from here |
| phonepe | — | not persisted: the handler reads only `success` and `state` |
| paynow | — | not persisted: `paynowgetstatus()` answers a boolean |
| payu, easebuzz | `txnid` | not persisted: platform-minted, not the provider's. `mihpayid` / `easepayid` appear nowhere in this repository |
| skrill | `transaction_id` | not persisted: it is **this platform's** `md5(uniqid(...))`, not Skrill's |
| iyzipay | `['id']` | not persisted: that `id` is the BUYER, not the payment |
| nmi, dpo, paiementpro | — | not persisted: none parsed. paiementpro branches only on `responsecode` |
| paypal, yookassa | `$response['id']` / `$payment['id']` | **deliberately not persisted** — see below |

**PAYPAL AND YOOKASSA ARE A DESIGN REFUSAL, NOT AN OMISSION.** Both parse a provider id, but at
**initiation**, before the shopper has approved anything. `GatewayReference::unreconciled()` is the
operator's review queue for *"a capture with no order"* — so a row written there would put every
abandoned checkout into the one place an operator looks for real money that went missing. Recording
them needs a different column, which is a schema decision and not this slice.

**TWO MECHANISMS, BECAUSE THE THREE RAILS FAIL IN TWO DIFFERENT SHAPES.**

`authorizenet` is not a return at all: `AuthorizeNetPaymnetController::getOrderPaymentStatus()`
BUILDS the authCaptureTransaction and sends it, so the gateway's id arrives roughly a thousand lines
BELOW the `claimGatewayReturn()` at the top of the handler. It needs
`GuardsGatewayReturn::recordProviderCaptureReference()`, a same-request recorder placed beside
`recordVerification()` — and the POSITION is the control, not a style choice: that handler's own
comment traces six reachable returns between the capture and that point, every one an ordinary HTTP
200 that SAVES the session, so a record planted above them can be consumed by a different checkout.

`powertranz` and `senangpay` parse theirs in a DIFFERENT request from the one that writes the order.
`App\Support\Commerce\ProviderCaptureReference` carries the value in the checkout state the next
request already reads, and `durableGatewayIdentities()` turns it into a claim. The state and not a
row, for the `unreconciled()` reason above; `PendingGatewayClaim` cannot serve it because it is
request-scoped by construction, deliberately, so a worker cannot leak one unit of work into the next.

**IT RECORDS; IT NEVER REFUSES.** Every other use of `GatewayReference` in that trait is a gate. A
gate in the recorder would be wrong in the one direction that costs real money — it runs after an
approved capture, so refusing would leave the shopper's money taken and no order written, strictly
worse than the duplicate it would prevent, and that duplicate is already refused by the claim at the
top of the same handler. A replay is logged and the handler carries on.

**A SIDE EFFECT WORTH NAMING: A NONCE-LESS RETURN IS NOW CLAIMABLE.** With no `checkout_nonce` in
the state and a gateway that sends no reference on its return, `gatewayReturnClaimKeys()` answered
`[]` — the logged *"falling back to the session control alone"* branch, which proceeds. A replay of
such a return met **nothing** in either layer. The carried reference is an identity, so the second
arrival is refused; and it is store-scoped, so a future gateway whose reference is a per-merchant
sequence cannot let one tenant's payment deny another's.

**ONE GUARD DELETED RATHER THAN KEPT.** The recorder's first cut opened with
`if (! is_numeric($storeId) || (int) $storeId <= 0) { return; }` — `GatewayReference::usable()`'s
predicate character for character. The mutation that deleted it **SURVIVED**, correctly, because the
service refuses the same input one call later. That is the standing rule arriving in practice: two
guards that make each other untestable are not twice as safe. The copy is gone, and the duplicate
was worse than redundant rather than merely redundant — it returned **silently**, where `claimState()`
logs the case at `warning` and names it a caller fault. The regression case is now keyed on that
message.

**AND A CENSUS HAD TO BE STRENGTHENED, IN THE DIRECTION THAT MATTERS.**
`GatewayReplayGuardCensusTest::test_premise_both_claims_key_on_the_same_two_sources` discovers each
claim helper's input sources by scanning for `self::` constants and `$this->…($request` calls. The
carried reference is neither: it is a STATIC call on another class taking the stored state. Both
helpers read it, so the comparison still matched — but it matched because the scan could not SEE it
on either side, which is exactly the green-while-diverged failure that case was rebuilt to catch.
A third branch was added and the floor raised from 2 to 3.

`PendingPaymentGatewayCensusTest` was **broken** by this slice before it was fixed: it read raw
`file_get_contents`, and the new support class's docblock explains why it does NOT create a checkout
state — mentioning `storedCheckoutState()` in that sentence, which the census counts. The tenth
recorded instance of the census-reads-comments trap. Both needles now run over comment-stripped
source, which also closes the dangerous direction: a handler that does NOT settle a pending balance
could previously have been classified as a SETTLER by a comment mentioning
`PartialPayments::ManagePartialPayment()` — the khalti defect passing the census that exists to find
it. Measured population change: writers **10 → 8** (`PaymentService`, which mentions the needle only
in prose, and the new class) and settlers **10 → 8** (the two `Concerns` traits, both already
declared MECHANISM) — a tightening; the premise floor of 6 still holds, and the unclassified set is
still empty.

**EVIDENCE.** `tests/Feature/Commerce/ProviderCaptureReferencePersistedTest` — **31 cases /
88 assertions**. **MUTATION — ten, all caught:**

| mutation | result |
|---|---|
| powertranz drops the carry again | **1 red** |
| senangpay drops the carry again | **1 red** |
| authorizenet keeps the id in prose only | **1 red** |
| the carried reference is no longer a durable identity | **2 red** |
| the carried reference is dropped from the CACHE claim only | **1 red** (the divergence census) |
| the recorder REPLACES the claim instead of adding to it | **1 red** |
| the recorder refuses a replay instead of recording and carrying on | **1 red** |
| the `F9` length bound is dropped from the recorder | **1 red** |
| the recorder names a hard-coded tenant instead of the state's | **1 red** |
| the recorder reports the no-store refusal silently again | **1 red** |

**NO OUTBOUND CALL WAS MADE, AND THAT IS A PROPERTY OF THE CONTAINER RATHER THAN OF THIS SLICE.**
This container HAS egress — `https_proxy` is set — and a lane acting on a document that claimed
otherwise sent a fabricated bearer token to a live payment provider. So the powertranz case uses
`Http::fake()`, which answers inside the HTTP client, with `Http::assertSentCount(1)` so a case that
stopped exercising the POST cannot pass quietly; the senangpay branch under test makes no call at
all; and the authorizenet site is asserted over **comment-stripped source**, positionally (inside
`getOrderPaymentStatus()` and ABOVE `recordVerification()`), because driving it means that gateway's
SDK with credentials. What is unproven is the reachability of that one line, which is stated here
rather than implied — the recorder it calls is driven behaviourally by six cases.

**Suites run:** `tests/Unit/Security` **450 passed, 1 skipped** (the accepted one),
`tests/Unit/Tenancy` **26 passed**, `tests/Unit/Governance` **145 passed**; and sixteen Feature and
Unit files covering the replay guards, the reference service, the plan rails and the classification
inventories — `GatewayReplayGuardCensusTest`, `GatewayReturnDurableClaimTest`,
`GatewayReferenceClaimOutcomeTest`, `GatewayReferenceIdempotencyTest`,
`GatewayReturnTrustBoundaryTest`, `BenefitChargeClaimTest`, `PayuReturnTakesItsReplayClaimTest`,
`PaymeraPostCommitClaimTest`, `PaymeraCallbackIdempotencyTest`, `PendingPaymentGatewayCensusTest`,
`GatewayClassificationInventoryTest`, `CrossRailCheckoutAdoptionTest`,
`UnverifiedGatewayStaysPendingTest`, `UnreconciledCaptureReviewTest`,
`GatewayIdentityNormalisationTest` and `PlanReturnReplayCensusTest` — **all green**.

**REPORTED, NOT FIXED (out of this slice).** `PowertranzPaymentController::storeGetPowertranzStatus()`
reads its merchant credentials — mode, merchant id, processing password, production URL — keyed on
the **caller-supplied** `$request->store_id`. That is CLAUDE.md's named hazard: a predicate built
from caller-supplied input is not a tenant check, it only compares the caller's own two values. The
carry added here takes its store from the stored checkout state and is unaffected, which is why this
is a separate row's work rather than a widening of this one. Also unchanged, and stated rather than
left to be found: the senangpay **storefront** branch verifies no return hash, where the plan branch
above it aborts 403 on a mismatch. Adding that check would change which payments are accepted, which
is a decision and not a persistence fix. **Both of those are now fixed under `P4-F158`** — the
coordinator took the senangpay decision and authorised both; this paragraph is the record of what
was reported and deferred, and is superseded by that row rather than wrong.

### P4-F158 — two payment returns that took the caller's word for something only the server can know

**Status: FIXED (`P04-PAY-02`, `P04-PAY-03`).** Both were reported, not fixed, at the end of
`P4-F157`; the coordinator authorised both, and took the one decision that was not mine to take.

#### `P04-PAY-02` — the caller chose whose merchant account the status call was made against

`PowertranzPaymentController::storeGetPowertranzStatus()` read all four of `powertranz_mode`,
`powertranz_pay_merchant_id`, `powertranz_pay_processing_password` and
`powertranz_pay_production_url` keyed on **`$request->store_id`** — a query parameter. CLAUDE.md
names the shape — *a tenant predicate built from caller-supplied input is not a tenant check, it
only compares the caller's own two values* — and records four separate defects from it. **Here it is
worse than a tenancy leak:** two of those four reads are credentials, so the caller selected which
merchant's gateway account this server authenticates as. The slug said store A; the merchant id and
processing password could be store B's.

**THE STORE NOW COMES FROM THE ROUTE**, which is this project's documented storefront rule — *a
storefront handler takes its store from the route (`getStore($slug)`)* — and the identifier every
other line of the flow already uses (`route('checkout', $slug)`,
`route('store.payment.status', $slug)`). The query parameter is read nowhere in the handler any
more, asserted over comment-stripped source because a fix that merely outranked it would pass every
behavioural case and fail the one shape nobody writes a case for.

**NOT THE STORED CHECKOUT STATE, AND THE REASON IS MEASURED RATHER THAN PREFERRED — this is the one
place I did not do what the instruction said, and the instruction allowed for it.** The brief was to
derive the store from the stored checkout state as the `P04-PAY-01` carry does, and refuse if there
is none. That would refuse real payments. This URL is the `MerchantResponseUrl` handed to Powertranz
by `storePayWithPowertranz()`, so the request arriving here is a **cross-site POST from the 3-D
Secure challenge** — which is exactly why `bootstrap/app.php` exempts `store-get-Powertranz-status*`
from CSRF. A cross-site POST carries no `SameSite=Lax` session cookie, so **an absent checkout state
is the normal case here**, while the top-level GET redirect that follows does carry it (which is why
the writer downstream can still read it). The state is therefore used for the one thing it can
prove: **absence is accepted and only a provable mismatch is refused** — the same posture the
foreign-basket guard takes. `test_a_return_with_no_session_state_is_not_refused` is the case that
pins it, and the mutation that demands a state reddens **five**.

Three refusals, each with its own sentence, because **all three answer HTTP 302 — as does success,
and as does the route's own middleware stack**: the slug names no store; the stored checkout belongs
to another store; this store has no usable Powertranz endpoint. The third also fixes a latent
defect — `$url` was simply left **undefined** when the mode was unset, or `production` with no
production URL, so the call went out malformed and failed inside the `catch` as a generic *"Oops
something went wrong"*.

#### `P04-PAY-03` — the storefront senangpay return was not authenticated

`SenangPayController::paymentCallback()`'s storefront branch gated on `$request->status_id == 1`
**alone**, which the caller supplies. The **plan** branch directly above it has verified SenangPay's
return hash and `abort(403)`-ed on a mismatch since that guard landed. So anyone who could start a
storefront checkout — populating `senangPaySession` — could abandon the payment and POST the
callback with `status_id=1` to reach `store.payment.status`, which writes the order. An
unauthenticated payment return means anyone who can POST can have an order written for a payment
nobody made.

**THE SAME SCHEME, EXTRACTED RATHER THAN REIMPLEMENTED.** `returnHashVerified()` is the plan
branch's own computation, now called by both branches; a second verifier could drift from the first
and nobody could say which was right. Asserted structurally: `checkIfReturnHashCorrect` is called
from **exactly one** place in the controller and `$this->returnHashVerified(` from **two**.

**THE SETTINGS OWNER IS `null` ON THE STOREFRONT BRANCH, AND THAT IS THE LOAD-BEARING DETAIL.**
Getting it wrong does not weaken the check — it refuses **every** legitimate payment. Measured:
`PaymentService::processSenagePay()` calls `setSendPaymentDetails($request, $name, $orderID, $price)`
with **no `$user_id`**, so the storefront rail SIGNS with `payment_setting(null)`. That method
branches on `\Auth::check()`, which would have been a live hazard — a shopper who also holds a
merchant panel login makes it true — except that **both arms resolve `senang_pay_secret_key` from
`getSuperAdminAllSetting()`**, the same key from the same function. So the verifying secret is the
signing secret whether or not the returning browser holds a `web` session, and
`test_premise_the_senangpay_secret_does_not_depend_on_a_web_session` asserts it in both directions
rather than trusting the reading. (A side observation, not fixed here: the storefront senangpay rail
signs with the **platform operator's** merchant id, not the store's. That is existing behaviour and
a separate question.)

**`abort(403)` is the plan branch's shape, copied on purpose. Not a 401:** the shipped Flutter app
force-logs-out on any 401 and the owner's standing decision makes a new one a user-visible
regression. Same status, same message key.

#### WHAT NOW GETS REFUSED THAT PREVIOUSLY DID NOT — stated plainly, because this changes which payments are accepted

1. A storefront SenangPay return whose `hash` is absent, or does not match
   `md5(secret . '?status_id=…&order_id=…&transaction_id=…&message=…&hash=[HASH]')`, is refused with
   **403** and writes no order. Previously `status_id=1` was sufficient.
2. **The caveat, in full, because it is the risk and not a footnote:** that formula has never been
   confirmed against a real SenangPay payment. `Senangpay::generateReturnHash()` appends a literal
   `&hash=[HASH]` to the signed string, which is unusual; the provider's own docblock records this
   and is why it is disabled by default pending one sandbox confirmation. **If the formula is wrong,
   legitimate storefront returns will now be refused** — exactly as legitimate plan returns already
   would be, since the plan branch has enforced the same formula with the same constant since that
   guard landed. The change makes the two rails agree; it does not resolve the constant. Confirming
   it needs one sandbox payment, which no test here can perform.
3. A Powertranz status return whose slug names no store is refused instead of running the settings
   reads with the caller's `store_id`.
4. A Powertranz status return whose stored checkout state names a **different** store is refused.
   An absent state is **not**, by the SameSite measurement above.
5. A Powertranz status return for a store with no usable endpoint is refused with a message naming
   that, where it previously made a malformed call and surfaced a generic error.

**EVIDENCE.** `tests/Feature/Commerce/GatewayReturnStoreAuthorityTest` — **15 cases / 42
assertions**. Every cross-store case is a **pair with opposite outcomes**, never two successes: each
store is configured with its own `*.example.test` endpoint and each case asserts the other store's
host was **not** called, so a handler reading the wrong store fails rather than succeeding twice.
**MUTATION — nine, all caught:**

| mutation | result |
|---|---|
| the four credential reads go back to `$request->store_id` | **2 red** |
| the production URL alone is read for the posted store | **3 red** |
| the unknown-slug refusal removed | **1 red** |
| the provable-mismatch refusal removed | **1 red** |
| an ABSENT state is refused too (the SameSite regression) | **5 red** |
| the missing-endpoint refusal removed | **2 red** |
| the senangpay storefront hash check removed | **3 red** |
| the shared verifier always answers true | **3 red** |
| the storefront branch verifies against the wrong secret owner | **1 red** |

The first mutation is worth recording for a reason beyond its colour: reverting the **mode** read
alone was invisible to the first draft of this file, because both stores in the cross-store pair are
in `production` and the mode therefore did not discriminate. A case with the two stores in
**different modes** was added for it, and its negative assertion names the provider's shared staging
host as the thing that must not be reached. A pair is only a pair on the axis it varies.

**NO OUTBOUND CALL WAS MADE.** Every refusal case is driven by an input refused **above** the `try`
that holds the call, with `Http::assertNothingSent()`; the three cases that reach the call run under
`Http::fake()`, which answers inside the client. No provider host appears anywhere in the test except
in one `assertNotSent`.

**Suites run:** `tests/Unit/Security`, `tests/Unit/Tenancy`, `tests/Unit/Governance`,
`tests/Unit/Localisation`, `tests/Unit/Payments`, and the fourteen Feature files covering the plan
rails, the payment censuses, the replay guards and the classification inventories.

**THE PROOF THAT THIS CHANGES WHICH PAYMENTS ARE ACCEPTED ARRIVED AS A RED TEST, WHICH IS WHERE IT
SHOULD ARRIVE.** `ProviderCaptureReferencePersistedTest`'s accepted senangpay case — written one
slice earlier, when `status_id=1` was the whole gate — **went red** the moment the hash check
landed, with an `HttpException`. It was not a flaw in that case; it was the new refusal doing its
job on an unsigned return. It now signs, through
`Tests\Support\Commerce\SignsSenangpayReturns`: one home for the settings fixture and **one call to
the production formula** via `Senangpay::generateReturnHash()`, because a test that spelled the
formula out would assert the constant it was copied from and pass while the product refused every
real return — and two copies would be a second thing to keep in step.

**AND A GOVERNANCE RATCHET CAUGHT A CITATION THAT WAS NEVER RIGHT — TWICE, THE SECOND TIME IN THIS
PARAGRAPH.** Three of this slice's new citations named `PaymentService` with the gateway's name
spelled as the provider spells it, `processSenangpay`. The method does not exist: the real one is
`PaymentService::processSenagePay()`, a typo in the product, faithfully not reproduced.
`Unit/Governance/CitedMethodsExistTest` reddened and named the file and the class; a reader greping
for the cited method would have found nothing and been unable to tell whether it had moved, been
renamed, or never existed — which that test's own docblock calls *"a line number that never pointed
anywhere, dressed as a fact"*. Corrected in the controller comment, in this register and in the
test. **Then this very paragraph reddened it again**, because the first draft wrote the wrong name
in the `Class::method()` shape in order to explain the correction, and a census cannot tell a
citation from a sentence about one. Written out of that shape here, which is the remedy that test's
docblock prescribes and which eight other sites in the corpus already use — the
census-reads-its-own-subject trap arriving in the paragraph recording it, for the eleventh time in
this project.
