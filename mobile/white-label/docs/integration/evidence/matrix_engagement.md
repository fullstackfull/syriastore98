# API contract matrix: domain `engagement` (Flutter customer app vs Store Syria)

- Flutter repo A: `/home/user/app-unlock` (client contract read from `lib/`; the legacy 6Valley backend at `API_BASE_URL` is in neither repo, so legacy request/response shapes are "client-observed": what the Dart code sends and parses). Nothing was executed (no `flutter`, no tests).
- Store Syria repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (re-confirmed with `git rev-parse HEAD`; read-only; `git fetch` was NOT run because it writes to `.git`, so the drift check against `origin/main` is NOT covered by this file). `vendor/` is absent, so Laravel, Sanctum and Eloquent internals could not be read; anything that depends on them is marked INFERRED.
- Written 2026-10-21. Inputs: the eight reader reports (now in this directory as `reader_*.md`; mainly `reader_engagement.md`, `reader_api_surface_auth.md`, `reader_tenancy_store_identity.md`, `reader_existing_docs_digest.md`), the sibling matrices (`matrix_cart_coupon_shipping.md`, `matrix_customer_account.md`, `matrix_checkout_order_payment.md`, `matrix_auth.md`) for format and overlaps, and my own re-read of `routes/api.php` (full), `routes/customer.php`, `Api/ApiController.php` (`loyality_program_json`, `loyality_reward`, `extra_url`, `notify_user`, `subscribe`, `landingpage`, the `payment_list` order hand-off entries), `AccountProfileController.php` (ticket handlers), `HomeController.php` (contact, pages), `SupportTicketController.php`, `ContactController.php`, `StoreFinanceController.php` (merchant wallet API), `Utility.php` (loyalty and affiliate helpers), the RewardClubPoint and ProductAffiliate addons, `Middleware/{CustomAuth,APILog,EnsureCustomerAuthenticated}.php`, `Traits/ApiResponser.php`, `config/{auth,tenancy,database}.php`, `bootstrap/app.php`, and the ticket/contact/page/orders migrations.
- Evidence labels: **CONFIRMED** (read in code at the commit above), **INFERRED** (deduced; includes anything that depends on PHP/Laravel/MySQL runtime behaviour), **UNKNOWN** (not verifiable from the repo). Paths prefixed `SS:` are in repo B, `FL:` in repo A. No secret values appear in this file: environment files were never opened.
- Status definitions (same as the sibling matrices): `EXISTS_COMPATIBLE` = same operation and contract, only transport differs; `EXISTS_DIFFERENT_SHAPE` = same behaviour, mechanically translatable; `EXISTS_DIFFERENT_SEMANTICS` = nearest endpoint behaves differently so translation cannot reproduce the contract; `PARTIAL` = covers only part of what the Flutter call needs; `MISSING` = no API route and no handler for the operation; `WEB_ONLY` = exists only as a storefront web route; `UNKNOWN` = Flutter contract not derivable.

## 0. Verdict

Of 18 Flutter constants in this domain (17 matched by the requested prefixes + 1 wallet-cluster constant judged to belong here): **0 EXISTS_COMPATIBLE, 0 EXISTS_DIFFERENT_SHAPE, 0 EXISTS_DIFFERENT_SEMANTICS, 1 PARTIAL, 11 MISSING, 6 WEB_ONLY, 0 UNKNOWN.**

1. **Nothing in this domain is callable by the Flutter app today.** Zero rows are `EXISTS_*`. Grepping `routes/api.php` (407 lines) for chat, ticket, contact, wallet, loyalty, page, blog, faq, referral, reward, notification, support and message finds only `landingpage` (`:56`, matched by 'page'), the loyalty and back-in-stock routes (`:114-116`) and merchant or courier routes under `/api/admin/*` (`:171, 309-310, 346-349, 379-384`). CONFIRMED.
2. **Support tickets, contact-us and CMS pages exist as data models plus web routes, not as an API.** `support_tickets`, `support_conversions`, `contacts` and `pages` are real, store-keyed tables with models, so each API would be a thin addition; but the web routes are session-guarded (`customers` guard driver `session`, `config/auth.php:43-46`), return HTML or redirects, and POSTs need CSRF. A bearer-token client cannot use them. CONFIRMED (CSRF is INFERRED framework behaviour).
3. **Open security findings exist for the web handlers of this domain** (see EN-01): details withheld from the public repository (D-023). Reusing a web handler behind an API requires resolving them first.
4. **No customer wallet exists anywhere.** Wallet code is the MERCHANT `StoreWallet` family (revenue ledger) and its admin API; `customers` has no wallet balance column (the only money-like customer columns are the affiliate `commission_amount` and the club-point `total_club_point`), my grep for `customer_wallet|CustomerWallet|wallet_balance` over `app packages routes database config` finds nothing, and `ApiController.php` contains no wallet reference. The merchant wallet tables themselves have no live migration (`database/migrations/_gate_f_pending/README.md`). Wallet list, bonus list, top-up, loyalty conversion and wallet payments are therefore all blocked on a product decision plus new money tables. CONFIRMED.
5. **Loyalty is earn-only and its one API read is unverified.** Points are hard-coded to 1 per order (`ApiController.php:3210,7120`; `PaymentService.php:2525`), the merchant `reward_point` setting has no consumer (`Utility.php:2609-2615`), no API path redeems points (the web checkout redeems RewardClubPoint balances: C1), and `loyality-program-json` has an INFERRED functional issue in its totals and history (low severity): details withheld from the public repository (D-023); see EN-02. CONFIRMED code; behaviour INFERRED.
6. **No customer chat and no customer-to-courier messaging exist.** LynomiaChat is a merchant WhatsApp inbox plus server-to-server HMAC and credential-based APIs; Wizzchat and Tawk.to are storefront script widgets driven by merchant settings that no API returns; Chatwoot is retired; `config/chatify.php` is dead config. CONFIRMED.
7. **Referral exists only as a referrer commission program (ProductAffiliate), web-only, and it never fires on API orders.** There is no referee discount or "redeem" quote, and API `register` accepts no referral code. CONFIRMED.
8. **Several of these missing routes are on the app's hot path.** The dashboard requests business pages twice (`type=default`, `type=pages`) for every user and the chat list twice for every logged-in user at start-up (`FL:dashboard_screen.dart:57-64`); checkout requests the referral amount on open and after each coupon change (`FL:checkout_screen.dart:88`, `coupon_controller.dart:31,62`); the wallet screen requests the list, profile and bonus list (`FL:wallet_screen.dart:49-57`). Each would hit a non-existent route (404/405, INFERRED).
9. **Envelope and error semantics differ everywhere.** Store Syria answers business errors with HTTP 200 and `{status:0}`, and "customer not found" with HTTP 401, which the unchanged client turns into a forced sign-out (`FL:api_error_handler.dart:51-60`). Multipart calls (chat send, ticket create, ticket reply) now go through `sendMultipart(dioClient, request)` (enforced by `test/transport_guard_test.dart`); their controllers still read only the status code. CONFIRMED on both sides.
10. **Where future work must live.** The repository forbids edits under `packages/workdo/` (`.github/scripts/guard-no-workdo-changes.sh`), so every API needed here belongs in the host app (`app/`, `routes/api.php`); money-table and route changes need the mandatory security-diff review (docs digest C1, C4, C13). DOC/CONFIRMED (CI scripts exist).

## 1. Scope: Flutter constants included

All from `FL:lib/utill/app_constants.dart` (line numbers there). The golden `FL:test/goldens/legacy_endpoints.txt` pins the same paths (lines 1, 30, 34, 45, 55-59, 69-70, 90-94, 96-97).

| # | Constant | Path | Line | Basis for inclusion |
|---|---|---|---|---|
| 1 | `supportTicketUri` | `/api/v1/customer/support-ticket/create` | 100-101 | prefix `/api/v1/customer/support-ticket/` |
| 2 | `getSupportTicketUri` | `/api/v1/customer/support-ticket/get` | 113-114 | prefix |
| 3 | `supportTicketConversationUri` | `/api/v1/customer/support-ticket/conv/` | 115-116 | prefix |
| 4 | `supportTicketReplyUri` | `/api/v1/customer/support-ticket/reply/` | 117-118 | prefix |
| 5 | `closeSupportTicketUri` | `/api/v1/customer/support-ticket/close/` | 119-120 | prefix |
| 6 | `messageUri` | `/api/v1/customer/chat/get-messages/` | 133 | prefix `/api/v1/customer/chat/` |
| 7 | `chatInfoUri` | `/api/v1/customer/chat/list/` | 134 | prefix |
| 8 | `searchChat` | `/api/v1/customer/chat/search/` | 135 | prefix |
| 9 | `sendMessageUri` | `/api/v1/customer/chat/send-message/` | 136 | prefix |
| 10 | `seenMessageUri` | `/api/v1/customer/chat/seen-message/` | 137 | prefix |
| 11 | `walletTransactionUri` | `/api/v1/customer/wallet/list` | 165 | prefix `/api/v1/customer/wallet/` |
| 12 | `walletBonusList` | `/api/v1/customer/wallet/bonus-list` | 232 | prefix |
| 13 | `loyaltyPointUri` | `/api/v1/customer/loyalty/list` | 166 | prefix `/api/v1/customer/loyalty/` |
| 14 | `loyaltyPointConvert` | `/api/v1/customer/loyalty/loyalty-exchange-currency` | 167-168 | prefix |
| 15 | `contactUsUri` | `/api/v1/contact-us` | 236 | prefix `/api/v1/contact-us` |
| 16 | `businessPagesUri` | `/api/v1/business-pages?type=` | 204 | prefix `/api/v1/business-pages` |
| 17 | `referralAmountUri` | `/api/v1/cart/get-referral-discount-redeem` | 256-257 | prefix (also row 8 of `matrix_cart_coupon_shipping.md`) |
| 18 | `addFundToWallet` | `/api/v1/add-to-fund` | 230 | judged: the top-up half of the wallet cluster whose list and bonus calls are matched by prefix (also row 18 of `matrix_checkout_order_payment.md`) |

**Judged to belong elsewhere (listed so nothing is orphaned; each is covered by the sibling matrix named):**
- `notificationUri` (`/api/v1/notifications`, line 139) and `seenNotificationUri` (140): `matrix_customer_account.md` rows 24-25 (MISSING). Engagement-flavoured, but that matrix claims them; the customer-push facts in `reader_engagement.md` section 2 apply.
- `tokenUri` (`/api/v1/customer/cm-firebase-token`, line 138): `matrix_auth.md` row 23.
- `walletPayment` (`/api/v1/customer/order/place-by-wallet`, line 178) and `duePaymentByWallet` (`/api/v1/edit-order/due-payment-by-wallet`, line 263): `matrix_checkout_order_payment.md` rows 11 and 26 (MISSING). They depend on the customer wallet that rows 11, 12 and 18 here find absent.
- Product reviews (`productReviewUri`, `submitReviewUri`, `getOrderWiseReview`, `updateOrderWiseReview`, `deleteOrderWiseReviewImage`): `matrix_catalog.md`. `getDeliveryManReview` and `submitDeliveryManReview`: `matrix_checkout_order_payment.md`.
- `productRestockRequest`, `productRestockList`, `productRestockDelete`, compare, wishlist: `matrix_customer_account.md` / `matrix_cart_coupon_shipping.md`.
- Rows 17 and 18 here duplicate constants that sibling matrices also list (statuses agree: MISSING). **Dedupe by constant name when merging.**

## 2. Cross-cutting contract deltas (apply to every row; rows repeat only what is row-specific)

