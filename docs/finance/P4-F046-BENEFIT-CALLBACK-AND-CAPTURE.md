# P4-F046 — the Benefit callback destination, and capture verification

**Owner decision:** *remove webhook.site, verify capture server-side, narrow the catch, mark
EXTERNALLY BLOCKED if provider verification unavailable.*

Four clauses. **Three are done.** The fourth is written up here with exactly what blocks it.

---

## 1. The public bin is gone from first-party code

`post.url` in a Tap charge body is the provider's **server-to-server notification destination**.
Both first-party Benefit charges pointed it at `https://webhook.site/fd8b0712-…` — a **public bin
whose URL was committed in this repository and is in git history**.

| site | rail | what the bin would have received |
|---|---|---|
| `PaymentService::processBenefit()` | **storefront**, a real shopper buying goods | amount, currency, the first product's name, the customer's first name, surname and email, the store slug, and the **charge id this platform's return paths treat as proof of payment** |
| `BenefitPaymentController` | **SaaS plan**, a merchant buying a subscription | amount, currency, the plan name, the merchant's own name and email — and, because the sibling `redirect.url` carries them, the complete **replay tuple** `plan_id` + `amount` + `coupon`, in the same payload as the charge id |

Both now send `"post" => ["url" => null]`.

**That shape is not invented.** `processTap`, **in the same file**, for the **same provider** and the
**same endpoint**, already ships `'post' => ['url' => null]`. So the bin is removed without choosing
a new destination — and choosing one is the separate open owner decision **P1-SEC-55**, which this
change deliberately does not pre-empt.

**Nothing is lost by sending `null`.** No route in this repository receives a Tap server-to-server
callback; measured, the only credential-authenticated provider-callback receiver is the delivery
one. The shopper's own return is `redirect.url`, which is unchanged.

### 1.1 Three vendored copies remain, and must not be edited

`packages/workdo/{Campaigns,Donation,LotteryPrizes}` each carry the same bin. CLAUDE.md forbids
editing vendored code, so they are **reported, not fixed**:

- None is route-registered in this container — `add_on_managers` holds **zero rows**, so
  `loadDynamicAddons()` registers nothing and a 1476-route dump contains no Campaigns, Donation or
  LotteryPrizes route at all.
- Production enablement needs an `add_on_managers` row **and** the merchant's plan `modules` list.
  Neither is readable from here, so **whether these are live in production is NOT DETERMINED** —
  and per `ARCH-009`, their absence here must not be read as absence there.
- They dispatch on `$request->payment_type` alone (note: capital-B `'Benefit'`, unlike first-party's
  lowercase), with no enable-key gate.

**First-party code being clean is not the platform being clean.** The ratchet says so in both
directions.

### 1.2 The ratchet now asserts zero, which is stronger than what it replaced

`GatewayCallbackDestinationTest::DECLARED_FIRST_PARTY_BINS` was `['BenefitPaymentController' => 1,
'PaymentService' => 1]`. It is now `[]`. The constant is kept rather than the test deleted: the
assertion reads "no first-party file names a bin", so **any** hit fails, where before a third file
could only be caught as a new key. Retiring the guard at the moment it finally has nothing to permit
would be the wrong move.

It strips `T_COMMENT`/`T_DOC_COMMENT` before counting, which this change needed — the removals left
comments naming the host, and a raw `str_contains` would have reported its own documentation as a
defect. That trap is recorded twice already in this project.

**Falsified:** restoring the bin in `processBenefit` turns the ratchet red.

---

## 2. The catch is narrowed

`processBenefit` answered **every** failure with `'Currency Not Supported.Contact To Your Site
Admin'` from a single `catch (\Throwable)`. A wrong secret key, an unreachable provider, a malformed
body and a genuine currency rejection all produced that one sentence, and the real reason was
recorded **nowhere**. A merchant chasing "currency not supported" could not learn their credential
was wrong.

| arm | shopper sees | logged |
|---|---|---|
| `ConnectException` | "the provider could not be reached" | store, message |
| `ClientException` (4xx) | **the historical currency message** — a currency the account cannot take really is a 4xx | store, status, **Tap's own body** |
| `ServerException` (5xx) | "the provider reported an error" | store, status |
| `\Throwable` (kept **last**) | the historical message | store, exception class, message |

**`\Throwable` is kept deliberately.** Narrowing a catch that currently swallows everything must not
turn a previously-handled failure into a 500 **on a payment path**. The final arm preserves the old
behaviour for anything the three named arms miss, while still logging it.

### 2.1 The unwrap moved inside the try, and that was the second half of the bug

`$res->transaction->url` sat **below** the catch. Tap can return **200 with an error body**, which
left `$res->transaction` null and raised an uncaught `\Error` in PHP 8 — a white page from a
response the server had successfully received. The unwrap is now inside the try, with an explicit
shape check that logs the provider's error payload and returns a real message.

---

## 3. Capture verification — now BUILT behind a test seam (GAP-138 / `P5-FIN-6`)

