---
title: Picking, packing and dispatch
order: 6
summary: The work between "confirmed" and "sent" — and why your picking stages are not the status the customer sees.
related: orders/how-an-order-moves, shipping-and-delivery/zones-classes-and-methods
updated: 2026-12-19
status: published
---

[How an order moves](/platform/docs/orders/how-an-order-moves) is about the status the customer
sees. This is about the work you do in between — getting the goods off the shelf and out the door —
and the shop keeps that work separate from the customer's status on purpose.

## Two tracks, not one

An order carries two kinds of state at once:

- **The customer-facing status** — confirmed, sent, delivered. This is the message the customer
  receives, and changing it tells them something.
- **Your fulfilment stage** — picked, then packed. This is your own workroom progress, and it does
  **not** notify the customer.

They are deliberately not the same field. Marking an order *picked* is a note to yourself and your
colleagues that the goods are off the shelf; it is not a promise to the customer that anything has
shipped. Keep the customer-facing status honest — do not mark an order *sent* until a parcel has
actually left — and let the picking and packing stages track the work without putting a message in
front of the customer every time you move a box.

## Preparing an order

From an order you can produce the documents the work needs:

- A **picking and packing document** — the list to work from as you gather the items.
- A **label** for the parcel and an **invoice** for the order.
- A **barcode**, where that module is in use.

Mark the order **picked** once the items are gathered, and **packed** once it is boxed and ready to
go. These stages live on the order's own screen, beside its status, which is where you are already
standing when you do the work.

## Recording a dispatch

When a parcel actually leaves, record it as a **shipment** against the order. A shipment is its own
record — the shop keeps proper recorded shipments rather than overwriting the order — so one order
can have more than one parcel, each recorded as it goes, and the order itself is not rewritten to
hold them.

Recording the parcel is what lets you then move the customer-facing status to *sent* honestly:
there is a real dispatch behind the message.

## What is waiting to go out

Parcels you have prepared but not yet dispatched are gathered in one place — a view of **what is
waiting to go out**, across orders rather than buried one order at a time. Use it at the end of a
day to see what still has to leave, instead of opening each order to find out.
