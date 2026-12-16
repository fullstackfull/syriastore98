---
title: Price lists and who gets them
order: 1
summary: Setting a product's price for one customer group, one region, or your whole store.
related: prices/markets-and-where-you-sell, customers/groups-and-segments, products/add-a-product
updated: 2026-12-16
status: published
---

A product's price lives on the product. A **price list** is how you charge a *different* price for
the same product — to one group of customers, in one region, or across your whole store — without
editing the product itself.

Until you create one, your store has no price lists and every shopper pays the product's own price.
Nothing changes until you add a row.

## What one row says

Each row on **Price Lists** answers five questions.

**Product.** Which product this price is for. One row, one product.

**Customer group.** One of your customer segments, or **All customers**. A group price is charged
only to a **signed-in** customer who is a member of that group — a visitor who is not signed in
cannot be recognised as a member of anything, so they pay the price for everyone.

**Market.** One of the regions you sell into, or **All markets**. See **Markets and where you sell**.

**Price.** What this product costs when the row applies. In your store's currency.

**Priority.** A number that settles a tie. Leave it alone until you have one.

**Active.** Turn a row off without deleting it. An inactive row prices nothing and keeps its
history, which is what you want while you are trying a price out.

## When two rows could both apply

Rows are not added together — exactly one wins, and the rule is **the more specific row wins**:

1. A row naming **both** a customer group and a market.
2. A row naming a **customer group**.
3. A row naming a **market**.
4. A row naming neither — your store-wide price for that product.

So a customer group beats a market. A wholesale customer shopping from a region with its own
price pays the wholesale price, not the regional one.

If two rows are equally specific, the higher **Priority** wins.

## How a price list sits with your other discounts

A price list is one layer of your store's pricing, not a replacement for the rest of it. Your
**Discount priority** setting under Settings decides how a price list, a flash sale, a sale price, a
pricing rule and a coupon combine, and there are two answers rather than one: a store configured
since that setting arrived applies **only the highest-priority layer**, while a store that was
already running keeps its previous stacking behaviour until you change it — deliberately, so that no
existing store's prices moved on the day the setting shipped.

Which one you are on is written on that screen. Read it before you set a price list expecting a
flash sale to disappear, because on one setting it will and on the other it will not.

## What to watch

- **A group price with no members** charges nobody. Check the segment has customers in it.
- **An inactive row looks identical to a missing one** on the shop. The Price Lists screen is the
  only place you can see it is there but switched off.
- **Deleting a market does not delete the prices you set for it.** Those rows start applying in
  every market instead — so a regional price can quietly become your price everywhere. Switch the
  rows off first if that is not what you want.