**This clause was written up as NOT done, and it since was.** A later payments slice
(GAP-138 / `P5-FIN-6`, lane `p-d-money`) implemented the server-side capture-verification branch
behind the only seam this rail's raw `curl_init` client admits, and drives it in this container with
**zero egress**. The original finding is kept below — it is the reasoning that decided the branch's
shape — and corrected to the current state. Re-measured and re-verified by the payments lane on
2026-12-12 under P05-GATE-01: `BenefitCaptureVerificationTest` and its two siblings are green
(20 assertions), with no request to `api.tap.company`.

**The finding was verified, with its stated consequence corrected.** `benefit` is not COD and not in
`OFFLINE_PAYMENT_TYPES`, so with no verification record `resolveOrderPaymentStatus()` returns
**Pending** — the consequence was never a falsely-Paid order. **The real exposure, stated
accurately:** before the branch existed an unpaid shopper could mint a **Pending order with its stock
decrement, its emptied cart and a consumed 48-hour gateway-return claim** by abandoning the Tap page
and then loading the return URL — `Route::any` with **no authentication**, reading state from their
own session. That exposure is now closed: an unverified return writes **nothing**.

### 3.1 What the branch does now

`PaymentController::getProductStatus` now carries a `benefit` arm, beside the `Tap` arm and **above**
`claimGatewayReturn()` so a payment that is not finished leaves the stored state intact. It is
**default-deny** and **can only refuse** — it adds no `PaymentService` arm, enables no payment method
and touches no amount, total or charge:

- it reads `tap_id` with `is_string()` (an `?tap_id[]=x` array is refused without a lookup — a
  TypeError on a money path would be a 500, not a refusal);
- it verifies the charge through `benefitChargeStatus()`, gating on
  `App\Support\Payments\TapChargeCapture::isCapturedStatus()` — Tap's own `CAPTURED` charge status,
  the predicate the sibling `Tap` arm uses;
- it then claims the charge single-use via `claimBenefitCharge()` (`Cache::add`, the atomic shape
  `claimGatewayReturn()` already uses), so one captured `tap_id` pays for **at most one** order —
  closing the replay that a constant charge reference and a fresh checkout nonce otherwise left open;
- on **any** failure (no id, non-scalar id, a throw, a `false`, a status-less body, a non-`CAPTURED`
  status, or an already-claimed charge) it writes no order, logs the reason at `warning`, and
  returns a 302 to checkout.

### 3.2 The seam, and why it is a method override and not an injected transport

`App\Package\Payment::getCharge()` is a raw `curl_init()`, so `Http::fake()` sees nothing. The lookup
is pulled into one overridable `protected` method, `benefitChargeStatus()` (and its Tap sibling
`tapChargeStatus()`), with **no property, no setter and no production container binding** — so the
only way to replace it is to subclass, which is what `BenefitCaptureVerificationTest` does and what
nothing in production does. A mutable/injected transport on a payment path was deliberately **not**
introduced: GAP-138's own `SendsBenefitCharge::sendBenefitCharge()` set that rule for the POST half,
and it holds here. The test installs a recording subclass and asserts on what production would have
asked — **no request ever reaches `api.tap.company`**.

### 3.3 What is still deferred, and precisely why

| | |
|---|---|
| **DONE** | the `benefit` verification branch, its single-use charge claim, the refusal logging, and `BenefitCaptureVerificationTest` driving every leg with zero egress (re-verified 2026-12-12) |
| **Deliberately NOT done — the amount comparison** | the branch verifies *that* a charge was CAPTURED, not that it was captured for *this basket's* amount. Benefit is the Bahraini network and **BHD has three decimal places**, while `serverPayableAmount()` rounds to two and `OrderTotalReconciler::amountsMatch()` refuses rather than rounds at scale 4 — so a naive comparison would refuse genuine 3-decimal payments. Settling it needs one fact (a stored `cartlist_final_price` for a BHD store) the repository does not hold. Until then the branch deliberately does **not** call `recordVerification('benefit', …)`: a verified order still lands **Pending** (no wallet credit), the conservative state. Adding that call without also adding `'benefit'` to `ENFORCED_PAYMENT_TYPES` would flip the order to Paid *without* an amount check — named in the branch's own docblock as the trap not to walk into |
| **EXTERNALLY BLOCKED — exercising against the real provider** | no Tap/Benefit credential exists in this container (none in `.env`, none in `config/services.php`, and `benefit_secret_key` is a per-store `settings` row in an empty database). The *network* is not the blocker — `api.tap.company` answers **HTTP/2 401** — and the seam means no live call is needed to test the branch. The real-provider exercise, and the mandatory independent **human** financial review, remain the owner's |
| **Owner decisions still open** | where the callback should point (**P1-SEC-55**), and the amount-comparison currency scale above |

---

## 4. Status against the owner's four clauses

| clause | status |
|---|---|
| remove webhook.site | **DONE** for both first-party sites; three vendored copies reported and not editable |
| narrow the catch | **DONE**, four arms, `\Throwable` kept last |
| *(found while doing it)* the unwrap outside the try | **DONE** |
| verify capture server-side | **BUILT (GAP-138 / `P5-FIN-6`)** behind a method-override test seam, driven with zero egress; the amount comparison is deliberately deferred on a BHD currency-scale blocker, and exercising against the real provider plus the mandatory human financial review remain externally blocked / the owner's |
