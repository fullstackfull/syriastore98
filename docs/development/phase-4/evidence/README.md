# Phase 04 — captured evidence

`P04-EV-02` recorded that this directory did not exist, while phases 2, 2.5 and 3 each have one,
and that the phase's two opening measurements — `PHASE-04-EXECUTION-PLAN.md` §2.1 and §2.2 — were
**narrative**: taken in a browser, written down, and never captured, so *"the §2.1 and §2.2
measurements cannot be re-run by a later reader"*.

They can now.

```bash
# the preview instance (see PHASE-02-HANDOFF.md for the full recipe)
ln -s ../themes public/themes                       # dev-only, gitignored; see "the silent failure" below
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file \
  APP_ENV=local APP_DEBUG=false DEBUGBAR_ENABLED=false php artisan serve --port=8899 &

node docs/development/phase-4/tools/capture-journey-evidence.cjs
```

## What is in `journey-2026-12-01/`

| file | what it shows |
|---|---|
| `run.txt` | the whole run: every status, the resolved form action, the order row read back out of the database, and the §2.2 verdict |
| `01-product-list.png` | the storefront catalogue a shopper arrives on |
| `02-cart.png` | the basket page |
| `03-checkout.png` | the checkout form |
| `04-order-complete.png` | **the completed order**, with its reference on the page |
| `05-forged-order-link.png` | what a forged order link answers to a caller who does not own it |

## What this adds, and what it does not

**It does not add the assertions.** §2.1's are already re-runnable —
`tests/Feature/Journeys/CommerceJourneyTest::test_journey_1_a_guest_completes_the_purchase_the_plan_measured()`
drives the same journey over HTTP and asserts the landed path and the `orders` row, and it is in the
suite rather than in a directory somebody has to remember to run.

**What has never existed is the rendered half**: proof that the pages a shopper actually sees carry
the basket, the total and the reference, in a browser, on the storefront theme. A PHPUnit response
body is not a screenshot, and the phase's own standing constraint is *"written from measurement, not
from reading alone"*.

**§2.2 is a refutation, and it is captured as one.** The plan recorded it as a candidate finding that
testing refuted: `APP_KEY` is in git history, so `Crypt::encrypt()` is an encoding rather than a
control and the order link is forgeable — and the page is refused anyway, because ownership is
enforced beyond the encryption. A refutation that cannot be re-run decays into folklore, so the
token is minted here with the application's own encrypter, against an order the caller does not own,
and fetched with no session at all. **Measured 2026-12-01: HTTP 403.** The harness prints the
opposite verdict in as many words if it ever stops being 403.

## Three things the first run got wrong, kept because each produced plausible evidence

1. **`qty`, not `quantity`.** `CartController::product_cartlist()` reads `$request->qty`; the first
   run posted `quantity` and got `{"status":0,…"Please choose a quantity of at least 1."}`. The
   basket stayed empty, the order POST came back to `/checkout`, and **a status-only harness would
   have recorded HTTP 200 and called it a purchase.** This is why the run reports the LANDED PATH:
   `CLAUDE.md` records that a refusal on that door is also a redirect.
2. **Product #1 of the fixture is a variant product**, and `product_cart` answered *"Please Select a
   variant in a product."* The harness now picks `variant_product = 0`, so §2.1 stays about the
   journey rather than about variant selection — which `P04-P1-04` tracks separately and says no
   driven journey exercises.
3. **THE SILENT FAILURE, and the worst of the three: without `public/themes` every stylesheet 404s
   and the pages still render.** The storefront links `/themes/<theme>/assets/…`, the document root
   is `public/`, and the themes live at the repository root. The first run produced five screenshots
   of correct markup with no CSS — they look like evidence and are not. The harness now **refuses to
   start** unless a theme stylesheet answers 200, and says which symlink to make.
   `PHASE-03-M0-STOREFRONT-BASELINE.md` records the same symlink for the same reason.

## What the run reads back, and why from the database

The order is read with `Order::withoutGlobalScopes()` after the POST, because `CLAUDE.md` records
that eleven models really filter and a scoped read answers against whichever tenant happens to be
resolved rather than against the table. The figures in `run.txt` are therefore the stored row:
`payment_type`, `payment_status`, `is_guest` and `final_price`, beside the before/after order count.
