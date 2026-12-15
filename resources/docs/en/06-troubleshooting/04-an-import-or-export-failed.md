---
title: An import or export failed
order: 4
summary: Read the first rejected row, fix the file, and import a handful again.
related: products/import-from-a-file, products/add-a-product
updated: 2026-11-30
status: published
audience: owner
---

Importing changes prices and stock for many products at once, so this is the owner's article.
Before anything else: see [Import from a file](/platform/docs/products/import-from-a-file) for how
a good file is prepared.

## Read the first rejected row, not the last

An import that refuses a file usually names one row and one column. That row is the pattern —
whatever is wrong with it is almost always wrong with the hundred rows below it, so fixing the
first and re-importing tells you more than reading to the end.

## The four mistakes that produce most rejections

**A heading that was edited.** The import matches column headings exactly. A heading with a
trailing space, a renamed column or a missing one is not the column it expects. Export the
template again and compare the first line character by character:

```csv
Product Name,Product Slug Name,Main Category Name,Sale Price,Final Price,Product Stock
```

**A number that is not a number.** A spreadsheet writes `1,250.00` or `1 250,00` depending on its
own settings, and neither is a price. Prices go in as plain digits and a dot: `1250.00`. The same
is true of stock — `12 units` is not a quantity, `12` is.

**A category that does not exist yet.** The import does not invent categories. Create them first,
spelled the way the file spells them, or the rows land nowhere.

**The file saved as something else.** A spreadsheet "saved as" a different format keeps the old
name. If the file was prepared from the template, save it in the template's own format.

## When the import succeeded and the result is wrong

Check one product on the shop, not in the file. If its price is right in the dashboard and wrong
on the shop, that is not an import problem — a discount or a sale is being applied on top, which
is working as intended.

## Export produces an empty file

An export covers what you can see. If a filter is applied — one category, one date range — the
export is of that filter. Clear it and export again.
