# Store Syria (repo B) — Engagement & services domain read

- Repo: `/home/user/syriastore98`, commit `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only; nothing was executed).
- Author: engagement domain reader, 2026-10-20. Written for the lead session planning the Flutter customer app (repo A) migration onto Store Syria.
- Legend: **CONFIRMED** = read in code at this commit (path:line given). **INFERRED** = deduced from code read, not executed. **UNKNOWN** = not determinable from the tree.
- No secret values were opened or copied. `.env` was never read. Firebase/FCM items are named by env **key** only.
- Classification vocabulary from the shared brief is applied per feature (app-facing view): EXISTING_WORKING | EXISTING_UNVERIFIED | PARTIAL | BROKEN | OLD_BACKEND_DEPENDENT | AWAITING_STORE_SYRIA | SECURITY_SENSITIVE | OBSOLETE_WITH_EVIDENCE.

---

## 0. Headline findings (read these first)

1. **There is no customer push-notification path at all.** FCM exists only for merchants (`store_devices` → `StoreNotification` → `FirebaseNotificationService`) and delivery boys (`DeliveryBoyDevice` → `DeliveryFirebaseNotificationService`). Customer tokens ARE collected (`customers.firebase_token`, written at `app/Http/Controllers/Api/AuthController.php:84,162,179` from request field `token`) but **no code reads that column to send** (CONFIRMED by `grep -rn firebase_token app/ packages/ routes/`: the only readers are `ProductController.php:1615-1616` and `AuctionProductController.php:1471-1472`, both via `User::find`, i.e. the *merchant* table). → Customer push = **AWAITING_STORE_SYRIA**.
2. **`POST {slug}/notify_user` is a back-in-stock subscription, not a push-registration endpoint**, and it is keyed on the merchant `users` table: `notify_users.user_id` FK → `users` (`database/migrations/2024_03_21_084240_create_notify_users_table.php:17,24`). A customer id does not correspond to that table. Delivery uses the **legacy FCM HTTP API with a server key setting** (`Utility::sendFCM`, `app/Models/Utility.php:3323-3383`). → **BROKEN** for customers.
3. **Loyalty earning is a hard-coded 1 point per order** on every order path: `ApiController.php:3210` and `:7120` (`$product_reward_point = 1;`), `app/Services/PaymentService.php:2525`. The merchant setting `reward_point` is only consumed by `Utility::reward_point_count` (`Utility.php:2609-2615`) which has **no callers**. `POST {slug}/loyality-reward` returns a points total. The RewardClubPoint addon (real points ledger) is dispatched only from web payment controllers, never from `ApiController` (CONFIRMED by grep of `AddRewardClubPoint`). → Loyalty = **PARTIAL**.
4. **No customer wallet exists.** Only merchant `StoreWallet`/`StoreWalletTransaction` (`app/Models/StoreWallet.php:8-26`) with admin API `/api/admin/wallet/*` (`routes/api.php:379-384`). `customers` has no balance column; grep for `customer_wallet|CustomerWallet|wallet_balance` across app/, packages/, migrations returned nothing. The `store_wallets` table itself has **no live migration** (only a `.draft` under `database/migrations/_gate_f_pending/`). → App wallet = **AWAITING_STORE_SYRIA**.
5. **No customer⇄merchant chat API is exposed.** LynomiaChat is merchant-inbox + server-to-server (HMAC webhooks, commerce credential); Wizzchat/Tawk.to are storefront `<script>` widgets driven by two settings each; Chatwoot is retired (`routes/web.php:358-361`, `tests/Feature/Security/LegacyChatwootRemovedTest.php`); `config/chatify.php` is a dead file (`munafio/chatify` absent from `composer.json`). → Chat = **AWAITING_STORE_SYRIA** (mobile could at most render Tawk/Wizzchat web widgets if the settings were exposed, which they are not).
6. **Support tickets, contact-us, blog, FAQ, custom pages, product questions, product compare, spin-to-win, lottery have NO customer API route.** All exist as web/Blade routes only (`routes/customer.php`, module `src/routes/web.php`). Every addon's `src/routes/api.php` is the WorkDo stub `Route::middleware('auth:api')->get('/<module>', fn => $request->user())`.
7. **Reviews API is split across two tables**: API writes `testimonials` (`product_rating` `:4804`, `add_review` `:6696`), the storefront ProductReview addon writes a *different* table `product_reviews`. Findings in this area: details withheld from the public repository (D-023). → **PARTIAL**.
8. **"Recently viewed" is not browsing history**: the addon is an admin-curated product list (`RecentlyViewedProductsController::store` `:56-79`), its ViewComposer renders *all* store rows (`ViewComposer.php:37`), and `POST {slug}/recent-product` returns "latest 10 products" (`ApiController.php:6539-6553`). The app should keep recently-viewed client-side.
9. **Newsletter**: `POST {slug}/subscribe` works but validates `email` as globally unique (`unique:newsletters`, `:6642`), not per store, and (like every `{slug}/*` route) now requires a bearer token because `CustomAuth` rejects token-less requests (`app/Http/Middleware/CustomAuth.php:56-58`). The web footer route `add-newsletter` is a known-broken write path (functional, INFERRED, low severity); `newsletter.store` at `routes/web.php:1297` is the working alternative.
10. **Custom pages**: web-only, no API route (§8). Open findings in this area: details withheld from the public repository (D-023).
11. **Two Firebase projects are configured by env key**: `services.firebase.{project_id,credentials}` ← `FIREBASE_PROJECT_ID`, `FIREBASE_CREDENTIALS` and `services.delivery_firebase.{project_id,credentials}` ← `DELIVERY_FIREBASE_PROJECT_ID`, `DELIVERY_FIREBASE_CREDENTIALS` (`config/services.php:108-117`). Both use FCM HTTP v1 with a service-account JSON file path. A **third, legacy** mechanism uses a per-store server key setting `fcm_Key` + `firebase_enabled` (`ProductController.php:1606-1609`).
12. **Delivery-boy notification tables have no migration** at this commit: `delivery_boy_devices` / `delivery_boy_notifications` appear only in `database/migrations/_gate_f_pending/README.md:50-51` as "tables live code reads and writes and that no migration creates".

---

## 1. Cross-cutting facts the app team needs

### 1.1 Customer API auth and envelope (CONFIRMED)
- Every customer route is `POST /api/{slug}/<action>` with `['custom.auth','APILog']` (`routes/api.php:46-131`). `CustomAuth::handle` (`app/Http/Middleware/CustomAuth.php`): no bearer → 401; bearer authentication and per-token-class guard selection: authorization detail withheld from the public repository (D-023). **The `*-guest` routes also carry `custom.auth`**, so a guest still needs some token (open question: §18 item 1).
- Envelope (`app/Traits/ApiResponser.php:26-60`):
  ```php
  success(): ['status' => 1, 'message' => $message, 'data' => $data]   // + 'count' and 'max_price' merged in when supplied
  error():   ['status' => $status /*default 0*/, 'message' => $message, 'data' => $data]  // HTTP code default 200
  ```
  Note most engagement errors return **HTTP 200 with status 0** (e.g. `ApiController.php:6404`), while `CustomAuth` returns HTTP 401.

### 1.2 Store resolution
- `getStore($slug)` in all handlers; `store_id` columns on every engagement table. Tenancy findings on some lookups: details withheld from the public repository (D-023).

---

## 2. Notifications

### 2.1 Merchant push (store owner app) — EXISTING_WORKING for merchants, N/A for customers
| Item | Evidence |
|---|---|
| Token route | `POST /api/admin/store/fcm-token` → `ApiController::saveStoreFcmToken` (`routes/api.php:165-168`, middleware `custom.auth, AdminApiLog`) |
| Handler | `app/Http/Controllers/Api/ApiController.php:81-174`. Validates `store_id` (required int), `fcm_token` (required string), `device_id`, `platform` (nullable). Requires `Store::where('id',store_id)->where('created_by', Auth::user()->id)` (`:107-109`) → merchant-only. Deactivates the same device/token on other stores (`:126-139`) then `StoreDevice::updateOrCreate([user_id,store_id,device_id],[fcm_token,platform,is_active=true])` (`:143-155`). Success payload `['message' => 'FCM token saved successfully.', 'store_id' => $store->id]` (`:159-162`). |
| Table | `store_devices`: `user_id, store_id, fcm_token(text), device_id, platform, is_active(bool default true)` (`database/migrations/2026_08_03_124518_create_store_devices_table.php`); model `app/Models/StoreDevice.php:8-15`. |
| Notification store | `store_notifications`: `store_id, user_id, type(50), title, message, reference_type(50), reference_id, data(json), is_read, push_sent` (`database/migrations/2026_08_03_123739_create_store_notifications_table.php`); model `app/Models/StoreNotification.php:8-19`. |
| List route | `GET /api/admin/notification` → `DashboardController::noti` (`routes/api.php:171`; `Api/DashboardController.php:590-606`): `StoreNotification::where('store_id', $user->current_store)->latest()->paginate(20)`; returns `{status:true, data:<paginator>, count:<total>}` (not via ApiResponser). No mark-as-read endpoint for merchants. |
| Service | `app/Services/StoreNotificationService.php`: `orderCreated(Order)` (`:22-70`, type `order_created`, Arabic title/message), `orderPaid(Order)` (`:75-140`, type `order_paid`). Push fan-out `:145-213` to all active `store_devices`, disables token on UNREGISTERED-class errors (`:244-250`). FCM data payload (`:220-239`): `notification_id, type, store_id, reference_type, reference_id, screen:'order_details', data:<json string>`. |
| Sender | `app/Services/FirebaseNotificationService.php:12-72`: FCM HTTP v1 `POST https://fcm.googleapis.com/v1/projects/{project}/messages:send`, OAuth via `Google\Auth\Credentials\ServiceAccountCredentials` (`:77-80`, package `google/auth` in `composer.json:24`). Payload: `message.token`, `message.notification{title,body}`, `message.data` (all values stringified `:97-107`), `message.android{priority:'high', notification{sound:'default', channel_id:'default'}}` (`:39-55`). No `apns` block. |
| Trigger sites | `orderCreated` only from `app/Http/Controllers/PaymentController.php:2633-2634` (web storefront order path). **`orderPaid` has no caller** (grep). **Not called from `ApiController` order paths** → API-placed orders produce no merchant push (CONFIRMED by grep for `StoreNotificationService` outside `app/Services`). |
| Config keys | `config/services.php:108-112` `'firebase' => ['project_id' => env('FIREBASE_PROJECT_ID'), 'credentials' => env('FIREBASE_CREDENTIALS')]` (path relative to `base_path()`, `FirebaseNotificationService.php:29`). |

