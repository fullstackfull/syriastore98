# Minimal read-only operator request — 2026-12-02

**Requested by the owner directive of 2026-12-02 §8.** Six facts resolve seven decisions. Every item
is **read-only metadata or an aggregate**. Nothing here returns a customer record, a credential, a
payment secret or a dump, and **nothing here may be run by engineering** — all of it is for an
explicitly authorized operator on a host engineering does not touch.

**Not in this request, by the directive's own words:** incident #120's exposed dump must not be
opened, and no schema change, migration or deployment is implied by any item below.

**One economy worth noting before you start: items 3 and 4 are the SAME READING.** `J9` and `J24`
are both `GAP-287`, and one `SHOW CREATE TABLE` answers both. That is why this request has six items
for seven decisions rather than seven.

---

## 1 · Amount units and currency precision for a 3-decimal (BHD) store — resolves `J5`, unblocks `J23`

**Exact request.** For whichever table holds the order total in production, the column metadata:

```sql
SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME   = 'orders'
  AND COLUMN_NAME IN ('product_price','coupon_price','delivery_price','tax_price','final_price');
```

and, for **one** store whose currency is BHD, the **scale actually stored** — no identifiers, no rows:

```sql
SELECT COUNT(*)                                  AS orders_counted,
       MIN(final_price)                          AS min_total,
       MAX(final_price)                          AS max_total,
       SUM(final_price <> ROUND(final_price, 2)) AS totals_with_more_than_2_decimals,
       SUM(final_price <> ROUND(final_price, 3)) AS totals_with_more_than_3_decimals
FROM orders
WHERE store_id = <the BHD store's id>;
```

**Why it is needed.** The owner's `J23` ruling requires *"provider-correct currency precision"* and
**forbids an invented tolerance**. The outbound unit is already known — `planPayWithTap()` sends
`'amount' => $price` in major units from the same computation — but the **stored** scale for a
3-decimal currency is not, and BHD carries three. Without it, a comparison either rejects a genuine
payment or admits an underpayment, and both are money defects. Engineering has built the binding to
refuse and record rather than guess past this.

**Expected output.** The first result set verbatim (5 rows), and the second as five integers. Please
state the store's currency code, **not** its name or owner.

**Resolves.** `J5`. Unblocks the last open half of `J23` / `GAP-440`.

---

## 2 · How many orders have no total — resolves `J7`

**Exact request.**

```sql
SELECT COUNT(*) AS orders_with_null_final_price FROM orders WHERE final_price IS NULL;
```

**Why it is needed.** The owner ruled a missing `final_price` is *"unknown, not zero and not an
unlimited refund entitlement"*. The column is `nullable()->default(0)`, so a NULL requires a
deliberate write — **the count may be zero, which dissolves the decision entirely.** If it is not
zero, the number sets the size of the affected population before any refund-ceiling rule is written.

**Expected output.** One integer.

**Resolves.** `J7`. Bounds the refund-ceiling work already under way.

---

## 3 · The production type of the money columns — resolves `J9` AND `J24` together

**Exact request.**

```sql
SHOW CREATE TABLE orders;
SHOW CREATE TABLE order_coupon_details;
```

**Why it is needed.** This project's migrations declare `$table->float()`, which Laravel emits as a
MySQL **`double`** — measured on MariaDB 10.11, where `2500000.49` round-trips exactly. If production
agrees, `MetricCaveat::FLOAT_PRECISION`'s stated basis is refuted and the caveat on **eleven merchant
surfaces** is overstated by about a thousandfold; the owner's `J24` ruling is to **re-word, not
withdraw**, and the words cannot be finalised without this. **The migrations are not the schema** —
that rule has already cost one wrong disposition on these very columns, which is why this is a
`SHOW CREATE TABLE` and not a reading of the repository.

**Expected output.** Both statements' output verbatim. They contain column types, keys and collation
only — no data.

**Resolves.** `J9` and `J24`.

---

## 4 · Which legacy plan durations exist — resolves `J111`

**Exact request.**

```sql
SELECT duration, COUNT(*) AS plans
FROM plans
GROUP BY duration
ORDER BY plans DESC;

SELECT COUNT(DISTINCT u.id) AS merchants_on_an_unsupported_duration
FROM users u
JOIN plans p ON p.id = u.plan_id
WHERE p.duration NOT IN ('Month','Year','Unlimited');
```

**Why it is needed.** A merchant who pays for a plan whose `duration` is outside
`Month`/`Year`/`Unlimited` gets **no expiry** and is downgraded at their next login. The owner ruled
*"preserve valid purchased entitlements … do not guess their conversion, revoke paid access or
rewrite historical billing"* and asked for the mapping decision **once the values are known**. These
two aggregates are those values and the size of the affected population.

**Expected output.** The first as a list of `duration` strings with counts; the second as one
integer. No merchant identifiers.

**Resolves.** `J111`, and makes the mapping decision answerable.

---

## 5 · The settlement-to-entitlement aggregate — resolves `B3` / `P04-FIN-04`

**Exact request.** Run the committed, read-only script and return **only its aggregate output**:

```bash
php tests/Support/Security/bin/report-settlement-entitlement.php
```

Its own header states what it is: *"THE SETTLEMENT-TO-ENTITLEMENT RECONCILIATION, REPORTED. READ
ONLY. … It does NOT make one side follow the other — that would be the exact conflation the first
half forbids. It asks only: where the two are supposed to agree, do they."*

**Why it is needed.** `P04-FIN-04`'s order↔wallet axis has never been measured. The only alternative
is restoring a production copy, which incident #120 forbids bringing anywhere near this container —
so it is not a real alternative, and this script exists precisely so the axis can be measured without
one.

**Expected output.** The script's summary block. **Please redact any row-level identifiers it prints
and return the aggregate lines only.**

**Resolves.** `B3` / `P04-FIN-04`, and `D-N40` with it.

---

## 6 · Does the plan-order replay index exist on the live table — resolves the outstanding premise

**Exact request.**

```sql
SHOW INDEX FROM plan_orders;
```

**Why it is needed.** The Powertranz rail's replay safety rests on `plan_orders.order_id` being
UNIQUE. This repository's migration declares `$table->string('order_id', 100)->unique()` — but that
migration is from **2023**, and a live table may have been created, altered or imported without it.
**A uniqueness guarantee proven only from a migration file is not a guarantee**, and this is the one
remaining premise under `J110`'s ratified scope that no test here can reach.

**Expected output.** The statement's output verbatim — index names, uniqueness flags and columns. No
data.

**Resolves.** The plan-order unique-index premise, and removes a stated caveat from `J110`'s
ratification.

---

## What engineering is doing meanwhile

All six are **narrow facts, not blockers on the lane**. Every dependent slice is being built to
**refuse and record** rather than guess past the missing value, so each fact arrives into finished
code rather than starting new work. Nothing in this request is required before the rest of the
remaining implementation completes.
