---
title: Stock and availability
order: 3
summary: What happens as stock falls, and at zero.
related: products/variants-and-options, orders/how-an-order-moves
updated: 2026-12-06
status: published
---

## Stock falls when an order is placed

Not when it is paid, and not when it is shipped — when the order is placed. That is what stops two
shoppers buying the last one in the same minute.

If an order fails part-way through — a payment that does not complete, a gateway that times out —
the stock it reserved is given back. You do not have to correct it by hand.

## At zero

A product with no stock is shown as unavailable rather than removed. The page keeps working, which
matters: the link may be in somebody's message, on a social post, or in a search result, and a
dead link is worse than an honest "out of stock".

## Selling past zero, if you choose to

A shop refuses a sale past its recorded stock unless you have said otherwise. That is the default
and it does not change on its own. Each product carries the choice on its own page: do not allow,
allow and tell the shopper, or allow quietly.

**Backorder policy** sets what a *new* product starts with, so a shop that always accepts
backorders says so once instead of on every product. It changes nothing about the products you
already have — each of those keeps the choice on its own page.

The same screen is where you promise a date. For any product you already allow backorders on, set
**Available from** and the shopper is told what they are waiting for rather than only that they are
waiting. A date is not a permission: it does not allow a sale the product refuses, and clearing it
simply removes the promise. A date that has passed stops being shown, so a promise you forget about
quietly expires rather than becoming untrue.

**Pre-orders are a separate setting.** Turning pre-orders on does not allow backorders, and
allowing backorders does not turn pre-orders on. They are two permissions and each one is yours to
give.

## Reserving units for somebody

Sometimes units are promised before there is an order: a customer who rang up and is coming in
tomorrow, a repeat buyer you are holding a box for, goods set aside for a shop event. **Reserved
stock** is where you record that, from the stock screen.

A reservation does not change your stock figure. The recorded number stays as it is — the units are
still in the shop. What it changes is what is left for anybody else: beside what you have, you now
see what is **free to reserve**, so you do not promise the same box twice.

Every reservation names who or what it is for and when it ends. The date is not optional, and it is
the part that keeps the feature honest: a reservation runs out by itself, so the figure corrects
itself when a customer never comes back. You can end one early at any time, and ending one puts the
units straight back into what is free. A reservation that was ended is kept in the record rather
than erased, because "we released it when the order was paid" and "there was never a reservation"
are different answers to an unhappy customer.

### Whether a reservation stops a sale

**By default it does.** If every unit of a product is promised, a shopper is told the last of them
are **reserved for other orders** — not that you are out of stock. That difference matters in both
directions: your customer learns the goods exist and may free up, and you are not told the shelf is
empty when it is not.

You decide this per shop, on the reserved-stock screen, under **What a reservation does to a sale**:

- **Keep them for the order that claimed them** — the default. A unit promised to an order, a
  deposit or a delivery you have accepted is kept for it. A basket nobody has committed to does not
  hold anything.
- **Keep them for anything that reserved them, baskets included.** Choose this if you sell one-of-a
  kind or hand-made goods, where two shoppers reaching the same last item is a real problem.
- **Do not stop any sale; only record what is promised.** Choose this if you turn over stock fast
  and would rather sell the unit than hold it. Reservations still show on your screens; they simply
  do not refuse anybody.

Whichever you choose, **a reservation that has passed its date never stops a sale**. Nothing has to
be cleaned up and no job runs in the background: the date does the work, so a reservation somebody
forgot cannot freeze a shelf. Ending one by hand is immediate as well.

Your screen tells you which case you are looking at, because the figure alone cannot. Where nothing
is free you will see one of three sentences: *nothing is on the shelf* (the units are promised and
not yet received), *all of it is promised, so a shopper is told these units are reserved rather than
out of stock*, or *promised, but not enforced* — which is what the third option above looks like.

## Checking before you promise

Stock in the dashboard is the same number the shop uses. If it says two, there are two. The admin
app shows the same figure, so you can check it from the counter without going to a computer.

## Why is this figure what it is?

Every recorded change to a product's stock is kept, and the stock levels screen has a link on each
product — **Why is this figure what it is?** — that opens the whole list, newest first.

Two different kinds of thing appear there, and the screen tells them apart because the difference
matters when you are trying to work out where units went:

- **An order took units, or gave them back.** These say *an order took 3 units* and name the order
  where one is known. A line that says *an order asked for 3 units and the stock was not moved* is
  an order that could not be served — it asked and was refused, so nothing left the shelf.
- **Somebody set the figure.** These say *the figure changed from 40 to 2*, and they name where it
  came from: typed on your product page, sent from your mobile app, or written by a Shopify or
  WooCommerce import. An import that overwrites your own count is the one that surprises people
  most, and it is now written down with the external product's id beside it.

The list is a record of what happened. It is **not** a running total, and the screen deliberately
does not add the rows up: the figure on your product is the only authoritative one, and it is
printed once at the top of the history so you can see what the shop will actually sell.

Variants have their own lines, because a variant holds its own stock. A change to *Large* appears
against *Large* and not against the product's own figure.

If your shop was set up before this record existed, older changes are not in it. The screen says so
rather than showing an empty list, because "we have no record of that" and "nothing happened" are
different answers.

## Counting the shelf, and writing off what is gone

Everything above describes the figure changing because of something else — an order, a product
edit, an import. **Stocktake and adjustments** is the one screen where the figure itself is the
job. You reach it from **Stock levels**.

It offers two different things on every line, and the difference matters:

- **I counted.** You went to the shelf, counted, and are telling us what is really there. Enter the
  number you counted and the figure becomes exactly that.
- **Adjust by.** Something happened to specific units — two were damaged, one was lost, three turned
  up in the back — and you are recording that. Enter `-2` to remove two or `3` to add three, and
  choose why: damaged, lost or stolen, found more than recorded, put back on the shelf, or another
  reason.

Use a count when you trust the shelf more than the record. Use an adjustment when you know what
happened to the units.

### If the figure moves while you are counting

A count is checked against the figure that was on screen when you opened it. If a shopper buys one
of those units while you are walking back from the shelf, your count no longer describes the
record, so **nothing is written** and you are told to look at the new figure and count again.

That refusal is deliberate. If we simply wrote your number, the unit the shopper just bought would
go back on sale and nobody would ever know. An adjustment is not checked this way, because "two were
damaged" is true whatever else happened in the meantime.

### What you cannot do

- You cannot count a negative number of units. A shelf cannot hold fewer than none.
- You cannot remove more units than are recorded. If you believe there are fewer than the record
  says, use a count instead — that is exactly what it is for.

### A change here is immediate

Unlike reserving units, a count or an adjustment changes what shoppers can buy straight away. Both
appear in **Why is this figure what it is?** above, with the reason you chose and any note you
added, so you can see later what you did and why.