### 2.2 Delivery-boy push — EXISTING_UNVERIFIED (tables lack migration)
| Item | Evidence |
|---|---|
| Routes | `routes/api.php:346-349` under `/api/admin/`: `POST register-device`, `GET notifications`, `POST notifications/mark-as-read`, `GET notifications/mark-all-as-read` → `App\Http\Controllers\DeliveryBoyNotificationController` (`custom.auth, AdminApiLog`). |
| Handler | `app/Http/Controllers/DeliveryBoyNotificationController.php`: guard `auth('deliveryboy')` (`:19,52,75,103`); `registerDevice` validates `fcm_token` required, `device_id` nullable, `platform in:android,ios` (`:25-29`), `DeliveryBoyDevice::updateOrCreate([delivery_boy_id, device_id],[fcm_token, platform, is_active])` (`:35-46`). `getNotifications` returns `{unread_count, notifications: paginate(15) with order:id,product_order_id,final_price,delivered_status}` (`:58-70`). `markAsRead` validates `notification_id exists:delivery_boy_notifications,id` and scopes to the caller (`:81-98`). |
| Service | `app/Services/DeliveryBoyNotificationService.php::orderAssigned(Order, DeliveryBoy)` (`:19-53`, type `order_assigned`, Arabic text), fan-out `:55-113`, data payload `:114-127` (`screen:'order_details'`). Called from `app/Http/Controllers/OrderController.php:1249,1302` (`order_assign`). |
| Sender | `app/Services/DeliveryFirebaseNotificationService.php` — byte-for-byte twin of §2.1 sender using `services.delivery_firebase` (`:22-23`), env keys `DELIVERY_FIREBASE_PROJECT_ID`, `DELIVERY_FIREBASE_CREDENTIALS` (`config/services.php:114-117`). |
| Models | `app/Models/DeliveryBoyDevice.php` fillable `delivery_boy_id, fcm_token, device_id, platform, is_active`; `app/Models/DeliveryBoyNotification.php` fillable `delivery_boy_id, order_id, type, title, message, data, is_read, push_sent` + scopes `unread/read/pushSent/forDeliveryBoy/ofType`. |
| Schema | **No migration** for either table in `database/migrations/` or any `packages/workdo/*/src/database/migrations` (grep `Schema::create('delivery_boy_`). Listed as un-migrated live tables in `database/migrations/_gate_f_pending/README.md:50-51`. UNKNOWN whether production has them. |

