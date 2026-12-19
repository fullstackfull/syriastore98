---
title: Swapping an item (exchanges)
order: 5
summary: When a customer wants a different item rather than their money back — and why the original order stays exactly as it was.
related: orders/refunds-and-returns, orders/how-an-order-moves
updated: 2026-12-19
status: published
---

A refund gives the money back. A return brings the goods back. An **exchange** is the third thing a
customer asks for and the one the other two cannot do: *"this is the wrong size — send me the right
one."* They do not want their money back; they want a different item.

## When an exchange is the right tool

Use an exchange when the order has been **delivered** and the customer wants to swap what they
received for something else — a different size, colour or product. If they simply want their money
back, that is a [refund or return](/platform/docs/orders/refunds-and-returns), not an exchange.

An exchange is recorded against the delivered order it belongs to. You pick the replacement product
and the shop quotes its price; the original order is the record of what was first bought, and the
exchange is a record that points back to it.

## The original order does not change

This is the rule worth knowing before you record one: **recording an exchange does not reopen or
change the original order.** Its total, its status and everything else stay exactly as they were.

That is deliberate, and it protects your figures. The delivered order is already counted as a sale
in your reports, your revenue and the customer's spend. If an exchange quietly rewrote that order —
or created a second one — the same sale would be counted twice and every total that reads order
values would be wrong. So the exchange is kept as its own auditable record beside the order, never
folded into it.

## The price difference

A replacement rarely costs exactly what the original did, so an exchange works from two real
numbers: what the original item was actually worth back to the customer, and the price you quote for
the replacement.

- If the replacement **costs more**, the customer owes the difference. The shop does not quietly
  take it: you send an explicit request for the difference, and the customer accepts it, before any
  money moves. You can also withdraw the request.
- If the replacement **costs less**, the difference is refunded to the customer.

Either way the money travels through the shop's real payment and refund rails — the same ones a
normal payment or refund uses. Nothing is marked "settled" that was not actually collected, and
stock is moved once, not twice.

## What an exchange is not

It is not a way to edit a delivered order, and it is not a refund with extra steps. If you find
yourself reaching for an exchange to correct a mistake on an order that has **not** shipped yet,
that is a different tool — correct the order before it ships rather than exchanging against it.
