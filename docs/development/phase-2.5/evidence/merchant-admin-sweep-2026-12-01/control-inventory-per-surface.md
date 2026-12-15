| surface | controls before | controls after | visible before | visible after | lost | added |
|---|---:|---:|---:|---:|---:|---:|
| `/Brand-order-sale-reports` | 12 | 12 | 11 | 11 | 0 | 0 |
| `/Status-reports` | 2 | 6 | 2 | 6 | 0 | 4 |
| `/blog` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/blog-category` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/category` | 25 | 26 | 25 | 25 | 0 | 1 |
| `/category-order-sale-reports` | 12 | 12 | 11 | 11 | 0 | 0 |
| `/contacts` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/coupon` | 10 | 23 | 10 | 21 | 0 | 10 |
| `/customer` | 35 | 37 | 35 | 35 | 1 | 3 |
| `/customer-grid` | 17 | 15 | 17 | 14 | 2 | 2 |
| `/customer/create` | 11 | 11 | 10 | 11 | 0 | 0 |
| `/dashboard` | 53 | 51 | 43 | 40 | 3 | 2 |
| `/deliveryboy-list` | 12 | 13 | 12 | 12 | 0 | 1 |
| `/finance` | 67 | 84 | 13 | 14 | 0 | 3 |
| `/finance/unreconciled-captures` | 3 | 3 | 3 | 3 | 0 | 0 |
| `/finance/withdrawals` | 21 | 21 | 9 | 9 | 0 | 0 |
| `/menus` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/merchant-notifications` | 2 | 2 | 1 | 1 | 0 | 0 |
| `/newsletter` | 11 | 18 | 11 | 16 | 0 | 7 |
| `/order` | 92 | 94 | 91 | 91 | 0 | 1 |
| `/order-country-reports` | 4 | 8 | 4 | 8 | 0 | 4 |
| `/order-grid` | 90 | 82 | 90 | 81 | 1 | 8 |
| `/order-kanban` | 196 | 176 | 196 | 175 | 3 | 2 |
| `/order-reports` | 9 | 9 | 9 | 9 | 0 | 0 |
| `/order-reports-data` | 9 | 9 | 9 | 9 | 0 | 0 |
| `/order/create` | 27 | 27 | 24 | 24 | 1 | 1 |
| `/pages` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/product` | 63 | 65 | 62 | 62 | 0 | 1 |
| `/product-attributes` | 21 | 22 | 21 | 21 | 0 | 1 |
| `/product-brand` | 27 | 28 | 27 | 27 | 0 | 1 |
| `/product-label` | 24 | 25 | 24 | 24 | 0 | 1 |
| `/product-order-sale-reports` | 12 | 12 | 11 | 11 | 0 | 0 |
| `/product/create` | 651 | 651 | 64 | 64 | 0 | 0 |
| `/profile` | 12 | 12 | 11 | 11 | 0 | 0 |
| `/reports` | 8 | 8 | 8 | 8 | 0 | 0 |
| `/roles` | 29 | 30 | 27 | 27 | 0 | 1 |
| `/setting` | 28 | 28 | 26 | 26 | 0 | 0 |
| `/shipping` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/shipping-zone` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/stock-report` | 31 | 44 | 16 | 16 | 0 | 0 |
| `/stock-reports` | 31 | 44 | 8 | 21 | 0 | 0 |
| `/stores/create` | 8 | 8 | 5 | 5 | 0 | 0 |
| `/support_ticket` | 11 | 12 | 11 | 11 | 0 | 1 |
| `/taxes` | 16 | 17 | 16 | 16 | 0 | 1 |
| `/user-list` | 11 | 30 | 11 | 29 | 0 | 6 |
| `/users` | 22 | 22 | 10 | 10 | 1 | 1 |

================ RESULT ================
surfaces on both sides     46
surfaces only in before    0
surfaces only in after     15  /analytics /app-setting /customer-segments /deliveryboy /finance-reports /merchant-announcements /merchant-help /product-list /recovery-queue /support-access /theme-customize /top-all-reports /verification /warehouses /warehouses/stock
controls before (total)    1802
controls after  (total)    1881
surfaces that lost one     7   (CAPABILITY level -- the gate)
exact-key losses           282 on 38 surfaces   (reported, not gated: a per-render encrypted id and a renamed control both land here)
name-only moves            39 on 14 surfaces   (same tag and target, different name)
present but never painted  0

  CAPABILITY LOST on /customer:
      1 -> 0   /customer

  CAPABILITY LOST on /customer-grid:
      1 -> 0   /customer-grid
      3 -> 0   /customer/<id>

  CAPABILITY LOST on /dashboard:
      12 -> 10   /order
      7 -> 6   /product
      1 -> 0   /storage/uploads/profile/avatar.png

  CAPABILITY LOST on /order-grid:
      17 -> 1   a

  CAPABILITY LOST on /order-kanban:
      62 -> 56   <opaque>
      62 -> 0   field:order_status
      62 -> 54   submit

  CAPABILITY LOST on /order/create:
      1 -> 0   text

  CAPABILITY LOST on /users:
      3 -> 0   /storage/uploads/profile/avatar.png

FAIL