### 2.3 Customer push — AWAITING_STORE_SYRIA (token collected, never used)
- Column: `customers.firebase_token` text nullable (`database/migrations/2023_12_15_112855_create_customers_table.php:32,64`); fillable at `app/Models/Customer.php:43`.
- Writers: `Api/AuthController.php:84` (register: `$user->firebase_token = $request->token ?? null;`, also `device_type`, `register_type` `:85-86`), `:162` (password login), `:179` (social login). Request field name is **`token`**.
- Readers that send: **none** for `Customer`. `User::find(...)->firebase_token` only (merchant). No `customer_devices` table, no customer notification list route (grep `customer.*fcm|device_token|CustomerDevice` → only the legacy iOS helper signature).
- Consequence: the app's existing `firebase_messaging` registration can keep sending `token` at login/register (harmless, persisted), but **nothing will arrive**. Any customer notification centre in the app is AWAITING_STORE_SYRIA.

### 2.4 `POST {slug}/notify_user` (back-in-stock) — BROKEN for customers
- Route `routes/api.php:117`. Handler `ApiController.php` (`notify_user`): looks the product up and resolves the subscriber against the merchant `users` table (the wrong table for a customer), then records a `notify_users{user_id, product_id, store_id}` subscription row; success data `['point' => 'User notify successfully.']` (sic).
- Table `notify_users`: `user_id` FK → **`users`**, `product_id` FK → `products`, `store_id` FK → `stores` (`2024_03_21_084240_create_notify_users_table.php:14-25`); model `app/Models/NotifyUser.php` (`BelongsToStore`).
- Consumer: `app/Http/Controllers/ProductController.php:1606-1625` on product update when `firebase_enabled=='on'` and setting `fcm_Key` present: for each subscriber `User::find(user_id)`, if `users.firebase_token` set → `Utility::sendFCM($device_id, $fcm_Key, 'now <product> is available in stock')` then deletes the row. Same block in `packages/workdo/AuctionProduct/.../AuctionProductController.php:1467-1476`.
- Legacy sender `app/Models/Utility.php:3323-3383` `sendFCM($device_id, $fcm_Key, $message)`: POST `https://fcm.googleapis.com/fcm/send` with header `Authorization:key=<server key>`; notification title hard-coded `"Fashion App"` (`:3343`), `click_action` `activities.NotifHandlerActivity`, dummy data payload `{'to':'My Name','points':80,...}` (`:3351-3355`). Sibling `ios_send_push_notification` (`:3385-…`) same legacy API, title "Fashion App"/"Seek Into Bible App". The legacy FCM "legacy HTTP" endpoint is deprecated by Google (knowledge, not code).

### 2.5 Notification / message templates (merchant-side; API NONE)
- **Email**: `email_templates` (`name, from, created_by`; `app/Models/EmailTemplate.php:13-18`), `email_template_langs`, `user_email_templates` (`template_id, user_id, is_active`; `UserEmailTemplate.php`). Defaults created by `Utility::defaultEmail()` (`app/Models/Utility.php:525-548`):
  `'Order Created', 'Status Change', 'Order Created For Owner', 'Stock Status', 'Abandon Cart', 'Abandon Wishlist'`.
  Module templates seen in callers: `'New Helpdesk Ticket'`, `'New Helpdesk Ticket Reply'` (Helpdesk), `'Pre Order Created'`, `'Pre Order Created For Owner'`, `'Pre Order Notification'` (PreOrder), `'Lucky Winner'` (SpinToWin, `SpinToWinRewardController.php:314` region). Sender `Utility::sendEmailTemplate($emailTemplate, $mailTo, $obj, $owner, $store, $order)` (`Utility.php:2338`). API order path sends `'Order Created'` + `'Order Created For Owner'` at `ApiController.php:3387-3388` and `'Stock Status'` at `:3121,3175,6956,7009`. Admin routes `routes/web.php:782-787` (`email-notification-status`, `email_template_lang/...`).
- **SMS** (addon `packages/workdo/SMS`): routes `src/routes/web.php:19-29` (`sms` resource, `sms-settings`, `notification-template` resource, `manage.notification.language`); model `src/app/Models/Notification.php` (empty fillable), `NotificationTemplateLang.php`; seeded actions `'Change Status'`, `'Payment Complete'` (`NotificationsTableSeeder.php:15-75`); Twilio helper `Utility::send_twilio_msg($to,$msg,$settings)` (`Utility.php:3225`).
- **WhatsApp**: `whatsapp_messages` (`name, from, user_id, is_active, store_id, created_by`; `app/Models/WhatsappMessage.php`); settings `whatsapp_setting_enabled`, `whatsapp_contact_number` (`SettingController::WhatsappSettings` `:1123`), `whatsapp_access_token`, `whatsapp_phone_number_id` (`::whatsapp_notification_setting` `:1184`), order message template `whatsapp_content`/`whatsapp_item_variable` (`::customMassage` `:1030-1047`, public route `POST custom-msg/{slug?}` `routes/customer.php:178`). Storefront "order via WhatsApp/Telegram": `routes/customer.php:173-175` → `PaymentController::getWhatsappUrl/whatsapp`.
- **No API** exposes any template or template-status to the customer or merchant apps (full read of `routes/api.php`).

---

## 3. Loyalty

