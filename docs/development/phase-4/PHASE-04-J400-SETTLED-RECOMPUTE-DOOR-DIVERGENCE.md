# `J400` — the settled recompute writes a fully refunded order's total **UP**, and the two return doors disagree about the figure by 500.00

**Opened 2026-12-02 by the fourth independent financial review's remediation lane, under the
owner's `J1`, `J39` and `J39-c` rulings.** It is an **extension of `GAP-1106`**, which is open and
already reserved to the owner; what is new is the DOOR DIVERGENCE and the `product_price` half, and
the measurement that one of the two doors already produces the figure `J39-c`'s own comment states
as intended.

**No code change is proposed here and none was made.** `orders.final_price` is a recorded revenue
figure; `GAP-1106`'s own disposition is that *"changing what a settled refund writes there changes
recorded revenue on a live population, which is reserved to the owner in this project even as a
correction."* This lane agrees with that reading and did not take it. What it did take is the
missing assertion, so the present behaviour is pinned on **both** doors and the decision cannot be
made by a quiet edit in either direction
(`RefundReconstructionConsistencyTest::test_the_line_return_door_records_the_full_charge_as_the_settled_total`).

> **AUTHORITATIVE PLACEMENT.** Per the standing instruction for this lane, no `### J<n>` heading was
> added to `docs/development/OWNER-DECISION-PACKAGE.md`: that file's declared/open counters are
> ratcheted against its own quoted figures, and two lanes editing one counter is the collision the
> instruction exists to prevent. The integrator should move this section into the package and
> re-derive those figures once.

---

### What the recompute does

`OrderRefundController::RefundAmonut()`'s settled branch — the `$targetStatus === STATE_REFUNDED`
arm — sums **every** line of `orders.product_json` with no `return` check:

```
$lineTotal += (float) $line['final_price'];          // every line, flagged or not
$grandTotal = ($lineTotal + delivery_price + $taxInTheTotal) - coupon_price;
$order->product_price = $lineTotal;
$order->final_price   = max(0.0, $grandTotal);
```