| # | Aspect | Flutter (client-observed) | Store Syria (CONFIRMED unless marked) |
|---|---|---|---|
| E1 | Transport and verbs | `{API_BASE_URL}/api/v1/...`; GET for reads (even state-changing: ticket close), POST for writes. Chat send, ticket create and ticket reply build an `http.MultipartRequest` and send it with `sendMultipart(dioClient, request)` (`FL:multipart_upload.dart`; `test/transport_guard_test.dart` forbids a direct send), so they carry the client's `lang`, `X-Platform`, `X-App-Version`, `X-Client-Id` and bearer but no `Accept`; their controllers read only `statusCode == 200` (`FL:chat_controller.dart:241`, `support_ticket_controller.dart:36,91`); everything else goes through `DioClient` with JSON, `Accept`, `lang`, `X-Platform`, `X-App-Version`, `X-Client-Id` (`FL:dio_client.dart:62-70`). | Customer API: `POST {host}/api/{slug}/<action>` only (`SS:routes/api.php:46-131`), no version segment, `custom.auth` on all but register, the three forgot-password routes and the slug base-url route (`:46-53`). None of the Flutter headers is read. Web storefront routes (`SS:routes/customer.php`) are GET/POST HTML. |
| E2 | Store identity | One fixed `API_BASE_URL`, no store segment. | Slug in the path; `getStore($slug)` returns null for an unknown slug (`SS:app/Helper/helper.php:2406-2409`). `stores.slug` is renameable (`reader_tenancy_store_identity.md` section 0, items 2-3). |
| E3 | Auth and identity | Bearer token only; no customer id sent. | API: `custom.auth` authenticates the bearer token (accepted token classes: authorization detail withheld from the public repository, D-023); missing or unknown bearer is 401 (`SS:CustomAuth.php:51-64`). Web routes used by tickets, contact and pages: session guard `customers` (`SS:config/auth.php:43-46`) behind `EnsureCustomerAuthenticated` (`SS:app/Http/Middleware/EnsureCustomerAuthenticated.php:49-72`, which answers 403 JSON `{status:false}` for AJAX or JSON clients and a 302 otherwise). A Sanctum bearer is not read on the web group: `bootstrap/app.php` wires no Sanctum middleware (grep for `sanctum` and for `statefulApi` finds nothing) and `config/sanctum.php` is absent; `CustomAuth` is the only place a bearer logs a customer in (INFERRED from that absence). |
| E4 | Success envelope | Flat bodies: bare arrays (tickets, replies, pages, search) or `{total_size, limit, offset, <list>}` (chat, wallet, loyalty). | `{max_price:0, [count], status:1, message, data:<payload>}` (`SS:app/Traits/ApiResponser.php:26-44`); paginated data is a Laravel paginator object. Web routes answer HTML or 302 with session flash. |
| E5 | Error semantics | Failure = non-2xx; `ApiErrorHandler` reads `errors[0].message` or `message`; HTTP 401 clears the stored session (`FL:api_error_handler.dart:51-60`); controllers test `statusCode == 200` for success. `addFundToWallet` also uses HTTP 202 as a business signal (`FL:wallet_controller.dart:112-116`). | Business errors are HTTP 200 with `{status:0, message, data:{message}}` (`SS:ApiResponser.php:51-65`); 401 for bad tokens and for several "customer not found" branches. Net effect: an unchanged client reads failures as success, and a stale-id 401 signs the user out. The repo's own cross-repo rule is 403 (never 401) for authorization denials (docs digest C8; DOC). |
| E6 | Pagination | `limit=10` (messages 30) plus `offset` = 1-based page index, answered with `total_size`/`limit`/`offset` (chat, wallet, loyalty). Tickets, replies and pages are single reads. | Laravel `page` parameter with a fixed per-endpoint page size; no `limit`/`offset` anywhere on the customer API (`reader_api_surface_auth.md` section 0.9). |
| E7 | Tenancy | n/a | Engagement tables are store-keyed (`store_id` columns; the ticket models use the `BelongsToStore` trait). Tenancy findings for this domain: details withheld from the public repository (D-023). |
| E8 | Logging and PII | n/a | Logging/privacy finding on request and response logging for `custom.auth` routes: details withheld from the public repository (D-023). |
| E9 | Feature gating inputs | The app shows wallet and loyalty entries only when legacy `/config` says `wallet_status == 1` / `loyalty_point_status == 1` (`FL:more_horizontal_section_widget.dart:60,75`) and referral sign-up when `ref_earning_status == "1"` (`FL:sign_up_widget.dart:272-273`); exchange rate and minimum points also come from `/config` (`FL:config_model.dart:296-305`). | No endpoint returns these flags. The only related signal is `landingpage.loyality_section` ('on'/'off', default on; `SS:ApiController.php:4897-4898,4907,4918`). Config contract is another domain's matrix. |
| E10 | Governance constraints on future Store Syria work | n/a | No edits under `packages/workdo/` (CI guard `.github/scripts/guard-no-workdo-changes.sh`); six money tables are parked behind GATE F (`.github/scripts/guard-gate-f-containment.sh`, `database/migrations/_gate_f_pending/README.md`); PRs touching `routes/`, `Middleware/`, `database/migrations/` need `SECURITY-DIFF-REVIEW: completed` (`.github/scripts/flag-sensitive-diff.sh`). All taken from `reader_existing_docs_digest.md` section 3 (C1, C4, C13) and spot-checked on disk. |

## 3. Summary table

| # | Flutter constant | Flutter call | Store Syria endpoint | Status |
|---|---|---|---|---|
| 1 | `supportTicketUri` | POST /api/v1/customer/support-ticket/create | POST /{storeSlug?}/store-ticket (web) | WEB_ONLY |
| 2 | `getSupportTicketUri` | GET /api/v1/customer/support-ticket/get | GET /{storeSlug?}/support-ticket (web HTML) | WEB_ONLY |
| 3 | `supportTicketConversationUri` | GET /api/v1/customer/support-ticket/conv/{ticketId} | GET /{storeSlug?}/reply-support-ticket/{id} (web, JSON {html}) | WEB_ONLY |
| 4 | `supportTicketReplyUri` | POST /api/v1/customer/support-ticket/reply/{ticketId} | POST /{storeSlug?}/support-ticket/{tid} (web) | WEB_ONLY |
| 5 | `closeSupportTicketUri` | GET /api/v1/customer/support-ticket/close/{ticketId} | NONE for customers (merchant only: POST /ticket-status-change/{id}, routes/web.php:1027) | MISSING |
| 6 | `messageUri` | GET /api/v1/customer/chat/get-messages/{type}/{id}?limit=30&offset={page} | NONE | MISSING |
| 7 | `chatInfoUri` | GET /api/v1/customer/chat/list/{type}?limit=10&offset={page} | NONE | MISSING |
| 8 | `searchChat` | GET /api/v1/customer/chat/search/{type}?search={text} | NONE | MISSING |
| 9 | `sendMessageUri` | POST /api/v1/customer/chat/send-message/{type} | NONE | MISSING |
| 10 | `seenMessageUri` | POST /api/v1/customer/chat/seen-message/{type} | NONE | MISSING |
| 11 | `walletTransactionUri` | GET /api/v1/customer/wallet/list?offset={page}&limit=10[&filter_by&start_date&end_date&transaction_types] | NONE (customer). Merchant-only lookalike: GET /api/admin/wallet/transactions | MISSING |
| 12 | `walletBonusList` | GET /api/v1/customer/wallet/bonus-list | NONE | MISSING |
| 13 | `loyaltyPointUri` | GET /api/v1/customer/loyalty/list?offset={page}&limit=10[&filter_by&start_date&end_date&transaction_types] | POST /api/{slug}/loyality-program-json | PARTIAL |
| 14 | `loyaltyPointConvert` | POST /api/v1/customer/loyalty/loyalty-exchange-currency | NONE | MISSING |
| 15 | `contactUsUri` | POST /api/v1/contact-us | POST /{storeSlug?}/contact/save (web) | WEB_ONLY |
| 16 | `businessPagesUri` | GET /api/v1/business-pages?type={default\|pages} | GET /{storeSlug?}/page/{page_slug} (web); also /privacy-policy, /about | WEB_ONLY |
| 17 | `referralAmountUri` | POST /api/v1/cart/get-referral-discount-redeem | NONE | MISSING |
| 18 | `addFundToWallet` | POST /api/v1/add-to-fund | NONE | MISSING |

## 4. Per-row detail

Conventions: "FL" = what the Flutter code sends and reads; "SS" = Store Syria. E-numbers refer to section 2. Fields are in the order requested by the brief.

### 1. `supportTicketUri` (WEB_ONLY)

- **Flutter call:** POST /api/v1/customer/support-ticket/create
- **Store Syria endpoint:** POST /{storeSlug?}/store-ticket (web)
- **Request format:** FL: multipart; fields type ('Website problem'|'Partner request'|'Complaint'|'Info Inquiry'), subject, description, priority ('urgent'|'high'|'medium'|'low'); files image[] forced to image/jpg. SS: form fields title*, description*, order_id?, attachments[].
- **Response envelope / shape:** FL: only HTTP 200 is read, body ignored; screen pops and list reloads. SS: 302 redirect back with flash 'Ticket successfully created.' (AccountProfileController.php:655); no JSON.
- **Authentication:** FL: Bearer header, applied by `sendMultipart(dioClient, request)` (`test/transport_guard_test.dart`). SS: web session guard `customers` (driver session, config/auth.php:43-46) behind EnsureCustomerAuthenticated (routes/customer.php:305-333, middleware :49-72); a Sanctum bearer is not read on the web group; CSRF applies (no exemption in bootstrap/app.php:56-86, INFERRED framework behaviour).
- **Pagination:** n/a
- **Error semantics:** FL: any non-200 just clears the loader, no message. SS: validation error -> redirect back with flash (:597); guest -> 302 to store login, or JSON 403 {status:false} for AJAX/Accept-JSON (EnsureCustomerAuthenticated.php:55-72); missing CSRF -> 419 (INFERRED).
- **Backend implementation (controller@method):** AccountProfileController@support_ticket_store (app/Http/Controllers/AccountProfileController.php:584-656); route routes/customer.php:322
- **Reusable service / model for a future adapter:** SupportTicket + SupportConversion models (store_id, customer_id); Utility::keyWiseUpload_file / updateStorageLimit for attachments; merchant reply logic SupportTicketController@conversion_store (:53-125).
- **Compatibility risks:** No type/priority/subject columns (support_tickets has ticket_id, order_id, customer_id, title, description, attachment, status: migration 2024_01_25_072330:15-24). status literal 'open' (:604) vs 'Open'/'In Progress'/'Solved'/'Closed' elsewhere. Attachments stored as a JSON string in one column. Governance: no edits under packages/workdo (.github/scripts/guard-no-workdo-changes.sh) so any API lives in app/.
- **Required future Store Syria development:** Host-app, bearer-bound JSON endpoint: create a ticket for the token principal, persist or map type+priority, return {id, ticket_id, status}, attachment count/size limits, unique ticket_id, throttle; ApiResponser envelope; 403 (not 401) for denials.
- **Evidence:** FL support_ticket_repository.dart:22-48; support_ticket_controller.dart:30-54; add_ticket_screen.dart:36-41,287-295. SS routes/customer.php:322; AccountProfileController.php:584-656; database/migrations/2024_01_25_072330_create_support_tickets_table.php:15-24; config/auth.php:43-46.
- **Note:** Label: CONFIRMED (code read) for routes, handler, schema; CSRF 419 is INFERRED (framework semantics, not executed). Feature label for the app: AWAITING_STORE_SYRIA (data model exists, API does not).

### 2. `getSupportTicketUri` (WEB_ONLY)

- **Flutter call:** GET /api/v1/customer/support-ticket/get
- **Store Syria endpoint:** GET /{storeSlug?}/support-ticket (web HTML)
- **Request format:** FL: no parameters. SS: store slug in path; `page` for the paginator.
- **Response envelope / shape:** FL: bare JSON array of {id, customer_id, subject, type, priority, description, reply, status, created_at, updated_at} (support_ticket_model.dart:47-58; response.data.forEach in support_ticket_controller.dart:62). SS: Blade view front_end.pages.support_ticket (HTML); row fields ticket_id, order_id, title, description, attachment(JSON string), status.
- **Authentication:** FL: Bearer via Dio. SS: declared OUTSIDE the EnsureCustomerAuthenticated group (routes/customer.php:303); handler lists the session customer's tickets, or an empty collection for a guest session (AccountProfileController.php:558-569). Session cookie only.
- **Pagination:** FL: none (single read). SS: paginate(10) by `page` (:561) rendered in HTML.
- **Error semantics:** FL: non-200 -> ApiChecker; 401 clears the stored session (api_error_handler.dart:51-60). SS: guest gets HTTP 200 HTML with an empty list.
- **Backend implementation (controller@method):** AccountProfileController@support_ticket (:558-569)
- **Reusable service / model for a future adapter:** SupportTicket query already scoped to customer_id (:561) and BelongsToStore; UserData/orderData relations.
- **Compatibility risks:** HTML only; no type, priority or reply fields (SupportTicket::$fillable lists `answer` but the table has no such column). Mixed-case status vocabulary. No unread or last-reply marker.
- **Required future Store Syria development:** Bearer-bound, store-scoped, paginated JSON list that includes status and last reply time; settle the status vocabulary; decide whether type/priority are kept.
- **Evidence:** FL support_ticket_repository.dart:50-58; support_ticket_controller.dart:56-68. SS routes/customer.php:303; AccountProfileController.php:558-569; app/Models/SupportTicket.php (fillable); migration 2024_01_25_072330:15-24.
- **Note:** Guest behaviour is deliberate and pinned by tests/Feature/Security/CustomerAccountBoundaryTest.php:178-180 (empty list for a guest).