### 3.1 Core "loyality program" (reward points on orders)
| Item | Evidence |
|---|---|
| Settings | `settings` rows `loyality_program_enabled` ('on'/'off'), `reward_point` (number). Web: `POST loyality-program-settings` → `SettingController::LoyalityProgramSettings` (`routes/web.php:655`; `SettingController.php:845-…`). Admin API: `POST /api/admin/loyalitysetting`, `GET /api/admin/getloyalitysetting` (`routes/api.php:316-317`) → `DashboardController.php:3339-3383` (validates `loyality_program_enabled` required; `reward_point` default 0; upsert into `settings`) and `:3385-3402` (returns `{loyality_program_enabled, reward_point}`). |
| Page copy | `theme_json/loyality_program.json` → one section `section_slug: 'loyality-program'` with fields `loyality-program-title`, `loyality-program-description`, `loyality-program-your-cash`, `loyality-program-copy-this-link-and-send-to-your-friends` (each `{field_slug, field_default_text, value}`); per-store override in `app_settings` where `page_name='loyality_program'` (`Utility::loyality_program_json`, `Utility.php:3303-3321`). |
| Customer API 1 | `POST {slug}/loyality-program-json` (`routes/api.php:115`) → `ApiController.php:6400-6445`. Response `data` shape (CONFIRMED from code): see the code block below this table. |
| Customer API 2 | `POST {slug}/loyality-reward` (`routes/api.php:116`) → `ApiController@loyality_reward`: returns `['point' => '1.00']`; no Flutter constant calls it. |
| Earning | `orders.reward_points` (cast float, `app/Models/Order.php:83`) is set to `SetNumber($product_reward_point)` where `$product_reward_point = 1` hard-coded: `ApiController.php:3210→3247` (place_order), `:7120→7175` (ordersave), `PaymentService.php:2525→2607`, and the gateway controllers (`AuthorizeNet…:706`, `PayU…:645`, `Khalti…:640`, `Easebuzz…:665`, `PaiementPro…:665`, `NMI…:613`). `Utility::reward_point_count($price)` = `price * reward_point / 1000` (`Utility.php:2609-2615`) has **zero callers**. |
| Redemption | None found in API (no endpoint deducts `reward_points`; grep `reward_points\s*=` shows only earning). Web storefront reward page: `GET {storeSlug?}/reward-list` → `AccountProfileController::reward_list` (`routes/customer.php:315`; `:513-530`, renders `front_end.sections.reward_list` from the customer's orders). |
| Home flag | `POST {slug}/landingpage` includes `'loyality_section' => 'on'` or `'off'` (`ApiController.php:4896-4897`, default **on** when unset). |

Response `data` shape of `loyality-program-json`:

```php
[
  'loyality-program' => [                       // section_slug → field_slug => value|default
     'loyality-program-title' => '...', 'loyality-program-description' => '...',
     'loyality-program-your-cash' => '...', 'loyality-program-copy-this-link-and-send-to-your-friends' => '...'
  ],
  'point'          => '12.00',                  // points total as a 2-decimal string ('0.00' for a guest)
  'reward_history' => <LengthAwarePaginator of orders rows: *, total_reward_points, product_price, coupon_price,
                        delivery_price, tax_price, final_price (CHAR), return_price; 10/page>
]
```

Requirement for the adapter: `point` and `reward_history` are computed per customer and per store.

Classification: PARTIAL (reads work; earning ignores `reward_point`; no redemption API).

### 3.2 RewardClubPoint addon (club points with redemption) — web only, API NONE
- Table `reward_club_points`: `customer_id FK customers, order_id FK orders, product_id(string), points, used_points, reward_price (float 15,2), store_id` (`packages/workdo/RewardClubPoint/src/database/migrations/2024_04_17_103908…:15-39`); `customers.total_club_point` added by `2024_04_17_105551…:14-20`. Model `src/app/Models/RewardClubPoint.php:17-25`.
- Settings keys: `club_point_enabled`, `order_points`, `order_point_price`, `reward_points`, `reward_point_price` (read by the listener `AddRewardClubPointLis.php` and `applyPoints`).
- Earning listener `src/app/Listeners/AddRewardClubPointLis.php:27-64` on event `App\Events\AddRewardClubPoint` — dispatched from `PaymentService.php:2958`, `PaymentController.php:2737,3830` and gateway controllers; **never from `ApiController`** (grep). Points = `product_price * order_points / order_point_price` (`:37`).
- Routes `src/routes/web.php:18-24`: resource `rewardclubpoint`, `POST club-point-setting`, `GET customer-club-point-history/{customerId}`, `POST {storeSlug}/apply-points` → `applyPoints` (`RewardClubPointController.php:74-98`, uses `auth('customers')->user()->total_club_point`). The routes are registered in the merchant-side group (`PlanModuleCheck:RewardClubPoint`), so INFERRED `apply-points` is not callable by the app as registered (not verified at runtime).
- API: stub only (`src/routes/api.php:16-18`). Classification for app: AWAITING_STORE_SYRIA.

---

## 4. Customer wallet — NONE (merchant wallet only)
- `app/Models/StoreWallet.php:8-26`: table `store_wallets`, fillable `store_id, available_balance, pending_balance, total_income, currency_code, total_withdrawn, withdrawal_pending_balance`; `transactions()` → `StoreWalletTransaction(wallet_id)`. Also `StoreWithdrawal`, `DeliveryEarning` models.
- Admin API (`routes/api.php:379-384`): `GET /api/admin/wallet/transactions`, `POST /api/admin/wallet/add-balance`, `POST /api/admin/wallet/deduct-balance` → `app/Http/Controllers/StoreFinanceController.php:1164,1348,1491` (`store_id` required `exists:stores,id`; `amount numeric min:0.01`; `description` required).
- Schema: `store_wallets`/`store_wallet_transactions` have **no live migration**; provisional drafts only (`database/migrations/_gate_f_pending/0001…,0002….php.draft`, README rows 1-2 "merchant balance of record").
- Customer side: no model, table, column, route or controller (grep across app/, packages/, routes/, migrations: `customer_wallet|CustomerWallet|wallet_balance|customer.*wallet` → 0 hits). `app/Models/Customer.php` fillable has no balance field.
- Classification for the app's wallet screens: AWAITING_STORE_SYRIA (or OLD_BACKEND_DEPENDENT if the 6Valley wallet endpoints are still wired).

---

## 5. Chat & messaging

| Module | What it is (CONFIRMED) | Customer-facing endpoint? |
|---|---|---|
| **LynomiaChat** (`packages/workdo/LynomiaChat`) | Merchant WhatsApp-style inbox/campaigns/automation proxied to external Lynomia. Merchant web routes under `lynomia/*` with `web,auth,xss,setlocate,verified` + `PlanModuleCheck:LynomiaChat` + Laratrust permissions (`src/routes/web.php:172-298`); inbox API `lynomia/inbox/api/*` is browser-session only (`:266-298`). Server-to-server: `POST /lynomia/events/{store}` and `POST /lynomia/platform-events` (HMAC, `:103-129`); `api/lynomia/commerce/v1/{store,customers/lookup,customers/{id}/orders,orders,orders/{id},carts/abandoned}` authenticated by a dedicated credential for Lynomia's adapter (`:140-170`). Order observers registered unconditionally: `CommerceEventObserver` (order created/updated → `lynomia_commerce_events`) and `CheckoutConsentObserver` (`LynomiaChatServiceProvider.php:161,173`). Checkout opt-in: request field **`lynomia_marketing_optin`** captured for any non-staff order, "including the order APIs" (`src/app/Services/CheckoutConsentCapture.php:50,72,86-88`; staff = `auth()->guard('web')->check()` `:…staffRequest`). Storefront stack `@stack('LynomiaMarketingOptIn')` in `resources/views/front_end/hooks/checkout_form.blade.php:2`, pushed only when link active and `checkout_optin_enabled` (`ViewComposer.php:45-50`). 11 models / 22 migrations (2026-10-14 … 2026-11-05). | **NO.** The only thing a mobile checkout can do is send `lynomia_marketing_optin=1` on place-order (INFERRED it would be captured; not executed). |
| **Wizzchat** | Settings `is_wizzchat_enabled`, `wizzchat_messenger` (`WizzchatController.php:17-18`); widget pushed into `front_end.jQueryRoute` via ViewComposer (`ViewComposer.php:25-37`). Settings form routes in `src/routes/web.php`. | NO (settings not in any API response read). |
| **TawktoMessenger** | Settings `tawkto_setting_enabled`, `tawk_to_messenger` (`TawktoMessengerController.php:16-17`); widget via ViewComposer (`:29-40`). | NO. |
| **Chatwoot** | Retired: `routes/web.php:358-361` comment, `EventServiceProvider.php:33` (listener removed), `tests/Feature/Security/LegacyChatwootRemovedTest.php`; tables `chatwoot_integrations`, `chatwoot_notification_templates` retained in DB per `_gate_f_pending/README.md:48-49,56-57`. Abandoned-cart Chatwoot sending gone; abandoned cart email/WhatsApp remains (§9). | NO. OBSOLETE_WITH_EVIDENCE. |
| **Chatify** | `config/chatify.php` present; `munafio/chatify` **not** in `composer.json`; no reference in app/, routes/, bootstrap/ (grep). | NO. Dead config. |
| **WhatsApp order hand-off** | `routes/customer.php:173-175` `get-massage`, `telegram`, `whatsapp` → `PaymentController::getWhatsappUrl/whatsapp` (web). | Web only. |

Classification for an in-app chat: AWAITING_STORE_SYRIA. Reusable service classes: none suitable for a mobile client (Lynomia gateways are merchant/server-credentialed: `MerchantInboxGateway`, `AgentApiClient`, `PlatformWorkspaceGateway`).

---

## 6. Support tickets

### 6.1 Core customer tickets (web only)
- Tables: `support_tickets` (`ticket_id, order_id, customer_id FK customers, title, description, attachment, status, store_id, created_by`; `2024_01_25_072330…`), `support_conversions` (`ticket_id, description, attachments, sender, customer_id, store_id`; `2024_01_25_072513…`). Models `app/Models/SupportTicket.php:14-26` (+ `UserData`, `conversions`, `orderData`, `ticket_status_change`), `SupportConversion.php:14-22` (`replyBy`, `ticket`, `change_status`). Both carry `BelongsToStore`.
- Customer web routes (`routes/customer.php`): list `GET {storeSlug?}/support-ticket` (`:303`, public-but-empty-for-guest by design, comment `:286`); gated by `EnsureCustomerAuthenticated` (`:305-333`): `add-ticket`, `POST store-ticket`, `destroy-ticket/{eid}`, `get-support-ticket/{id}`, `POST update-support-ticket/{eid}`, `reply-support-ticket/{id}`, `POST support-ticket/{tid}` (reply), `DELETE ticket-attachment/{tid}/destroy/{id}`.
- Handlers: `AccountProfileController::support_ticket_store` (`:584-657`: `title`,`description` required; generated `ticket_id`, `status='open'`, `customer_id = auth('customers')`, multi-file `attachments[]` to `uploads/{store}/tickets`), `::ticket_reply` (`:765-819`: `SupportConversion` with `sender='user'`, `customer_id`).
- Admin web: `routes/web.php:1024-1027` (`support_ticket` resource, `ticket-view/{id}`, `ticket/{id}/conversion`, `ticket-status-change/{id}`).
- Email: no `sendEmailTemplate` call in the customer ticket handlers (grep in `AccountProfileController` for ticket section showed none).
- **API: NONE** (full `routes/api.php` read; no `ticket` string).

### 6.2 Helpdesk addon (merchant-side ticketing, not a customer account feature)
- `helpdesk_tickets`: `ticket_id unique, name, email, category_id, status_id, subject, attachments, description, note, user_id, business_id, created_by` — **no `store_id`, no `customer_id`** (`packages/workdo/Helpdesk/src/database/migrations/2024_09_19_091732…`). Models `HelpdeskTicket/HelpdeskConversion/HelpdeskCategory/HelpdeskStatus`.
- Public (email-link) routes: `GET helpdesk-ticket-show/{ticketId}` with `decrypt($ticketId)` and `POST helpdesk-ticket/{ticketId}` reply (`src/routes/web.php:52-54`; `HelpdeskController::show`, `HelpdeskConversionController::showLinkTicketReply` → `sendEmailTemplate('New Helpdesk Ticket Reply')`).
- API: stub. Not reusable for app customers as-is.

Classification: support tickets in the app = AWAITING_STORE_SYRIA; data model exists and is store-scoped, so an API would be a thin addition.

---

## 7. Contact us — web only
- Model `app/Models/Contact.php` fillable `first_name, last_name, email, contact, subject, description, store_id`; table `contacts` (`2023_12_18_101425…`).
- Web: `GET {storeSlug?}/contact-us` → `HomeController::contactUs` (`routes/customer.php:90`; `HomeController.php:881-889`), `POST {storeSlug?}/contact/save` → `::contactUsSave` (`customer.php:80`; `:891-926`: validates `first_name, email, last_name, subject`; `description` nullable; `Contact::create` with `store_id`). Alternate public `POST contacts/{slug?}` → `ContactController::store` (`routes/web.php:1283`). Admin `resource contacts` except store (`web.php:1103`).
- API: NONE. `POST {slug}/extra-url` (`routes/api.php:114`; `ApiController.php:6381-6398`) returns hard-coded vendor leftovers: `terms => url('terms')`, `contact_us => url('contact-us')` (no store slug), `return_policy`, `insta => instagram.com/rajodiyainfo`, `youtube`, `messanger => workdo.io`, `twitter => twitter.com/rajodiya1`. → OBSOLETE_WITH_EVIDENCE for those URLs.

---

## 8. Blog / FAQ / pages (content) — web only
| Feature | Model/table | Web route → handler | API |
|---|---|---|---|
| Blog | `Blog` (`title, slug, short_description, content, category_id, cover_image_url, cover_image_path, store_id`; `app/Models/Blog.php`, `2023_12_21_110736…`), `BlogCategory` (`name, status, store_id`) | `GET {storeSlug?}/blog` → `HomeController::blog_page` (`customer.php:56`; `:543-560`, `paginate(6)`); `GET {storeSlug?}/article/{slug}` → `::article_page` (`:81`; `:562-…`, store-scoped); `ANY {storeSlug?}/blogs/filter/view` → `BlogController::blog_filter` (`:159`; `BlogController.php:220-246`, returns `{html}`); admin `resource blog`, `blog-category` (`web.php:804,806`) | NONE |
| FAQ | `Faq` (`topic, description, store_id`; `2023_12_18_101636…`; model has no fillable) | `GET {storeSlug?}/faq` → `::faqs_page` (`customer.php:54`; `:526-536`); admin `resource faqs` (`web.php:824`) | NONE |
| Custom pages | `Page` (`page_name, page_slug, page_content, page_meta_*, page_status, store_id, is_default`; `app/Models/Page.php`) | `GET {storeSlug?}/page/{page_slug}` → `::customPage` (`customer.php:95`); `privacy-policy` (`:93` → `privacy_page` `:966`), `about` (`:55`, static view); admin `resource pages` (`web.php:868`) | NONE (`navigation` `:112` and `extra-url` are the only link-ish endpoints) |

Classification: AWAITING_STORE_SYRIA for in-app rendering; alternatively the app can open the web URLs in a WebView (`/{slug}/blog`, `/{slug}/faq`, `/{slug}/page/{page_slug}`) — INFERRED viable, themed by `ActiveTheme` middleware.

---

## 9. Reviews, ratings, questions, enquiries

### 9.1 Reviews (two parallel tables)
- **`testimonials`** (API and admin): `category_id, product_id, rating_no, title, description, avatar, username, status, store_id` + `user_id int` added later (`2024_03_19_104643…:16`). Model `app/Models/Testimonial.php` (`ProductReview()`, `AvregeRating()`; `UserData` → `User`).
  - `POST {slug}/product-rating` (`routes/api.php:67`) → `ApiController.php:4804-4861`: requires `id` (product), `rating_no`, `title`, `description` (any adapter takes the reviewer identity from the bearer token); one review per customer, product and store; `status=1` (`:4852`); save `:4854`; recalculates `Testimonial::AvregeRating` (`:4856`).
  - `POST {slug}/add-review` (`:128`) → `:6696-6731`: requires `category_id, product_id, rating_no, title, description`; creates a `Testimonial` review row.
  - `POST {slug}/random_review` (`:68`) → `:4863-4879`: returns a list of reviews.
  - `landingpage` embeds `reviews` = store-scoped testimonials with `UserData:id,profile_image,name` and `ProductData:id,name,cover_image_path` (`:4892-4895`).
  - Admin API CRUD: `createreview, addreview, deletereview/{id}, updatereview, reviewstatus, reviewlist` (`routes/api.php:259-264,299`).
- **`product_reviews`** (ProductReview addon, storefront): `category_id, product_id, rating_no, title, description, status, store_id` (`2024_03_22_062715…`); routes `GET /{storeSlug}/product_review/{id}`, `GET /{storeSlug}/product-review/{product_slug}`, `POST /{storeSlug}/product-review` (`src/routes/web.php:22-25`, `web` only).
- **`order_reviews`** (ReviewReminder addon): `name, email, rating, description, order_id, product_order_id, store_id`; public `GET order-review/{slug}/{order?}`, `POST order-review-store/{slug}/{order?}` (`src/routes/web.php:27-28`); listener `SendOrderReviewMailListner` on `SendOrderReviewMail` event.
- Classification: product reviews via API = PARTIAL. The app should use `product-rating` for review submission. Findings in this area: details withheld from the public repository (D-023).

### 9.2 Product questions — web only
- `product_questions`: `question, answers, customer_id FK customers, store_id, product_id FK products, created_by FK users` (`2024_01_22_031625…`); model `app/Models/ProductQuestion.php:14-21`.
- Routes `routes/customer.php:193-195`: `GET {storeSlug?}/question/{id}` (modal HTML), `GET more_question/{id}` (store-scoped list), `POST product-question` → `ProductQuestionController::product_question` (`:136-170`: `question` required). Admin answer: `resource product-question` (`web.php:1030`; `update` `:81-108`, permission `Replay Product Question`).
- API: NONE. (`product-detail` payload not inspected for embedded questions — UNKNOWN.)

### 9.3 Product enquiry addon — web only
- `product_enquiries`: `first_name, last_name, email, contact, comment, answers, customer_id, store_id, product_id, created_by` (`2024_09_10_105844…`). `POST /{storeSlug}/product-enquiry` requires `auth('customers')` (`ProductEnquiryController::addproductenquiry` line 3 of method). API: NONE.

---

## 10. Campaigns, marketing, coupon email

| Module | Nature (CONFIRMED) | Customer API |
|---|---|---|
| Coupons (core) | `POST {slug}/apply-coupon` (`routes/api.php:62`); admin `couponlist/addcoupon/updatecoupon/deletecoupon/generatecode/view-used-coupon` (`:188,196-199,329`). | apply-coupon only |
| **CouponList** addon | Public coupon page `GET /{storeSlug}/coupons` (`src/routes/web.php:21-22`, themed). | NONE |
| **CouponEmail** addon | Sends a coupon email on events `CreateCustomer`, `GetProductStatus` (order), `AuthorizeNetPayment`, `PaiementProPayment` via `CouponEmail::sendCouponEmail($mailTo,$subject,$content,$store_id)` using store SMTP settings (`src/app/Models/CouponEmail.php:24-47`); settings table `coupon_emails(name,value,created_by,store_id)`. Routes merchant-only (`src/routes/web.php:17-21`). | NONE (side effect of register/order) |
| **Campaigns** addon | Paid product-promotion slots on the SaaS marketplace landing (`campaigns`: `name,user,store,product,total_days,total_cost,start_date,end_date,payment_method,order_id,status,approval,created_by`); merchant routes + payment callbacks (`src/routes/web.php:19-54`). Not customer marketing. | NONE |
| **Marketing** addon | vCard/business card + appointments + contacts (`src/routes/web.php:21-68`). Not email marketing. | NONE |
| Abandoned cart / wishlist | Admin-triggered email + WhatsApp: `routes/web.php:1003-1021` → `CartController::abandon_carts_emailsend` (`:965`, `sendEmailTemplate('Abandon Cart', …)`), `::abandon_carts_messsend` (`:1018`), `WishlistController::abandon_wish_emailsend` (`'Abandon Wishlist'`). Datatable `app/DataTables/AbandonCartDataTable.php`. | NONE |
| Lynomia campaigns/audiences/templates/automation | WhatsApp marketing through Lynomia, merchant web only (`LynomiaChat/src/routes/web.php:314-530`). | NONE |
| PurchaseNotification addon | Social-proof popup settings `purchase_notification_enabled, product_id, display_time, next_time_display, open_product_page` (`PurchaseNotificationController.php`). | NONE |
| FreeShippingPopup / BoostSales / SkipCart / QuickCheckout | Storefront UX addons, `web` routes only. | NONE |

Classification: coupon application = EXISTING_UNVERIFIED (endpoint exists; shape not read here); everything else AWAITING_STORE_SYRIA or N/A for the customer app.

---

## 11. Spin-to-win and lottery — web only
- **SpinToWinReward**: `spin_customers(name,email,is_used,winner_value,number,store_id)` (`2024_09_11_083548…`), `spin_to_win_labels`. Storefront routes under `web` only: `GET spintowinreward-create/{slug?}`, `POST spintowinreward-store/{slug?}`, `POST manage-winner-customer/{slug?}`, `POST manage-customer-data/{slug?}` (`src/routes/web.php:22-29`). `store` (`SpinToWinRewardController.php`) saves the spin result. `WinnerCustomer` awards an existing `Coupon` and emails template `'Lucky Winner'`. API: NONE.
- **LotteryPrizes**: `lottery_settings`, `purchase_tickets` (customer_id, contact, address, amount, payment_type, store_id), `lottery_customers` (ticket, status, email_sent) (`src/database/migrations/*`); public `web` routes `/{storeSlug}/lottery-product/{product_slug}`, `lottery-form/…`, `POST lottery-form-data`, refund variants, gateway callbacks (`src/routes/web.php:32-59`). API: NONE.

---

## 12. Product compare — web only
- `product_compares(product_id string, customer_id string, store_id)` (`2024_09_10_061552…`); model `ProductCompare`.
- Routes (`src/routes/web.php:20-23`, `web` only): `GET {slug}/product-compare-list`, `GET /{storeSlug}/product_compare/{product_slug}`, `ANY /{storeSlug}/product_compare_remove/{id}`. `addProductCompare` and `product_compare` require `auth('customers')` and cap the list at 2 (`ProductCompareController.php`).
- API: stub (`src/routes/api.php:17-18`, `auth:sanctum` prefix `v1`). Classification: AWAITING_STORE_SYRIA; trivially client-side in the app.

---

## 13. Recently viewed — admin-curated, API is "latest products"
- Addon table `recently_viewed_products(product_id, default_time, customer_id, store_id)` (`2024_09_19_115024…`) but rows are created only by the **merchant** (`RecentlyViewedProductsController::store` `:56-79`, `getCurrentStore()`, no `customer_id`); storefront popup shows all store rows when setting `enable_recently_view_product=='on'` (`ViewComposer.php:33-39`). No storefront insert site (grep `RecentlyViewedProduct::` outside the addon → only `BulkDeleteTenantGuard.php:199`).
- API `POST {slug}/recent-product` / `recent-product-guest` (`routes/api.php:118-119`) → `ApiController.php:6539-6553`: `Product::where('store_id')->where('product_type', null)->orderBy('id','DESC')->limit(10)->paginate(10)` — newest products, not per-customer. Related: `releted-product` (`:6555-6588`, same category).
- Classification: the app's "recently viewed" = keep client-side (EXISTING_WORKING locally); server-side history AWAITING_STORE_SYRIA.

---

## 14. Subscribe / newsletter
- Table `newsletters(customer_id, email, store_id)` (`2023_12_18_032417…`); model `app/Models/Newsletter.php` (only a `Subscribe()` view helper, `:13-17`). Admin list/export `routes/web.php:1140,1177`.
- **API** `POST {slug}/subscribe` (`routes/api.php:126`) → `ApiController.php:6631-6662`: `email` required + **`unique:newsletters`** (global, so the same email cannot subscribe to two stores; returns status 0 "The email has already been taken."); `customer_id` = `auth('customers')->id` or `'0'`; `store_id` set. Requires bearer (CustomAuth). Success `['message' => 'Subscribe added successfully.']`. → EXISTING_UNVERIFIED (works for a token-holder; guest token question open).
- Web: `POST add-newsletter` (`routes/customer.php:299`) is a known-broken write path (functional, INFERRED, low severity). `POST newsletter` → `NewsletterController::store` (`routes/web.php:1297`) is correct (`customer_id`, `store_id`). Subscribe addon `resource subscribe` (`src/routes/web.php:19-21`, `web` only; `SubscribeController.php:34-66`).

---

## 15. Per-feature summary matrix

| Feature | Model / table | Web route (customer-facing) | Customer API route | Reusable service | App classification |
|---|---|---|---|---|---|
| Merchant push | `StoreDevice`/`store_devices`, `StoreNotification`/`store_notifications` | — | `/api/admin/store/fcm-token`, `/api/admin/notification` (merchant token) | `StoreNotificationService`, `FirebaseNotificationService` | N/A (merchant app) |
| Delivery push | `DeliveryBoyDevice`, `DeliveryBoyNotification` (no migration) | — | `/api/admin/register-device`, `notifications*` (deliveryboy token) | `DeliveryBoyNotificationService`, `DeliveryFirebaseNotificationService` | N/A |
| Customer push | `customers.firebase_token` only | — | token accepted on `register`/login via field `token`; no list/send | none | AWAITING_STORE_SYRIA |
| Back-in-stock notify | `NotifyUser`/`notify_users` (FK users) | — | `POST {slug}/notify_user` | `Utility::sendFCM` (legacy) | BROKEN |
| Email/SMS/WhatsApp templates | `EmailTemplate`, `EmailTemplateLang`, `UserEmailTemplate`, SMS `Notification`, `WhatsappMessage` | — | NONE | `Utility::sendEmailTemplate`, `send_twilio_msg` | N/A (server side effects) |
| Loyalty (core) | `settings` keys, `orders.reward_points`, `app_settings` page `loyality_program` | `GET {slug}/reward-list` | `POST {slug}/loyality-program-json`, `POST {slug}/loyality-reward`; admin `loyalitysetting`/`getloyalitysetting` | `Utility::loyality_program_json` | PARTIAL |
| Club points | `RewardClubPoint`/`reward_club_points`, `customers.total_club_point` | `POST {storeSlug}/apply-points` (registered merchant-side) | NONE | `AddRewardClubPointLis` | AWAITING_STORE_SYRIA |
| Customer wallet | none (merchant `StoreWallet` only) | — | NONE (admin `/wallet/*` only) | none | AWAITING_STORE_SYRIA |
| Chat | Lynomia (11 models), Wizzchat/Tawk settings | storefront widgets | NONE | none for clients | AWAITING_STORE_SYRIA |
| Support tickets | `SupportTicket`, `SupportConversion` | `support-ticket`, `add-ticket`, `store-ticket`, `support-ticket/{tid}` reply, … | NONE | none | AWAITING_STORE_SYRIA |
| Contact us | `Contact`/`contacts` | `contact-us`, `POST contact/save`, `POST contacts/{slug?}` | NONE (`extra-url` has vendor URLs) | none | AWAITING_STORE_SYRIA |
| Blog | `Blog`, `BlogCategory` | `blog`, `article/{slug}`, `blogs/filter/view` | NONE | none | AWAITING_STORE_SYRIA (WebView viable) |
| FAQ / pages | `Faq`, `Page` | `faq`, `page/{page_slug}`, `privacy-policy`, `about` | NONE | none | AWAITING_STORE_SYRIA (WebView viable) |
| Reviews | `Testimonial`/`testimonials` (API), `ProductReview`/`product_reviews` (web), `OrderReviews` | `/{storeSlug}/product-review…`, `order-review/{slug}/{order?}` | `product-rating`, `random_review`, `add-review`; `landingpage.reviews` | `Testimonial::AvregeRating` | PARTIAL |
| Product questions | `ProductQuestion`/`product_questions` | `question/{id}`, `more_question/{id}`, `POST product-question` | NONE | none | AWAITING_STORE_SYRIA |
| Product enquiry | `ProductEnquiry` | `POST /{storeSlug}/product-enquiry` (login) | NONE | none | AWAITING_STORE_SYRIA |
| Coupons / coupon email | `Coupon`, `CouponEmail` settings | `/{storeSlug}/coupons` | `apply-coupon` | `CouponEmail::sendCouponEmail` | EXISTING_UNVERIFIED (apply) |
| Campaigns / Marketing addons | `Campaigns`, vCard models | merchant | NONE | — | N/A |
| Abandoned cart/wishlist | `Cart`, `Wishlist` + email templates | admin triggers | NONE | `sendEmailTemplate('Abandon Cart'/'Abandon Wishlist')` | N/A |
| Spin-to-win | `SpinCustomer`/`spin_customers` | `spintowinreward-store/{slug?}` etc. | NONE | — | AWAITING_STORE_SYRIA |
| Lottery | `LotterySetting`, `PurchaseTicket`, `LotteryCustomer` | `/{storeSlug}/lottery-*` | NONE | — | AWAITING_STORE_SYRIA |
| Product compare | `ProductCompare`/`product_compares` | `product-compare-list`, `product_compare/{slug}`, `product_compare_remove/{id}` | NONE | — | AWAITING_STORE_SYRIA (client-side OK) |
| Recently viewed | `RecentlyViewedProduct` (admin-curated) | popup only | `recent-product(-guest)` = latest 10 | — | client-side |
| Newsletter | `Newsletter`/`newsletters` | `add-newsletter` (broken), `newsletter` (OK), addon `subscribe` | `POST {slug}/subscribe` | — | EXISTING_UNVERIFIED |

---

## 16. Register observations surfaced by this read (for the register)

Security-relevant observations from this read (authorization, tenancy, input-trust and secrets-handling areas) are not reproduced here: details withheld from the public repository (D-023). The non-sensitive functional observations are listed here (all CONFIRMED in code unless marked):
- Newsletter web write path: the web footer route `add-newsletter` is a known-broken write (INFERRED runtime failure, low severity); `newsletter.store` is the working alternative.
- Unmigrated live tables: `delivery_boy_devices`, `delivery_boy_notifications`, `store_wallets`, … (`_gate_f_pending/README.md:32-55`).
- Vendor leftovers: `extra_url` ships vendor social URLs (rajodiya/workdo) — `ApiController.php:6393-6396`.

---

## 17. What this means for the Flutter app (repo A) — recommendations, not deletions
- Keep every engagement feature; classify per matrix above. Nothing here justifies deletion; the brief's "preserve features" rule applies.
- Push: keep `firebase_messaging` and keep sending the FCM token as `token` on `{slug}/register` and login so it is persisted; mark the notification centre and any topic subscription as AWAITING_STORE_SYRIA; do **not** call `notify_user` for push registration.
- Loyalty: `loyality-program-json` is the read to use (its output is unverified, see §3.1); an adapter must scope `point` and `reward_history` per customer and store. No redemption API.
- Wallet, chat, tickets, contact, blog, FAQ, pages, Q&A, compare: AWAITING_STORE_SYRIA; blog/FAQ/pages/contact can be bridged via WebView to `/{slug}/blog`, `/{slug}/faq`, `/{slug}/page/{slug}`, `/{slug}/contact-us` (INFERRED; the themed web routes are public).
- Reviews: use `product-rating`; an adapter must return store-scoped, de-duplicated reviews, and the app treats review text (including `random_review` output) as untrusted user content.
- Newsletter: `{slug}/subscribe` works for authenticated customers; expect "email already taken" across stores.

---

## 18. Open questions
1. Which bearer token should a **guest** present to `*-guest` routes now that `CustomAuth` rejects anonymous calls? Is there a store/app token minted by `POST {slug}/` (`base_url`) or by the merchant app? Not determinable here.
2. Do `delivery_boy_devices`, `delivery_boy_notifications`, `store_wallets` exist in production (no migrations)? Needs a DB dump / maintainers.
3. Is a customer push channel planned (which Firebase project — `FIREBASE_PROJECT_ID` is the merchant app's)? The app currently points at project `[legacy:fb_project_id_current]`; Store Syria's project ids are env-only (values not read).
4. Is `AddRewardClubPoint` intended to fire on API orders? Today it does not.
5. Will Lynomia expose any customer-facing chat (web widget or API)? The current design is merchant-inbox only; `lynomia_marketing_optin` is the only customer-visible hook.
6. Does `POST {slug}/product-detail` embed questions/reviews? Not read in this pass (method body not inspected).
7. Are the WorkDo addon `src/routes/api.php` stubs (`auth:api` / `auth:sanctum v1`) ever registered? If so they expose `GET /api/v1/<module>` returning the token's user — harmless but noisy (UNKNOWN; providers not read).