`J39-c`'s own comment states the intended figure in terms: *"a fully refunded order's total is its
**delivery charge minus its coupon**"*, and `RefundSettlementCarriesTheTaxTest::
test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was` asserts **20.00** for the
canonical order.

### There are TWO return doors and they leave the lines in different shapes

| door | what it writes on the line | what it writes on `orders.final_price` |
|---|---|---|
| `AccountProfileController::order_refund_request()` (the storefront request) | scales the line's `final_price` **down** by what it refunded and banks that part in `refunded_value` | nothing (`D3` moved the adjustment to the settlement) |
| `Order::performProductReturn()` (the line-return door) | stamps `return: 1` and leaves `qty` and `final_price` **exactly as they were** | writes it **down** itself (540 → 240 → 40) |

So the recompute's line sum is **0.00** through the first door and **500.00** through the second,
for the same economic event.

### Measured, 2026-12-02, on the canonical order

500 goods / 20 shipping / 20 tax, `final_price` 540.00, `paid_amount` 540.00, no coupon; whole order
returned, `payment_type = cod`, 540.00 settled.

| | request door | line-return door | `J39-c`'s stated intent |
|---|---|---|---|
| `orders.final_price` after settlement | **20.00** | **520.00** | 20.00 |
| `orders.product_price` after settlement | **0.00** | **500.00** | 0.00 |
| `Order::originalRecordedTotalFor()` afterwards | 20.00 | **1020.00** | — |

**THE REQUEST SHAPE WAS NOT STATED, AND A LATER INDEPENDENT REVIEW READ THE SAME DOOR AS 500.00 FOR
EXACTLY THAT REASON.** Every figure in the table is measured with the merchant's *"Refund Shipping
Amount"* box **UNTICKED** (`isTrendingChecked = 'false'`), which is the default and the shape the
committed pin drives. Re-measured 2026-12-03 on this same fixture, both tick states, 540.00 settled
through the line-return door:

| `isTrendingChecked` | `orders.final_price` | `orders.product_price` | `orders.delivery_price` | `originalRecordedTotalFor()` |
|---|---|---|---|---|
| `false` — unticked, the table above | **520.00** | 500.00 | 20.00 | 1020.00 |
| `true` — ticked | **500.00** | 500.00 | **0.00** | 1000.00 |

So **both figures are real and neither supersedes the other**: the 20.00 between them is the
delivery charge, which `RefundAmonut()` zeroes when the box is ticked. The review's **500.00** is
the ticked request, and the cause it gave — *"because `J39-c` removed exactly the 20.00 tax"* — is
**not** the cause: `J39-c`'s removal of the tax is already in both readings (the pre-`J39-c` figure
for the unticked request would have been **540.00**). The figure in the table stands as recorded;
what was missing was the request shape beside it, and correcting 520.00 to 500.00 would have made
this document wrong AND reddened a green pin.

Both are now pinned —
`RefundReconstructionConsistencyTest::test_the_line_return_door_records_the_full_charge_as_the_settled_total`
drives the unticked request and
`::test_ticking_the_shipping_box_takes_the_delivery_charge_off_the_same_settled_total` the ticked
one — so the pair is a measurement rather than a figure a reader has to attribute to a request shape
nobody wrote down.

The last row is the figure `GAP-1104`'s docblock already measured at 1020.00 against a true 540.00
and treated as a reason to harden the charge-shape question rather than to fix the writer. **The
cause is still there.**

**The platform has just refunded 540.00 of this order and raised its recorded total by 480.00.**

### Why it is a revenue question and not a payout question

`orders.final_price` is read as revenue by `GrossMerchandiseValue`, `PlatformAnalyticsFigures`,
`Metric`'s money-column map, `CustomerLedgerMoney`, `TopSellersByRevenue`, `Customer::total_spend()`,
`ActivityLog::totalspend()`, `CustomerDataTable`, `OrderDataTable`, `OrderExport`,
`ReportController` **and `CodCollectionService` (the cash a driver is owed)** — the measured list
carried by `RefundPolicy`'s own docblock.

The PAYOUT consequence is closed twice over, which is why this is not an escalation of severity:
`GAP-1104`'s charge-shape arm refuses to read a negative excess as *"tax on top"*, and `GAP-1103`'s
cumulative bound subtracts a prior settled payout. What remains is the recorded figure, the driver's
collection figure derived from it, and the reconstruction `J49`(B) rests on.

### The options

1. **Leave it** — the shipped behaviour, and `GAP-1106`'s standing disposition. Recorded revenue on
   the line-return population stays 480.00 too high per fully refunded order, `originalRecordedTotalFor()`
   stays wrong by the flagged lines, and the two doors keep answering 520.00 and 20.00 for the same
   event. Zero work, zero risk to any live figure.
2. **Skip flagged lines in the sum** — `if ((int) ($line['return'] ?? 0) === 1) { continue; }`. One
   line, and it makes the line-return door agree with the request door and with `J39-c`'s stated
   intent: `final_price` 20.00, `product_price` 0.00, reconstruction 20.00. **It changes a recorded
   revenue figure on every future settlement through that door** — downwards, by the value of the
   returned goods — and it changes `CodCollectionService`'s figure for an order whose goods have
   come back. Engineering's reading is that this is the correct figure; the decision that it may be
   written is the owner's.
3. **Make the two doors write the same line shape** — teach the line-return door to zero a returned
   line's `qty` and `final_price` as the request door does. **Not recommended, and the reason is
   measured elsewhere in the tree:** `RefundIntegrityService::refundEntitlementLimit()`'s own
   docblock records that this *"destroys the record of what was ordered, and `RefundStock`'s clamp
   and `restorationPlan`'s bound on cancel are both built on that record."* It is a larger change
   with a stock consequence, for the same end as option 2.
4. **Reconcile the rows already written.** Out of scope either way: it needs a production read,
   which incident #120 forbids bringing here, and `originalRecordedTotalFor()`'s own docblock
   already declines to repair rows for the same reason.

**What it blocks:** nothing is waiting on the answer. Options 2 and 3 both change a recorded figure
and neither is taken.

### What this lane did instead

Added the missing assertion, on the door that was not asserted. `RefundCumulativeCapTest` drives the
line-return door in five cases and asserts `delivery_price`, `limit`, `already_refunded`, `bound` and
the refund sums — **never `orders.final_price`** — so the `J39-c` invariant was asserted on one of
two doors, which is how the divergence survived. The new case pins **520.00 and 500.00** with this
document's id in its failure message, beside the existing 20.00 pin on the request door, so whichever
way the owner decides, one of the two tests says so.

**ONE QUALIFICATION, BECAUSE THE REVIEW'S FRAMING UNDERSTATED WHAT ALREADY EXISTED.** The finding was
reported as *"`RefundCumulativeCapTest` drives this exact door and never asserts `orders.final_price`,
so the `J39-c` invariant is asserted on one of two doors"*, which is true of that file. But
`RefundReconstructionConsistencyTest::test_a_second_refund_on_an_inclusive_order_is_not_handed_the_tax_on_top`
already pinned **520.00** on the line-return door as `GAP-1106`'s own pin — on an INCLUSIVE-tax order
charged 520.00, which is a different fixture from the canonical exclusive-tax 540.00 one every other
figure in this family is quoted on, and it asserts nothing about `product_price`. So what was missing
was narrower and more specific than "the assertion": the canonical fixture, the `product_price` half
(which **no** case asserted at all), and the two doors measured side by side on one method so that
the 500.00 gap is a fact rather than an inference across two test files. Both of those are now in
that file, next to the pin they qualify.