### 3. `supportTicketConversationUri` (WEB_ONLY)

- **Flutter call:** GET /api/v1/customer/support-ticket/conv/{ticketId}
- **Store Syria endpoint:** GET /{storeSlug?}/reply-support-ticket/{id} (web, JSON {html})
- **Request format:** FL: ticket id in path. SS: id in path.
- **Response envelope / shape:** FL: bare array of {id, customer_message, admin_message, created_at, updated_at, attachment[], attachment_full_url[{key,path,status}], admin_id}; list is reversed in the controller; admin_id is .toString()'d so null becomes 'null' (support_reply_model.dart:23-41; controller :25-27). SS: JSON {html} (:758-759) containing the thread rendered from $ticket->conversions (reply_support_ticket.blade.php:38). Data: support_conversions(ticket_id, description, attachments JSON string, sender, customer_id, store_id).
- **Authentication:** FL: Bearer via Dio. SS: EnsureCustomerAuthenticated session (routes/customer.php:326).
- **Pagination:** n/a (whole thread).
- **Error semantics:** FL: non-200 -> ApiChecker. SS: unknown id -> redirect back with flash (:761); otherwise HTTP 200 {html}.
- **Backend implementation (controller@method):** AccountProfileController@reply_support_ticket (:754-763); model SupportTicket::conversions() / SupportConversion::replyBy()
- **Reusable service / model for a future adapter:** SupportConversion (sender 'user' = customer, else merchant user id: AccountProfileController.php:789; merchant side SupportTicketController.php:76, which can also store the customer's name as sender) gives the customer/admin split; replyBy() returns Customer or User.
- **Compatibility risks:** HTML payload not JSON. Attachments are relative paths in a JSON string, not {key,path,status} objects. replyBy() queries per message (N+1).
- **Required future Store Syria development:** JSON thread endpoint limited to the token principal's own tickets; map sender to customer_message/admin_message; return attachment objects the way the catalog images are shaped; stable ordering.
- **Evidence:** FL support_ticket_repository.dart:60-69; support_ticket_controller.dart:70-84; support_reply_model.dart:23-41. SS routes/customer.php:326; AccountProfileController.php:754-763; resources/views/front_end/pages/reply_support_ticket.blade.php:38; app/Models/SupportConversion.php; migration 2024_01_25_072513_create_support_conversions_table.php:15-24.
- **Note:** Mapping is mechanically possible once a JSON endpoint exists: sender == 'user' -> customer_message, otherwise admin_message with admin_id = sender.

### 4. `supportTicketReplyUri` (WEB_ONLY)

- **Flutter call:** POST /api/v1/customer/support-ticket/reply/{ticketId}
- **Store Syria endpoint:** POST /{storeSlug?}/support-ticket/{tid} (web)
- **Request format:** FL: multipart; field message, files image[] (image/jpg). SS: form reply_description*, reply_attachments[].
- **Response envelope / shape:** FL: only HTTP 200 is used, then the thread is re-fetched (support_ticket_controller.dart:91-92). SS: 302 redirect back with flash 'Reply added successfully' (:814).
- **Authentication:** FL: Bearer via `sendMultipart(dioClient, request)`. SS: EnsureCustomerAuthenticated session + CSRF (routes/customer.php:327).
- **Pagination:** n/a
- **Error semantics:** FL: non-200 ignored. SS: missing ticket/store -> redirect with flash error (:769,773); validation -> flash (:786).
- **Backend implementation (controller@method):** AccountProfileController@ticket_reply (:765-818)
- **Reusable service / model for a future adapter:** SupportConversion::create; Utility::keyWiseUpload_file for reply attachments.
- **Compatibility risks:** The reply creates a SupportConversion; ticket status handling on reply is a requirement of the new endpoint (status vocabulary: row 5). No notification to the merchant (no mail/FCM call in the handler).
- **Required future Store Syria development:** Bearer-bound JSON reply on the token principal's own tickets, explicit per-ticket status rules, attachment limits, and a merchant-side notification; keep sender='user' semantics so the admin console thread keeps working.
- **Evidence:** FL support_ticket_repository.dart:71-97; support_ticket_controller.dart:86-104. SS routes/customer.php:327; AccountProfileController.php:765-818.
- **Note:** Open security findings for this domain are referenced only in verdict item 3 (details withheld, D-023).

### 5. `closeSupportTicketUri` (MISSING)

- **Flutter call:** GET /api/v1/customer/support-ticket/close/{ticketId}
- **Store Syria endpoint:** NONE for customers (merchant only: POST /ticket-status-change/{id}, routes/web.php:1027)
- **Request format:** FL: id in path, no body. SS (merchant): POST id + status.
- **Response envelope / shape:** FL: only HTTP 200 used; list reloaded, snackbar 'ticket_closed_successfully' (support_ticket_controller.dart:106-120). SS (merchant): JSON {status:'success'|'error', message, ticket_status}.
- **Authentication:** FL: Bearer via Dio (a state-changing GET). SS: no customer route; the merchant route sits in the admin `auth` group (routes/web.php:1024-1027), handler SupportTicketController@ticket_status_change (:142-156).
- **Pagination:** n/a
- **Error semantics:** FL: non-200 -> ApiChecker. SS: n/a for customers.
- **Backend implementation (controller@method):** none for customers; merchant side SupportTicket::ticket_status_change (app/Models/SupportTicket.php) accepts only 'open', 'In Progress', 'Solved'
- **Reusable service / model for a future adapter:** SupportTicket::ticket_status_change() as the state-transition helper.
- **Compatibility risks:** Status vocabulary conflict: model allows Solved, the customer reply view tests `!= 'Closed'` (reply_support_ticket.blade.php:75), customer create writes 'open'. A customer close would need a decision on which value means closed.
- **Required future Store Syria development:** Customer-initiated close (POST, on the token principal's own tickets, idempotent) plus one agreed status vocabulary shared by merchant console, storefront and API.
- **Evidence:** FL support_ticket_repository.dart:99-108; support_ticket_controller.dart:106-120. SS routes/web.php:1024-1027; SupportTicketController.php:142-156; app/Models/SupportTicket.php; reply_support_ticket.blade.php:75.
- **Note:** No customer-side close exists even in the web storefront (routes/customer.php:303-333 list no close action).

### 6. `messageUri` (MISSING)

- **Flutter call:** GET /api/v1/customer/chat/get-messages/{type}/{id}?limit=30&offset={page}
- **Store Syria endpoint:** NONE
- **Request format:** FL: path type+id, query limit=30, offset (1-based page).
- **Response envelope / shape:** FL: {total_size, limit, offset, message:[{id, message, sent_by_customer, sent_by_seller, sent_by_admin, sent_by_delivery_man, seen_by_delivery_man, created_at, delivery_man{...}, seller_info{shops[...]}, attachment[{type,key,path,size}]}]} (message_model.dart:11-101; chat_controller.dart:188-222). SS: n/a.
- **Authentication:** FL: Bearer via Dio; {type} is 'seller' or 'delivery-man', {id} the counterpart id. SS: n/a. If built, the authorization requirements in section 7 (EN-04) apply.
- **Pagination:** FL: limit/offset (page index) with total_size. SS convention would be Laravel `page` with fixed page size.
- **Error semantics:** FL: non-200 -> ApiChecker; 401 signs the user out (api_error_handler.dart:51-60). SS: n/a.
- **Backend implementation (controller@method):** none: no chat/message model or controller (app/Models and app/Http/Controllers listings; routes/api.php full grep for chat|message|inbox)
- **Reusable service / model for a future adapter:** None for customers. Merchant-only: LynomiaChat inbox (session routes packages/workdo/LynomiaChat/src/routes/web.php:266-298) and server-to-server commerce API api/lynomia/commerce/v1 with a dedicated credential (:140-170). Identity: the Customer model (Sanctum tokenable); push: FirebaseNotificationService.
- **Compatibility risks:** No counterpart concepts: 'seller' (Store Syria has one merchant per store, no multi-vendor shop objects) and 'delivery-man' chat (DeliveryBoy exists, no messaging). The dashboard requests the chat list for BOTH types on every logged-in launch (dashboard_screen.dart:61-64), so the missing routes are hit at start-up (404/405, INFERRED). Wizzchat and Tawk.to are storefront script widgets driven by settings that no API returns (reader_engagement.md section 5).
- **Required future Store Syria development:** Product decision first (who answers: merchant app, Lynomia, WhatsApp). If native chat: thread/message tables (store_id, customer_id, counterpart role/id, body, attachments, seen flags), list/search/messages/send/seen endpoints, push on new message, retention and abuse controls; otherwise a read-only contact-channel setting (WhatsApp/Tawk) in an API response.
- **Evidence:** FL chat_repository.dart:43-53; chat_controller.dart:188-222; chat_model.dart:25-87; message_model.dart:11-101; dashboard_screen.dart:61-64. SS routes/api.php (grep: no chat route); config/chatify.php present but chatify absent from composer.json and unreferenced; routes/web.php:358-361 (Chatwoot retired); LynomiaChat routes web.php:103-170,266-298.
- **Note:** Chat family (rows 6-10) shares one finding: NONE. Wizzchat (packages/workdo/Wizzchat/src/routes/web.php) and TawktoMessenger routes are merchant settings forms only.

### 7. `chatInfoUri` (MISSING)

- **Flutter call:** GET /api/v1/customer/chat/list/{type}?limit=10&offset={page}
- **Store Syria endpoint:** NONE
- **Request format:** FL: path type, query limit=10, offset.
- **Response envelope / shape:** FL: {total_size, limit, offset, chat:[{id, user_id, seller_id, admin_id, delivery_man_id, message, sent_by_customer, sent_by_seller, sent_by_admin, sent_by_delivery_man, seen_by_customer, created_at, updated_at, seller_info{shops[{id,seller_id,name,address,contact,image,image_full_url,vacation_*,temporary_close,...}]}, delivery_man{id,f_name,l_name,image,phone,country_code}, unseen_message_count}]} (chat_model.dart:1-211).
- **Authentication:** FL: Bearer via Dio; type 'seller'|'delivery-man'. SS: n/a (see row 6).
- **Pagination:** FL: limit/offset (page index), total_size. SS: n/a.
- **Error semantics:** FL: non-200 -> ApiChecker. SS: n/a.
- **Backend implementation (controller@method):** none
- **Reusable service / model for a future adapter:** none (see row 6)
- **Compatibility risks:** Called twice on every logged-in dashboard open (types 0 and 1, dashboard_screen.dart:61-64) and again by the inbox screen (inbox_screen.dart:60-61). The response embeds multi-vendor shop objects (vacation_status, temporary_close) that Store Syria has no model for.
- **Required future Store Syria development:** As row 6; thread list with unseen counter per counterpart.
- **Evidence:** FL chat_repository.dart:21-30; chat_controller.dart:85-144; chat_model.dart; dashboard_screen.dart:61-64; inbox_screen.dart:60-61. SS routes/api.php (no route).

### 8. `searchChat` (MISSING)

- **Flutter call:** GET /api/v1/customer/chat/search/{type}?search={text}
- **Store Syria endpoint:** NONE
- **Request format:** FL: path type, query `search` (chat_repository.dart). A client input-handling note on this call is withheld from the public repository (D-023).
- **Response envelope / shape:** FL: bare JSON array of Chat objects (same item shape as row 7); the controller wraps it into a synthetic ChatModel(total_size:1, offset:'1') (chat_controller.dart:160-173).
- **Authentication:** FL: Bearer via Dio. SS: n/a.
- **Pagination:** none
- **Error semantics:** FL: non-200 -> ApiChecker. SS: n/a.
- **Backend implementation (controller@method):** none
- **Reusable service / model for a future adapter:** none
- **Compatibility risks:** Client-side fact: searchChat maps index 0 to 'seller' (chat_controller.dart:154) while getChatList/getMessageList/sendMessage map index 0 to 'delivery-man' (:105,197,233), so the legacy server's own `type` semantics for search are only observable on the legacy backend (UNKNOWN here).
- **Required future Store Syria development:** As row 6; search by counterpart name over the customer's threads.
- **Evidence:** FL chat_repository.dart:32-41; chat_controller.dart:146-184. SS routes/api.php (no route).

### 9. `sendMessageUri` (MISSING)

- **Flutter call:** POST /api/v1/customer/chat/send-message/{type}
- **Store Syria endpoint:** NONE
- **Request format:** FL: multipart; fields id (counterpart id), message; files media[] (images) and file[] (documents). Client limits in AppConstants: maxSizeOfASingleFile=10, maxLimitOfTotalFileSent=5, maxLimitOfFileSentINConversation=25 (units not stated; app_constants.dart:341-343).
- **Response envelope / shape:** FL: only HTTP 200 is read; the controller then reloads messages and chat list (chat_controller.dart:241-246).
- **Authentication:** FL: Bearer header applied by `sendMultipart(dioClient, request)` (`test/transport_guard_test.dart`). SS: n/a.
- **Pagination:** n/a
- **Error semantics:** FL: non-200 is returned to the caller and not parsed. SS: n/a.
- **Backend implementation (controller@method):** none
- **Reusable service / model for a future adapter:** Upload helpers Utility::keyWiseUpload_file / updateStorageLimit (used by tickets) are the nearest attachment pipeline.
- **Compatibility risks:** Outbound customer message with attachments needs moderation, size and type validation server-side; the app reads no response body (status code only), which hides failures.
- **Required future Store Syria development:** As row 6 plus attachment validation (type allow-list, size, virus/abuse policy) and a recipient authorisation rule.
- **Evidence:** FL chat_repository.dart:66-104; chat_controller.dart:224-257; app_constants.dart:341-343. SS routes/api.php (no route).

### 10. `seenMessageUri` (MISSING)

- **Flutter call:** POST /api/v1/customer/chat/seen-message/{type}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON {id}. The id is the seller id or the delivery-man id depending on the tab index (chat_controller.dart:259-263).
- **Response envelope / shape:** FL: only HTTP 200 checked; no state change on success (the reload is commented out, :266).
- **Authentication:** FL: Bearer via Dio. SS: n/a.
- **Pagination:** n/a
- **Error semantics:** FL: non-200 -> ApiChecker.
- **Backend implementation (controller@method):** none
- **Reusable service / model for a future adapter:** none
- **Compatibility risks:** The exact meaning of `id` (thread id vs counterpart id) is only observable on the legacy backend, which is in neither repository (UNKNOWN). Client pairs type 'delivery-man' with sellerId at index 0 (:262-263), which looks inverted.
- **Required future Store Syria development:** As row 6; mark-seen per thread of the token principal, idempotent.
- **Evidence:** FL chat_repository.dart:55-64; chat_controller.dart:259-273; chat_item_widget.dart:106; delivery_chat_item.dart:86. SS routes/api.php (no route).

### 11. `walletTransactionUri` (MISSING)

- **Flutter call:** GET /api/v1/customer/wallet/list?offset={page}&limit=10[&filter_by&start_date&end_date&transaction_types]
- **Store Syria endpoint:** NONE (customer). Merchant-only lookalike: GET /api/admin/wallet/transactions
- **Request format:** FL: query offset (1-based page), limit=10, optional filter_by ('all'|'debit'|'credit'), start_date/end_date formatted 'MM/dd/yyyy hh:mm:ss a', transaction_types as a JSON-encoded list string (wallet_repository.dart:27-42; date_converter.dart:231-232).
- **Response envelope / shape:** FL: {limit, offset, total_size, total_wallet_balance, filter_by, start_date, end_date, transaction_types[], wallet_transaction_list:[{id, user_id, transaction_id, credit, debit, admin_bonus, balance, transaction_type, reference, created_at, updated_at, payment_method}]}; credit/debit/admin_bonus/balance are .toDouble() with no null guard (wallet_transaction_model.dart:14-40,118-131). transaction_type values: add_fund_by_admin, loyalty_point, order_place, order_refund, added_via_payment_method, earned_by_referral, due_payment_for_order, return_order_amount_by_admin (app_constants.dart:354-363). SS merchant lookalike: {status:1, message, data:{store_id,...}} for a store ledger.
- **Authentication:** FL: Bearer via Dio. SS: no customer wallet route. The lookalike is a merchant token plus finance permission plus store ownership (StoreFinanceController.php:1164-1213, routes/api.php:379).
- **Pagination:** FL: limit/offset page index + total_size. SS merchant lookalike: paginate(per_page default 25), filters type/status/from_date/to_date (StoreFinanceController.php:1236-1284).
- **Error semantics:** FL: non-200 -> empty list + ApiChecker; 401 signs out. SS lookalike: 401/403 JSON with status 0.
- **Backend implementation (controller@method):** none for customers (no customer wallet model, table, column, route or controller: grep customer_wallet|CustomerWallet|wallet_balance = 0 hits over app/, packages/, routes/, database/)
- **Reusable service / model for a future adapter:** StoreWallet / StoreWalletTransaction (app/Models/StoreWallet.php, StoreWalletTransaction.php) as a ledger pattern only; OrderFinancialService credits the MERCHANT wallet on paid orders. Not reusable as customer balance.
- **Compatibility risks:** Mapping the merchant endpoint would leak or confuse merchant revenue with customer balance. store_wallets and store_wallet_transactions have no live migration (database/migrations/_gate_f_pending/README.md rows 1-2; CI guard blocks inventing the six money schemas, .github/scripts/guard-gate-f-containment.sh), so even the pattern is unverified against production. Profile also expects wallet_balance (profile_model.dart:57-58; customer_account matrix row 1). Wallet visibility is gated in the app by legacy /config wallet_status (more_horizontal_section_widget.dart:60), which Store Syria does not return.
- **Required future Store Syria development:** Customer wallet: balance + immutable ledger (credit/debit/admin_bonus/balance/type/reference/store_id/customer_id), transactional debit at order time, refund-to-wallet, list API with the filters above and total_wallet_balance, enable flag in a config response. Money tables need the C13 security-diff review and must not touch the six GATE F tables.
- **Evidence:** FL wallet_repository.dart:19-47; wallet_controller.dart:39-88; wallet_transaction_model.dart; wallet_screen.dart:49-57. SS routes/api.php:379-384; StoreFinanceController.php:1164-1284; app/Models/StoreWallet.php; app/Services/OrderFinancialService.php; database/migrations/_gate_f_pending/README.md.
- **Note:** Greps for 'wallet' across app/ show only merchant StoreWallet*, Paytm gateway and finance code; ApiController.php has zero wallet references.

### 12. `walletBonusList` (MISSING)

- **Flutter call:** GET /api/v1/customer/wallet/bonus-list
- **Store Syria endpoint:** NONE
- **Request format:** FL: no parameters.
- **Response envelope / shape:** FL: {bonus_list:[{id, title, description, bonus_type, bonus_amount, min_add_money_amount, max_bonus_amount, start_date_time, end_date_time, is_active, created_at, updated_at}]} (wallet_bonus_model.dart:6-60).
- **Authentication:** FL: Bearer via Dio; called when the wallet screen opens for a logged-in user (wallet_screen.dart:49-57). SS: n/a.
- **Pagination:** none
- **Error semantics:** FL: non-200 -> ApiChecker.
- **Backend implementation (controller@method):** none
- **Reusable service / model for a future adapter:** none (no add-fund bonus concept; Coupon and RewardClubPoint settings are unrelated discount/points rules)
- **Compatibility risks:** Depends entirely on a customer wallet and a top-up flow (rows 11 and 18). Bonus rules (type, min add, max bonus, schedule) have no analogue to copy.
- **Required future Store Syria development:** Only after the customer wallet: a bonus-rule table (type, amount, min, cap, window, active) and a read endpoint, plus bonus application at top-up time.
- **Evidence:** FL wallet_repository.dart:80-88; wallet_controller.dart:124-135; wallet_bonus_model.dart. SS routes/api.php (no route); grep app/ packages/ for add-fund bonus: none.

### 13. `loyaltyPointUri` (PARTIAL)

- **Flutter call:** GET /api/v1/customer/loyalty/list?offset={page}&limit=10[&filter_by&start_date&end_date&transaction_types]
- **Store Syria endpoint:** POST /api/{slug}/loyality-program-json
- **Request format:** FL: query as row 11; transaction_types from order_place, point_to_wallet, refund_order (app_constants.dart:348-352). SS: POST, no required body; `page` for the paginator; none of the FL filters are read.
- **Response envelope / shape:** FL: {limit, offset, total_size, filter_by, start_date, end_date, transaction_types, total_loyalty_point, loyalty_point_list:[{id, user_id, transaction_id, credit, debit, balance, reference, transaction_type, created_at, updated_at}]}; balance is mandatory (loyalty_point_model.dart:14-37,118-129). SS: {max_price, status, message, data:{<section_slug>:{<field_slug>:text}, point:'n.nn', reward_history:<paginator of orders rows incl. total_reward_points>}}.
- **Authentication:** FL: Bearer via Dio. SS: custom.auth (routes/api.php:114).
- **Pagination:** FL: limit/offset + total_size. SS: paginate(10) by `page` on reward_history.
- **Error semantics:** FL: non-200 -> empty list + ApiChecker. SS: HTTP 200 envelope; unknown slug -> status 0 'Store not found.'
- **Backend implementation (controller@method):** ApiController@loyality_program_json (app/Http/Controllers/Api/ApiController.php:6400-6445); copy via Utility::loyality_program_json (Utility.php:3303-3321)
- **Reusable service / model for a future adapter:** orders.reward_points (float 8,2; migration 2024_01_23_061635_create_orders_table.php:41); settings loyality_program_enabled / reward_point; RewardClubPoint ledger (reward_club_points, customers.total_club_point) is the only real points ledger.
- **Compatibility risks:** Earn-side only: no debit, balance or transaction_type, so point_to_wallet/refund_order cannot be expressed. Earning is hard-coded to 1 point per order (ApiController.php:3210,3247,7120,7175; PaymentService.php:2525,2607) and ignores the merchant reward_point setting (Utility::reward_point_count, Utility.php:2609-2615, has zero callers). The `point` total and `reward_history` of this read have an INFERRED functional issue (low severity; not executed): details withheld from the public repository (D-023).
- **Required future Store Syria development:** Decide the model (core orders.reward_points vs RewardClubPoint). Then: a ledger (credit/debit/balance/type/reference/store/customer), earning rules that honour the settings, a bearer-bound list API with filters and totals computed per customer and store (verified against staging, EN-02), and wire AddRewardClubPoint into API order paths if the addon is chosen (today it is dispatched only from web payment code).
- **Evidence:** FL loyalty_point_repository.dart:16-43; loyalty_point_controller.dart:32-79; loyalty_point_model.dart; loyalty_point_screen.dart:33-39. SS routes/api.php:114-115; ApiController.php:6400-6445; Utility.php:2609-2615,3303-3321; AddRewardClubPointLis.php:27-64; PaymentService.php:2958.
- **Note:** PARTIAL because a points-per-order read exists (design intent), but its output is unverified (an INFERRED functional issue, details withheld); do not treat the endpoint as usable without executing it against a staging database (not done here).

### 14. `loyaltyPointConvert` (MISSING)

- **Flutter call:** POST /api/v1/customer/loyalty/loyalty-exchange-currency
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON {point:int}; minimum points and exchange rate come from legacy /config (loyalty_point_minimum_point, loyalty_point_exchange_rate: config_model.dart:296-305; loyalty_point_converter_dialogue_widget.dart:32-37).
- **Response envelope / shape:** FL: only HTTP 200 matters (success snackbar); then profile and loyalty list reload (converter widget :217-226).
- **Authentication:** FL: Bearer via Dio. SS: n/a.
- **Pagination:** n/a
- **Error semantics:** FL: any non-200 -> generic 'point_converted_failed' snackbar (loyalty_point_controller.dart:94-97).
- **Backend implementation (controller@method):** none: nothing in the tree decrements orders.reward_points or customers.total_club_point (grep reward_points writes: earning only)
- **Reusable service / model for a future adapter:** RewardClubPointController@applyPoints (packages/workdo/RewardClubPoint/src/app/Http/Controllers/RewardClubPointController.php:74-98) computes a points-to-money quote but deducts nothing and is registered merchant-side (src/routes/web.php), so it is not available to the app.
- **Compatibility risks:** Conversion credits the customer wallet, so it is blocked on row 11. Redemption needs atomic debit + credit and idempotency.
- **Required future Store Syria development:** Server-side redemption: validate minimum, compute value from settings, atomically debit points and credit the wallet ledger, return the new balances; admin settings for rate/minimum.
- **Evidence:** FL loyalty_point_repository.dart:45-56; loyalty_point_controller.dart:81-100. SS RewardClubPointController.php:74-98; packages/workdo/RewardClubPoint/src/routes/web.php.

### 15. `contactUsUri` (WEB_ONLY)

- **Flutter call:** POST /api/v1/contact-us
- **Store Syria endpoint:** POST /{storeSlug?}/contact/save (web)
- **Request format:** FL: JSON {name, email, mobile_number, subject, message} (contact_us_repository.dart:15-21). SS: form first_name*, last_name*, email* (email), subject*, description?, contact? (HomeController.php:899-905); name must be split, mobile_number->contact, message->description.
- **Response envelope / shape:** FL: only HTTP 200 is read -> 'message_sent_successfully' snackbar (contact_us_controller.dart:22-28). SS: back()->with('success'|'error') redirect (HomeController.php:918,921); no JSON.
- **Authentication:** FL: Bearer header from Dio (Authorization is always sent). SS: public web route, no authentication, session + CSRF (routes/customer.php:80; not in the CSRF exemptions bootstrap/app.php:56-86, INFERRED framework behaviour).
- **Pagination:** n/a
- **Error semantics:** FL: non-200 -> ApiChecker. SS: failures answer with a redirect and flash; the unknown-slug case is noted in C2.
- **Backend implementation (controller@method):** HomeController@contactUsSave (app/Http/Controllers/HomeController.php:891-926); alt ContactController@store (:40-77) at POST contacts/{slug?} (routes/web.php:1283)
- **Reusable service / model for a future adapter:** Contact model + contacts table (app/Models/Contact.php; migration 2023_12_18_101425_create_contacts_table.php:15-23; store_id nullable index); admin list resource contacts (routes/web.php:1103).
- **Compatibility risks:** Redirect/flash response and CSRF make the route unusable from a token client. Rows land only in the admin table, no merchant notification in the handler. ContactController@store requires contact+description while contactUsSave does not (two validators for one table).
- **Required future Store Syria development:** Public JSON endpoint under the API group (no bearer required; abuse-control design per EN-06), field mapping name/mobile_number, store resolution by slug, merchant notification; expose store contact details deliberately.
- **Evidence:** FL contact_us_repository.dart:13-26; contact_us_controller.dart:17-36; contact_us_screen.dart:231-244. SS routes/customer.php:80,90; HomeController.php:881-926; ContactController.php:40-77; routes/web.php:1103,1283; app/Models/Contact.php.
- **Note:** extra-url returns contact_us => url('contact-us') with no store slug (ApiController.php:6392), so even that hint points at a slug-less URL.

### 16. `businessPagesUri` (WEB_ONLY)

- **Flutter call:** GET /api/v1/business-pages?type={default|pages}
- **Store Syria endpoint:** GET /{storeSlug?}/page/{page_slug} (web); also /privacy-policy, /about
- **Request format:** FL: query type=default (fixed legal pages) or type=pages (custom pages). SS: slug in path.
- **Response envelope / shape:** FL: bare array of {id, title, slug, description (HTML), status, default_status, created_at, updated_at, banner_full_url{key,path,status}, banner{...}} (business_pages_model.dart:25-39); UI looks up slugs terms-and-conditions, privacy-policy, refund-policy, return-policy, cancellation-policy, shipping-policy, about-us (more_screen_view.dart:354-466); rendered with flutter_widget_from_html_core (html_screen_view.dart:6). SS: Blade HTML; data row pages(page_name, page_slug, page_content, page_meta_*, page_status 1=publish, is_default, store_id).
- **Authentication:** FL: Bearer via Dio, but called at every dashboard start for guests too (dashboard_screen.dart:57-60). SS: public web routes under ActiveTheme/themelanguage, no auth (routes/customer.php:55,93,95).
- **Pagination:** none
- **Error semantics:** FL: non-200 -> ApiChecker; result cached in memory + SharedPreferences (dio_client.dart:125,171-200). SS: unknown page -> abort(404) HTML.
- **Backend implementation (controller@method):** HomeController@customPage, @privacy_page (:966-973); about = static view (routes/customer.php:55); extra_url (ApiController.php:6381-6398) is the only link-ish API
- **Reusable service / model for a future adapter:** Page model (app/Models/Page.php) + PageController admin CRUD (routes/web.php:868); privacy text comes from per-theme JSON (themes/*/theme_json/privacy-policy.json via themeSettings privacy_policy_repeater); Blog and Faq models are sibling content (web only).
- **Compatibility risks:** page_content is raw merchant HTML, so the client must treat it as untrusted. Privacy policy lives in theme settings, terms/refund/return/cancellation/shipping have no dedicated source or route (extra-url's terms and return-policy URLs have no matching route in routes/*.php, INFERRED dead links), and the 'about' page is static. No banner field. Meaning of is_default is UNKNOWN. extra-url also ships vendor social URLs (rajodiyainfo, workdo.io, :6393-6396).
- **Required future Store Syria development:** Public JSON list/detail under the API group, store-scoped by slug, mapping page_name->title, page_slug->slug, page_content->description, page_status->status, is_default->default_status; decide the canonical source for legal pages (pages table vs theme JSON); sanitise or declare HTML policy; remove vendor URLs from extra-url.
- **Evidence:** FL splash_repository.dart:23-32; splash_controller.dart:286-307; business_pages_model.dart; dashboard_screen.dart:57-60; more_screen_view.dart:354-466. SS routes/customer.php:55,93,95; HomeController.php:966-973; app/Models/Page.php; migration 2023_12_18_101105_create_pages_table.php:15-24; ApiController.php:6381-6398.
- **Note:** Data model fits the Flutter shape closely; what is missing is purely the API surface.

### 17. `referralAmountUri` (MISSING)

- **Flutter call:** POST /api/v1/cart/get-referral-discount-redeem
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON {coupon_discount: '0' or the formatted coupon amount string, guest_id} (checkout_repository.dart:182-187).
- **Response envelope / shape:** FL: {amount} parsed with double.tryParse into ReferralAmount (cart_model.dart:344-358); shown as a discount line when > 0 (checkout_screen.dart:515-566).
- **Authentication:** FL: Bearer via Dio (guest_id also sent). SS: n/a.
- **Pagination:** n/a
- **Error semantics:** FL: non-200 -> ApiChecker (checkout_controller.dart:801-808).
- **Backend implementation (controller@method):** none (same finding as matrix_cart_coupon_shipping.md row 8)
- **Reusable service / model for a future adapter:** ProductAffiliate: AffiliateSetting / AffiliateTransaction, customers.affiliate_code / used_affiliate_code / commission_amount, Utility::affiliateTransaction (Utility.php:3461-3491). RewardClubPointController@applyPoints as a points-to-discount quote.
- **Compatibility risks:** Requested when checkout opens and after every coupon apply/remove (checkout_screen.dart:88; coupon_controller.dart:31,62), so the missing route is on the checkout path. ProductAffiliate pays the REFERRER a commission on the referee's first paid order and only from web payment paths (callers PaymentService.php:2946, PaymentController.php:2726,3820 etc.; ApiController has none); it gives the referee no discount. API register accepts no referral code (AuthController has no ref handling; the web register reads ref_code, CustomerLoginController.php:723). The Flutter FCM handler also expects a 'referral_code_used' push (notification_helper.dart:111-114).
- **Required future Store Syria development:** Product decision first: does Store Syria want a referral discount? If yes: referral code on API register, a quote endpoint returning the redeemable amount for the cart, redemption at order time with a ledger, and wiring Utility::affiliateTransaction (or a replacement) into API order paths.
- **Evidence:** FL checkout_repository.dart:179-192; checkout_controller.dart:794-810; cart_model.dart:344-358; checkout_screen.dart:88,515-566; coupon_controller.dart:31,62. SS packages/workdo/ProductAffiliate/src/routes/web.php:14-24; Utility.php:3461-3491; app/Models/Customer.php:52-54; packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033433_add_affiliate_code_to_customers_table.php.
- **Note:** Cross-reference: matrix_cart_coupon_shipping.md row 8 reaches the same status; dedupe by constant name when merging.

### 18. `addFundToWallet` (MISSING)

- **Flutter call:** POST /api/v1/add-to-fund
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON {payment_platform:'app', payment_method, payment_request_from:'app', amount, current_currency_code} (wallet_repository.dart:59-78).
- **Response envelope / shape:** FL: HTTP 200 with data['redirect_link'] opens a payment WebView; HTTP 202 with minimum_amount/maximum_amount shows a warning; anything else -> ApiChecker (wallet_controller.dart:100-122).
- **Authentication:** FL: Bearer via Dio. SS: n/a. /api/admin/wallet/add-balance credits a MERCHANT store wallet (routes/api.php:380; StoreFinanceController.php:1348), not a customer top-up.
- **Pagination:** n/a
- **Error semantics:** FL: 202 is used as a business-rule signal, which an HTTP-200 envelope backend would not emit.
- **Backend implementation (controller@method):** none (same finding as matrix_checkout_order_payment.md row 18)
- **Reusable service / model for a future adapter:** PaymentService / gateway controllers for payments (web), StoreWallet ledger pattern.
- **Compatibility risks:** Needs a customer balance first (row 11). Gateway flows are web redirects with CSRF/session. Merchant wallet tables lack migrations.
- **Required future Store Syria development:** After the customer wallet: top-up initiation API (min/max rules, gateway choice, redirect URL), server-confirmed credit on webhook, idempotency.
- **Evidence:** FL wallet_repository.dart:59-78; wallet_controller.dart:100-122. SS routes/api.php:379-384; StoreFinanceController.php:1348.
- **Note:** Included under the wallet cluster (judged); the checkout matrix lists the same constant.

## 5. Existing Store Syria endpoints near this domain that no Flutter constant here calls

Kept so no existing capability is lost from view. None is a drop-in for a row above.

| Store Syria endpoint | Handler | What it does | Owner matrix |
|---|---|---|---|
| `POST /api/{slug}/loyality-reward` (`routes/api.php:115`) | `ApiController@loyality_reward` | Returns a points total (`{point}`); no Flutter constant calls it. The adapter should target `loyality-program-json` (row 13). | engagement (this file) |
| `POST /api/{slug}/extra-url` (`:113`) | `ApiController@extra_url` (`:6381-6398`) | `{terms, contact_us, return_policy}` slug-less host URLs (no matching `terms`/`return-policy` route found) plus hard-coded vendor Instagram, YouTube, Messenger and Twitter URLs (`rajodiyainfo`, `workdo.io`). | engagement (row 15, 16 notes) |
| `POST /api/{slug}/subscribe` (`:126`) | `ApiController@subscribe` (`:6631-6662`) | Newsletter; `email` validated `unique:newsletters` globally (one email, one store); guests stored with `customer_id '0'`. No Flutter constant. | none |
| `POST /api/{slug}/notify_user` (`:116`) | `ApiController@notify_user` | Back-in-stock subscription keyed to merchant `users` (`notify_users.user_id` FK to `users`). | customer_account row 21 |
| `POST /api/{slug}/product-rating`, `add-review`, `random_review` (`:67,128,68`) | `ApiController` (`:4804-4861`, `:6696-6731`, `:4863-4879`) | Reviews on `testimonials` (store ratings and review submission). | catalog |
| `POST /api/{slug}/landingpage` (`:56`) | `ApiController@landingpage` (`:4881-4918`) | Carries `loyality_section` on/off and store-scoped testimonials. | platform/theme matrix |
| `POST /api/{slug}/payment-list` (`:90`) | `ApiController@payment_list` | Store payment options, including the WhatsApp and Telegram order hand-off entries. | checkout |
| `GET /api/admin/notification` (`:171`), `POST /api/admin/store/fcm-token` (`:165-168`), courier `register-device` and `notifications*` (`:346-349`) | `DashboardController@noti`, `ApiController@saveStoreFcmToken`, `DeliveryBoyNotificationController` | Merchant and courier push only (`reader_engagement.md` section 2). | customer_account rows 24-25 |
| `POST /api/admin/loyalitysetting`, `GET /api/admin/getloyalitysetting` (`:309-310`) | `DashboardController` (`:3339-3402`) | Merchant toggles `loyality_program_enabled` and sets `reward_point` (which no earning code reads). | none |
| `GET /api/admin/wallet/transactions`, `POST wallet/add-balance`, `POST wallet/deduct-balance` (`:379-384`) | `StoreFinanceController` (`:1164,1348,1491`) | Merchant store wallet only; finance permission plus store ownership. | rows 11, 18 |
| Web only, no Flutter constant here: `GET {slug}/reward-list` (`routes/customer.php:315`), `POST {slug}/apply-points` (RewardClubPoint, registered merchant-side), `blog`/`article`/`faq` (`:54,56,81`), product questions (`:193-195`), product enquiry and compare addons | `AccountProfileController`, `HomeController`, addons | Reward history page, club-point quote, blog and FAQ content, Q&A. | reader_engagement.md sections 3, 8, 9 |

## 6. Reusable Store Syria assets (for a future adapter, even where no API exists)

| Asset | Where | What it offers | Caveat |
|---|---|---|---|
| `SupportTicket`, `SupportConversion` | `SS:app/Models/SupportTicket.php`, `SupportConversion.php` | store- and customer-keyed tickets and thread with `sender` ('user' = customer, else merchant user id), `conversions()`, `replyBy()`, `ticket_status_change()` | status vocabulary mixed ('open', 'In Progress', 'Solved', 'Closed'); no type/priority columns; store-keyed |
| Ticket upload pipeline | `Utility::keyWiseUpload_file`, `Utility::updateStorageLimit` (used at `AccountProfileController.php:617,622`) | attachment storage per store with quota accounting | storage quota is the merchant's; attachment limits are a requirement of the new endpoint |
| Merchant ticket console | `SupportTicketController` (`:53-125` reply, `:142-156` status), `SupportTicketDataTable` | merchant-side reply and status flow the customer API must stay compatible with | permission-gated web UI |
| `Contact` | `SS:app/Models/Contact.php`, `contacts` table | store-keyed contact messages, admin list | no merchant notification |
| `Page` | `SS:app/Models/Page.php`, `pages` table, `PageController` | store-keyed CMS pages with slug, content, status, `is_default` | raw HTML; privacy text lives in theme JSON instead |
| `Utility::loyality_program_json` + `theme_json/loyality_program.json` | `SS:app/Models/Utility.php:3303-3321` | editable program copy per store (`app_settings.page_name='loyality_program'`) | content only, no balances |
| `orders.reward_points` | `SS:database/migrations/2024_01_23_061635_create_orders_table.php:41` | per-order points (currently constant 1) | no ledger |
| `RewardClubPoint` | `SS:packages/workdo/RewardClubPoint/` (`reward_club_points`, `customers.total_club_point`, `AddRewardClubPointLis`) | a real points ledger with earn and used points and a points-to-price quote | dispatched only from web payment code, never from `ApiController`; its routes are registered merchant-side |
| `ProductAffiliate` | `SS:packages/workdo/ProductAffiliate/`, `Utility::affiliateTransaction` (`Utility.php:3461-3491`), `customers.affiliate_code/used_affiliate_code/commission_amount` | referrer commission accrual and payout requests | referrer-side only, first order only, web payment paths only |
| `StoreWallet`, `StoreWalletTransaction`, `OrderFinancialService` | `SS:app/Models/`, `app/Services/OrderFinancialService.php` | ledger and crediting pattern for the merchant | merchant money; tables have no live migration |
| `FirebaseNotificationService`, `StoreNotificationService`, `DeliveryBoyNotificationService` | `SS:app/Services/` | FCM HTTP v1 send-to-token and notification-row pattern | merchant and courier Firebase projects only; no customer channel (`reader_engagement.md` section 2.3) |
| Customer Sanctum tokenable | `SS:app/Models/Customer.php` | the identity (token principal) a chat or ticket API binds to | binding rules are requirements of the new endpoints (EN-04) |

## 7. Consolidated future Store Syria development for `engagement` (candidates for `BACKEND-GAP-REGISTER.md`; none is done or started)

All work belongs in the host app (E10). Order is by risk, not by effort.

**P0: correctness and security before anything is exposed**
- EN-01 Resolve the open findings recorded for this domain's web handlers (details withheld, D-023) before any API reuses them.
- EN-02 Resolve the open findings on the loyalty endpoints (details withheld, D-023) and verify `loyality-program-json` against a staging database before the adapter relies on it (row 13).
- EN-03 Resolve the open finding on public page handling (details withheld, D-023) and decide store scoping for `Page` (row 16).
- EN-04 For every new endpoint: ApiResponser envelope, 403 for authorization denials, 401 only for credentials, logging/privacy requirements (E5, E8).

**P1: functional gaps, in the order the app reaches them**
- EN-05 Business pages API (list by type/default flag, store-scoped, sanitised or declared HTML) (row 16). Smallest, and it is called at every launch.
- EN-06 Contact-us JSON endpoint (public, merchant notification, correct field mapping, abuse-control design decision) (row 15).
- EN-07 Support-ticket API: create, list, thread, reply, close, scoped to the token principal's own tickets, type/priority decision, one status vocabulary, attachment limits (rows 1-5).
- EN-08 Loyalty: choose core `orders.reward_points` or RewardClubPoint; ledger, earning rules honouring settings, list API with filters, redemption (rows 13-14).
- EN-09 Customer wallet: balance, immutable ledger, order-time debit, refunds to wallet, list API, bonus rules, top-up initiation and confirmation (rows 11, 12, 18); also unlocks `walletPayment` and `duePaymentByWallet` in the checkout matrix. New money tables need the security-diff review and must not touch the six GATE F tables.
- EN-10 Referral: product decision, then code on register, quote endpoint, redemption and order-path wiring (row 17).

**P2: decisions and larger features**
- EN-11 Chat: decide the product (native chat vs Lynomia/WhatsApp/Tawk contact channel; courier chat or not); if native, thread/message tables, five endpoints, push on new message (rows 6-10).
- EN-12 A config/capability response that exposes wallet, loyalty, referral, chat, ticket and contact enablement flags (E9).
- EN-13 Customer notification channel (shared with `matrix_customer_account.md` rows 24-25): ticket replies, chat messages and wallet events all need it.

## 8. UNKNOWN / not verified

1. Production state of the database: whether `support_tickets`, `support_conversions`, `contacts`, `pages`, `reward_club_points` match the migrations, and whether the merchant wallet tables exist (no dump available; `_gate_f_pending/README.md`).
2. Runtime behaviour of `loyality-program-json` (the functional issue noted in row 13 is deduced, not executed).
3. Production values of the tenancy configuration (UNKNOWN; details withheld, D-023).
4. Whether the RewardClubPoint, ProductAffiliate, Wizzchat, TawktoMessenger and LynomiaChat addons are active for a given store (per-owner plan `modules` CSV, `reader_tenancy_store_identity.md` section 0 item 6).
5. The legacy server's semantics for the chat `{type}` and `id` parameters and for ticket `type`/`priority` values: the legacy 6Valley backend is in neither repository.
6. Whether any theme overrides the contact page, ticket list or page rendering in a way that bypasses the handlers read here (themes under `themes/*` were not diffed).
7. Meaning of `pages.is_default` (no reader found; no code branches on it in the files read).
8. CSRF behaviour (419) and the exact effect of web-group middleware on `contact/save` and the ticket POSTs were deduced from `bootstrap/app.php` and framework defaults, not executed.
9. Drift: `git fetch` was not run, so any Store Syria change after `1eebc721` is not reflected.

## 9. Verification log

- Read-only tools only: Read, Grep, `sed`/`awk` on both repositories; `git rev-parse HEAD` on repo B returned `1eebc721463c85aaf527ff7f669371e9fa1d050f`. No `git fetch`, no `git status` (it can refresh the index), no artisan, no composer, no network call, no Flutter command.
- Repo B was not modified; nothing was staged or created there. Repo A was not modified. Environment files were not opened. Outputs written only under `scratchpad/storesyria/` (`matrix_engagement.md` and the `_mx_en_*` helper files).
- Greps used as absence evidence: `routes/api.php` for `chat|ticket|contact|wallet|loyal|page|blog|faq|referr|reward|notif|support|message|inbox|fund|policy|terms`; `app routes packages database config` for `wallet`; `customer_wallet|CustomerWallet|wallet_balance`; `referr` over `app routes database packages/workdo/ProductAffiliate`; `affiliateTransaction` callers; `AddRewardClubPoint` and `PaymentService` references inside `ApiController.php` (none); `chatify` in `composer.json` and `app routes bootstrap` (none); `reward_point_count` callers (definition only); `SupportTicket|SupportConversion|Contact::` in `app/Providers`, `app/Observers`, `app/Listeners` (none).
- Reader claims re-checked against code; where their line numbers differed I used the verified ones (loyalty routes are `routes/api.php:114-115` where `reader_engagement.md` cites 115-116; admin loyalty settings routes are `:309-310` where it cites 316-317; the `customers` guard is `config/auth.php:43-46`).

## 10. Evidence index

- Flutter: `lib/utill/app_constants.dart:100-137,165-168,204,230-236,256-257,341-363`; repositories `lib/features/{chat,support,contact_us,wallet,loyaltyPoint,splash,checkout}/domain/repositor*/*.dart`; controllers `lib/features/{chat,support,contact_us,wallet,loyaltyPoint,splash,checkout,coupon}/controllers/*.dart`; models `lib/features/{chat,support,wallet,loyaltyPoint,splash,cart}/domain/models/*.dart`; screens `dashboard_screen.dart:57-64`, `wallet_screen.dart:49-57`, `loyalty_point_screen.dart:33-39`, `add_ticket_screen.dart:36-41,287-295`, `contact_us_screen.dart:231-244`, `checkout_screen.dart:88,515-566`, `more_screen_view.dart:354-466`; `lib/data/datasource/remote/dio/dio_client.dart:62-70,121-200`; `lib/data/datasource/remote/exception/api_error_handler.dart:51-60`; `lib/push_notification/notification_helper.dart:111-114`; `test/goldens/legacy_endpoints.txt`.
- Store Syria: `routes/api.php:56,113-116,126,165-171,309-310,346-349,379-384`; `routes/customer.php:54-56,80,90,93,95,193-195,299-333`; `routes/web.php:358-361,868,1024-1027,1103,1283,1313`; `app/Http/Controllers/Api/ApiController.php:3210,3247,4804-4918,6381-6453,6490-6537,6631-6662,7120,7175`; `app/Http/Controllers/AccountProfileController.php:513-530,558-818`; `app/Http/Controllers/HomeController.php:526-584,881-926,966-973,1704-1715`; `app/Http/Controllers/{SupportTicketController,ContactController,StoreFinanceController,PageController}.php`; `app/Http/Controllers/Api/DashboardController.php:590,3339-3402`; `app/Http/Middleware/{CustomAuth,APILog,EnsureCustomerAuthenticated}.php`; `app/Traits/ApiResponser.php:26-65`; `app/Models/{SupportTicket,SupportConversion,Contact,Page,Customer,StoreWallet,StoreWalletTransaction}.php`; `app/Models/Utility.php:2609-2615,3303-3321,3461-3491`; `app/Services/{PaymentService,OrderFinancialService}.php`; `packages/workdo/{RewardClubPoint,ProductAffiliate,LynomiaChat,Wizzchat,TawktoMessenger}/src/routes/web.php`; `packages/workdo/RewardClubPoint/src/app/{Http/Controllers/RewardClubPointController.php,Listeners/AddRewardClubPointLis.php}`; `config/{auth,database,tenancy}.php`; `bootstrap/app.php:56-86`; `database/migrations/{2023_12_18_101105_create_pages_table,2023_12_18_101425_create_contacts_table,2024_01_23_061635_create_orders_table,2024_01_25_072330_create_support_tickets_table,2024_01_25_072513_create_support_conversions_table}.php`; `database/migrations/_gate_f_pending/README.md`; `tests/Feature/Security/CustomerAccountBoundaryTest.php:178-180`; `.github/scripts/{guard-no-workdo-changes,guard-gate-f-containment,flag-sensitive-diff}.sh`; `resources/views/front_end/pages/{page,privacy-policy,reply_support_ticket}.blade.php`.
- Sibling reports: `reader_engagement.md` (sections 0-18), `reader_api_surface_auth.md` (sections 0-7), `reader_tenancy_store_identity.md` (section 0), `reader_existing_docs_digest.md` (section 3, C1/C4/C8/C13), `matrix_customer_account.md` (rows 21-25, section 2), `matrix_cart_coupon_shipping.md` (row 8), `matrix_checkout_order_payment.md` (rows 11, 18, 26).

## Skeptic review (independent)

- Reviewer pass: independent skeptic, 2026-10-21. Repo B `git rev-parse HEAD` re-confirmed as `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only). Repo A read only. Neither repository was modified. The only code executed was an isolated PHP 8.3.6 snippet at `scratchpad/storesyria/skeptic_php/engagement_check.php` that tests language semantics only (no repository code, no `vendor/`). Environment files were not opened; no secret values appear below.
- Method: tried to refute each claim by (a) re-reading the Store Syria route, middleware and handler at the cited lines, (b) re-reading the Flutter constant, repository method (verb, path, query/body, headers) and the response parser, (c) hunting for a Store Syria route, addon module or helper that would turn a MISSING or WEB_ONLY row into an EXISTS_* row, and (d) checking that every "reusable" class or method named actually exists.
- Evidence labels as above: CONFIRMED (read at the commit), INFERRED, UNKNOWN. A "language-level" note means the PHP semantics were run in isolation.

### S0. Verdict

- **All 18 row statuses are upheld** (0 EXISTS_*, 1 PARTIAL, 11 MISSING, 6 WEB_ONLY; I recounted the summary table and the golden file lines). I found no route in `routes/api.php`, no `packages/workdo/*/src/routes/api.php` (all are scaffold stubs, see C10), and no helper that gives the Flutter app a callable equivalent for any row.
- **Overall: MINOR_CORRECTIONS.** There is one material factual error (C1: the matrix says no code redeems loyalty points, but the web checkout does) and several smaller ones (C2 to C12). None changes a row status; C1 changes how gap EN-08 (and the "only real ledger" caveat) must be worded.
- Depth: rows 1 to 5 and 13 to 18 were verified against both repositories line by line (route, middleware, handler, response, Flutter call). Rows 6 to 12 are absence claims; I re-ran the absence search from a different angle (full route URI list, addon route files, WorkDo module list, `wallet` grep over `app packages routes database config`) and verified the Flutter side line by line.

### S1. What was re-verified and held (CONFIRMED)

| # | Claim re-checked | Result and evidence |
|---|---|---|
| V1 | Row 1: `POST {storeSlug?}/store-ticket` is a web route inside the `EnsureCustomerAuthenticated` group, handler `support_ticket_store`, fields `title`, `description`, `order_id`, `attachments[]`, flash text, generated `ticket_id`, status literal `'open'` | `routes/customer.php:305,322`; `AccountProfileController.php:584-656` (validator :588-598, `'open'` :604, flash :655). CONFIRMED |
| V2 | Row 1/4: Flutter create and reply are multipart (sent through `sendMultipart`), bearer header, `image[]` forced to `image/jpg`, fields `type/subject/description/priority` and `message`; enums `Website problem`, `Partner request`, `Complaint`, `Info Inquiry`; priorities `urgent/high/medium/low`; only `statusCode == 200` read | `support_ticket_repository.dart:22-48,71-97`; `support_ticket_controller.dart:30-54,86-104,122`; `add_ticket_screen.dart:37-40`. CONFIRMED |
| V3 | Row 2: `GET {storeSlug?}/support-ticket` is declared OUTSIDE the gate, lists `SupportTicket::where('customer_id', ...)->paginate(10)`, empty collection for a guest, returns a Blade view | `routes/customer.php:303`; `AccountProfileController.php:558-569` (query is on :562, not :561, see C12); test pin `CustomerAccountBoundaryTest.php:178-180`. CONFIRMED |
| V4 | Row 2/3: Flutter reads a bare array and a bare array; `SupportTicketModel` and `SupportReplyModel` field sets; `admin_id.toString()` | `support_ticket_controller.dart:56-84`; `support_ticket_model.dart:47-58`; `support_reply_model.dart:23-41`. CONFIRMED |
| V5 | Row 3: `GET reply-support-ticket/{id}` is gated, answers JSON `{html}`; thread rendered from `$ticket->conversions`; `replyBy()` is per message | `routes/customer.php:326`; `AccountProfileController.php:754-763`; `reply_support_ticket.blade.php:38`; `SupportConversion.php` (`replyBy`). CONFIRMED |
| V6 | Row 4: `POST support-ticket/{tid}` has sender `'user'` (:789), customer id from the customers guard (:808), no mail/FCM call | `routes/customer.php:327`; `AccountProfileController.php:765-818`. CONFIRMED |
| V7 | verdict item 3: withheld (D-023) | withheld (D-023) |
| V8 | Row 5: no customer close route anywhere; merchant `POST ticket-status-change/{id}` sits in the `auth/xss/setlocate/verified` group; the model helper accepts only `open`, `In Progress`, `Solved`; views test `!= 'Closed'` and nothing can set `Closed` | `routes/customer.php:303-333` (no close action); `routes/web.php:400,1027`; `SupportTicketController.php:142-157`; `SupportTicket.php` (`ticket_status_change`); `reply_support_ticket.blade.php:75`; `resources/views/support/edit.blade.php:21-39,125`. CONFIRMED |
| V9 | Rows 6-10 Flutter side: verbs, paths, query strings, JSON body `{id}`, multipart `media[]`/`file[]` sent through `sendMultipart`, and the inverted index-to-type mapping | `chat_repository.dart:21-104` (GET list/search/messages with `limit=10`/`limit=30`, POST seen with `{id}`, multipart send); `chat_controller.dart:105,154,197,233,263`; `app_constants.dart:133-137`. CONFIRMED |
| V10 | Rows 6-10 Store Syria side: no chat, message or inbox route in `routes/api.php`; LynomiaChat is a merchant inbox plus HMAC/credential-based server-to-server API; Wizzchat and Tawk.to routes are merchant settings POSTs | `routes/api.php` (full URI list reviewed, nothing chat-like); `LynomiaChat/src/routes/web.php:103,123,140-170,172,266-298`; `Wizzchat/src/routes/web.php`; `TawktoMessenger/src/routes/web.php`. CONFIRMED |
| V11 | Rows 11/12: no customer wallet. `wallet` appears only in merchant `StoreWallet*`, Paytm gateway, finance and observer comments; `customers` migrations have no balance column; the merchant lookalike requires a finance permission and store ownership | `grep -rli wallet app packages routes database config` file list (merchant and gateway files only); `routes/api.php:379-384`; `StoreFinanceController.php:1164,1182-1204,1348,1491`. CONFIRMED |
| V12 | Rows 11/12/18 Flutter side: GET list with `offset/limit` and optional filters, POST `add-to-fund` payload, GET `bonus-list`, 200 vs 202 handling, parse of `total_wallet_balance` and unguarded `.toDouble()` | `wallet_repository.dart:19-88`; `wallet_controller.dart:100-135`; `wallet_transaction_model.dart:28-36,122-125`. CONFIRMED |
| V13 | Row 13: `POST {slug}/loyality-program-json` under `custom.auth`+`APILog` (`routes/api.php:114`); handler `ApiController.php:6400-6445`; copy via `Utility::loyality_program_json` (`Utility.php:3303-3321`); `reward_point_count` has zero callers (`Utility.php:2609`) | CONFIRMED code. The functional issue noted in row 13 stays INFERRED (not executed against a database); details withheld (D-023) |
| V14 | Row 13: earning is a literal `1` per order | `ApiController.php:3210,3247,7120,7175`; `PaymentService.php:2525,2607`. CONFIRMED |
| V15 | withheld (D-023) | withheld (D-023) |
| V16 | Rows 13/14 Flutter side: GET `customer/loyalty/list` with the same filters, POST `{point}` for conversion; `total_loyalty_point` and mandatory `balance` | `loyalty_point_repository.dart:16-56`; `loyalty_point_model.dart:28-33,124`; `app_constants.dart:348-352`. CONFIRMED |
| V17 | Row 14: `apply-points` is registered merchant-side and only returns a quote | `RewardClubPoint/src/routes/web.php`; `RewardClubPointController.php:74-97`. CONFIRMED (but see C1: redemption does exist elsewhere) |
| V18 | Row 15: `POST {storeSlug?}/contact/save` (public, web, CSRF not exempt), validator, table columns, alternative `ContactController@store`; Flutter sends JSON `name/email/mobile_number/subject/message` | `routes/customer.php:80`; `HomeController.php:891-923`; `ContactController.php:40-77`; `routes/web.php:1103,1283`; `Contact.php`; migration `2023_12_18_101425`; `bootstrap/app.php:56-86` (no contact exemption); `contact_us_repository.dart:13-26` (path is `domain/repository/`, singular). CONFIRMED (CSRF 419 stays INFERRED). See C2 for the error branch |
| V19 | Row 16: web routes `about`, `privacy-policy`, `page/{page_slug}`; Flutter GET `business-pages?type=`, called twice at launch for guests too, looks up seven slugs | `routes/customer.php:55,93,95`; `HomeController.php`; `Page.php`; `splash_repository.dart:23-32`; `dashboard_screen.dart:57-60`; `more_screen_view.dart:354-464`; `business_pages_model.dart`. CONFIRMED. See C5 |
| V20 | Row 16/section 5: `extra-url` returns slug-less `terms`, `contact_us`, `return_policy` URLs plus hard-coded vendor social URLs; no route named `terms` or `return-policy` exists in `routes/*.php` or any addon | `ApiController.php:6381-6398`; grep over `routes packages app` returned no such route. CONFIRMED |
| V21 | Row 17: no referee discount, no referral code on API register; `affiliateTransaction` is called only from web payment code; the web register stores `ref_code` | `Utility.php:3461-3491`; callers `PaymentService.php:2946`, `PaymentController.php:2726,3820`, `PayUPaymentController.php:865`, `NMIPayController.php:879`, `EasebuzzController.php:927`, `PaiementProPaymentController.php:888`; none in `Api/`; `CustomerLoginController.php:723`; `Api/AuthController.php` has no `ref`/`affiliate` token; `ProductAffiliate/src/routes/web.php:17-26`. CONFIRMED |
| V22 | Row 17/18 Flutter side: POST `get-referral-discount-redeem` body `{coupon_discount, guest_id}` called on checkout open and after coupon changes; POST `add-to-fund` | `checkout_repository.dart:179-192`; `checkout_screen.dart:88`; `coupon_controller.dart:31,62`. CONFIRMED |
| V23 | E-table: envelope `{max_price, [count], status, message, data}`; `error()` defaults to HTTP 200 and `status 0`; `CustomAuth` returns 401 for missing/unknown bearer (token-class detail withheld, D-023); Flutter header set; 401 clears the session | `ApiResponser.php:26-44,54-67`; `CustomAuth.php:51-64`; `dio_client.dart:62-70`; `api_error_handler.dart:51-61`. CONFIRMED. `X-Platform` is read only by the unrelated Delivery Syria endpoints (`DeliverySyriaOrderController.php:25`), so "none of the Flutter headers is read" holds for the customer API |
| V24 | E3: `EnsureCustomerAuthenticated` answers JSON 403 for `expectsJson()`/AJAX and a 302 to the store login otherwise; `customers` guard is `session`; no Sanctum wiring in `bootstrap/` or `config/` and no `config/sanctum.php` | `EnsureCustomerAuthenticated.php:49-72`; `config/auth.php:43-46`; grep for `sanctum` and for `statefulApi` in `bootstrap config` found nothing; `routes/web.php:1313` requires `customer.php` inside the web group. CONFIRMED |
| V25 | E7: tenancy facts and findings for this domain: withheld (D-023) | withheld (D-023). See C4 |
| V26 | E9: Flutter gates the wallet and loyalty menu on config flags, referral sign-up on `ref_earning_status` | `more_horizontal_section_widget.dart:60,75`; `sign_up_widget.dart:272-273`; `config_model.dart:296-297,316`. CONFIRMED |
| V27 | "Reusable service" names are real | `SupportTicket`, `SupportConversion`, `Contact`, `Page`, `StoreWallet`, `StoreWalletTransaction` (`app/Models/`); `OrderFinancialService`, `PaymentService`, `FirebaseNotificationService::sendToToken`, `StoreNotificationService`, `DeliveryBoyNotificationService` (`app/Services/`); `Utility::keyWiseUpload_file` (:890), `Utility::updateStorageLimit` (:781), `Utility::affiliateTransaction` (:3461); `AffiliateSetting`, `AffiliateTransaction` (`ProductAffiliate/src/app/Models/`); `RewardClubPointController@applyPoints`, `AddRewardClubPointLis`; `Customer` uses `HasApiTokens`. CONFIRMED |
| V28 | Scope and counts | Every constant in the engagement prefixes is in the 18; the Flutter constants are on the cited lines of `app_constants.dart`; the golden has them on lines 1, 30, 34, 45, 55-59, 69-70, 90-94, 96-97. `chatWithDeliveryMan` (`/api/v1/mapapi/distance-api`, `app_constants.dart:220`) is declared but has no references in `lib/`, so it is not an omission. Counts recomputed: 6 WEB_ONLY, 1 PARTIAL, 11 MISSING. CONFIRMED |
| V29 | Section 5 side claims | `subscribe` (`ApiController.php:6631-6662`, `unique:newsletters`, `customer_id '0'` for guests); `landingpage` loyalty flag (`:4897-4898,4907,4918`); `payment-list` telegram and whatsapp entries; merchant loyalty settings routes (`routes/api.php:309-310`). CONFIRMED |

### S2. Corrections and additions

Severity: **M** material (changes a conclusion or gap wording), **m** minor (precision, evidence, line numbers).

#### C1 (M). "No code redeems loyalty points" is wrong: the web checkout redeems RewardClubPoint balances

- Matrix text affected: section 0 item 5 ("Loyalty is earn-only ... no code redeems points"), row 14 "Backend implementation" ("nothing in the tree decrements `orders.reward_points` or `customers.total_club_point`"), and the "deducts nothing" framing in rows 14 and 17.
- Finding (CONFIRMED by reading):
  1. The storefront checkout view `packages/workdo/RewardClubPoint/src/resources/views/theme/clubPointApply.blade.php` renders the customer's club-point balance and an apply control.
  2. When the customer applies the balance, the web payment code (`app/Services/PaymentService.php` and the gateway payment controllers) lowers the order total by `total_club_point * reward_point_price / reward_points` (reference behaviour of the web path; per-controller call sites are not listed in this copy).
  3. The RewardClubPoint listener (`AddRewardClubPointLis.php`) then consumes the balance on the redeem branch and writes a `reward_club_points` ledger row. So a balance IS consumed, as a whole balance.
  4. API order paths never fire it: `grep -rn "AddRewardClubPoint\|PaymentService\|PaymentController\|club_point\|total_club_point" app/Http/Controllers/Api/` returns a single hit, a code comment at `ApiController.php:7160` (no call); the only events dispatched there are `AddAdditionalFields`, `ApiController.php:3240,7153`. So redemption and club-point earning are web-checkout-only and not available to the Flutter app.
- Effect on rows: row 14 stays MISSING (there is no points-to-wallet conversion and no customer API), row 13 stays PARTIAL, row 17 stays MISSING. The gap description for EN-08 must read "no API earning or redemption of club points; web redemption exists and applies the whole balance", not "no redemption exists".
- Related: "RewardClubPoint is the only real points ledger" (row 13 reusable-assets, section 6) stands as "the only ledger". The CI guard forbids editing `packages/workdo/` (E10), so any change is a host-app override; record that in the gap register.

#### C2 (m). Row 15: unknown-slug handling on `contact/save` (functional note)

- Matrix text: row 15 defers to this note for the unknown-slug case.
- Finding: the web handler's error path for an unknown store slug is not a reliable signal (functional, low severity, INFERRED); details withheld from the public repository (D-023).
- Requirement for the adapter: a JSON endpoint resolves the store first and returns an explicit store-not-found envelope.

#### C3 (m). Evidence citation for a withheld finding was removed

- Details withheld from the public repository (D-023). The test line range cited for that finding in section 0 and in the row evidence is removed in this copy; the conclusion is unchanged (V7).

#### C4 (m). E7: tenancy configuration finding

- Tenancy configuration finding for this domain: details withheld from the public repository (D-023). Production values are UNKNOWN (env-driven).

#### C5 (m). Row 16: seeded default pages; `is_default` is resolvable

- Matrix text: "Meaning of `is_default` is UNKNOWN".
- Finding (CONFIRMED): `pageDefaultData($store_id)` seeds eight default system pages with `is_default = 1`, `page_status = 1` and EMPTY `page_content`: slugs `blog`, `faq`, `track-order`, `about`, `privacy-policy`, `product-list`, `collections`, `contact-us`. So `is_default = 1` marks these system/menu-link pages, which do NOT include the legal slugs Flutter looks up (`terms-and-conditions`, `refund-policy`, `return-policy`, `cancellation-policy`, `shipping-policy`; and `about` is not `about-us`), so a straight `is_default -> default_status` mapping would return the wrong set with empty bodies. Unrouted leftovers `resources/views/front_end/pages/terms-condition.blade.php` and `shipping-return.blade.php` exist and are referenced only by dead `.html` links in `checkout-cart-list.blade.php:105,108`.
- Effect: strengthens EN-05. The adapter needs an explicit slug-to-source map; it cannot rely on `is_default`.

#### C6 (m). Row 1: ticket attachment storage (functional note)

- Finding: a low-severity data-integrity issue in how a ticket's attachment list is stored (INFERRED, functional); details withheld from the public repository (D-023).
- Requirement for the adapter: the new endpoint enforces attachment count and size limits (row 1 "Required future").

#### C7 (m). EN-01: a further low-severity finding (area: availability)

- Finding: area availability, severity low, INFERRED runtime; details withheld from the public repository (D-023). Tracked under EN-01.

#### C8 (m). Row 3: the "customer name as sender" branch is unreachable

- Matrix text: merchant side `SupportTicketController.php:76` "can also store the customer's name as sender".
- Finding: line 76 is `($user) ? $user->id : $ticket->UserData->name` inside `if (auth()->user() && ...)` (:55), so `$user` is always truthy and merchant replies always carry the merchant user id as `sender`. Line 79 sets `user_id`, which is neither fillable on `SupportConversion` nor a column, so it is dropped. The sender-to-`customer_message`/`admin_message` mapping in the row-3 note is therefore sound: `'user'` means customer, any other value is a numeric `users.id`.

#### C9 (m). E6: "no `limit`/`offset` anywhere on the customer API" is literally false

- Finding: `random_review` (`ApiController.php:4871`) and `landingpage` (`:4892`) read `$request->limit` (default 10) as a row cap for testimonials. There is still no `offset` and no pagination envelope, so the conclusion (no limit/offset pagination for lists) holds; the wording should say "no offset pagination".

#### C10 (m). Omission: the WorkDo Helpdesk module and the addon `routes/api.php` stubs are not mentioned

- The task hint "a WorkDo module obviously covers" fits tickets: `packages/workdo/Helpdesk` is a second ticket system. Checked and rejected as a source for rows 1-5: `helpdesk_tickets` has `name`, `email`, `subject`, `user_id`, `business_id`, `created_by` and NO `store_id` or `customer_id` (`Helpdesk/src/database/migrations/2024_09_19_091732_create_helpdesk_tickets_table.php:15-30`); its staff routes are under `['auth','web','PlanModuleCheck:Helpdesk']` (`src/routes/web.php:19-49`); the only guest routes are tokenised email links `helpdesk-ticket-show/{ticketId}` and `helpdesk-ticket/{ticketId}` (`:51-54`). It is a platform or company helpdesk, not a storefront customer feature. (The reader report `reader_engagement.md` section 6.2 already says this; the matrix does not carry it into section 6.) Add Helpdesk to the "assets examined and rejected" list.
- Absence evidence gap: the matrix greps only the host `routes/api.php`. I checked all `packages/workdo/*/src/routes/api.php` files: none references a controller (`grep -l Controller` returns no file); they are module scaffolds such as `Route::middleware('auth:api')->get('/wizzchat', fn ...)` (`Wizzchat/src/routes/api.php`) and `/rewardclubpoint` (`RewardClubPoint/src/routes/api.php`). The MISSING conclusions are unaffected, but the absence argument should cite them.

#### C11 (m). Row 6 "future" contact channel partly exists for WhatsApp

- The `payment-list` response already carries a WhatsApp order hand-off entry for the store (field list in the checkout matrix), the only merchant contact channel an API response carries today. It is an order hand-off entry, not chat, and it sits behind `custom.auth`, but row 6's "otherwise a read-only contact-channel setting (WhatsApp/Tawk) in an API response" should note that the WhatsApp half is already available there. Wizzchat and Tawk.to settings (`wizzchat_messenger`, `tawk_to_messenger`) are indeed not returned by any API (grep of `ApiController.php` for `tawk|wizz` finds nothing).

#### C12 (m). Line-number slips (content correct)

| Cited | Actual |
|---|---|
| `AccountProfileController.php:561` (customer-scoped ticket query, `paginate(10)`) | `:562` (guest branch `:563-565`) |
| `ApiController.php:6392` (`contact_us` URL) | `:6391` (`:6390` terms, `:6392` return_policy) |
| `ApiResponser.php:51-65` (`error()`) | `:54-67` (`success()` at `:26-44` is right) |
| `dashboard_screen.dart:61-64` and `:57-64` (chat list calls) | the two `getChatList` calls are `:64-67`, inside `if (isLoggedIn())` at `:61`; business pages at `:57-60` are right |
| `CustomAuth.php:51-64` (401 returns) | the five `unauthenticated()` returns are at `:57,63,67,73,85` |

#### C13 (observation, outside the 18 rows, INFERRED, low severity)

- Authentication observation on two addon settings routes: details withheld from the public repository (D-023). It does not affect this matrix.

### S3. Items that stay UNVERIFIABLE from the repository

1. Runtime values returned by `loyality-program-json` (the totals and history are deduced, not executed against a database).
2. Runtime behaviour of the RewardClubPoint redemption path (C1); needs a staging run.
3. CSRF 419 on `store-ticket`, `support-ticket/{tid}` and `contact/save`: no `vendor/`.
4. Production values of the tenancy configuration, and whether Helpdesk, RewardClubPoint, ProductAffiliate, Wizzchat, Tawk.to and LynomiaChat are enabled for any given store.
5. The legacy server's semantics for chat `{type}`/`id` and ticket `type`/`priority` (the legacy backend is in neither repository).
6. Drift after `1eebc721`: `git fetch` was not run by this reviewer either (it writes to `.git`).

### S4. Suggested edits to downstream documents

- `API-CONTRACT-MATRIX.md` / gap register: keep all 18 statuses; reword EN-08 per C1; extend EN-01 per C7; add to EN-05 the seeded default system pages and the slug-to-source map (C5); add the Helpdesk rejection note (C10).
- Citation correction for a withheld finding (C3).
