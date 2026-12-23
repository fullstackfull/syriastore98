# Compatibility matrix (R08, R09), 2026-12-22

What each part of Store Syria expects from the others, and how it was checked. "Measured" means run or read on
`claude/focused-shannon-23zfkl`; nothing here was tried on the live server.

## 1. Clients against the server

| Client | Calls | Against the routes | How |
|---|---|---|---|
| Merchant app (`StoreSyria_app98`) | 159 different paths of `api/admin` | Each has a route. 171 call sites were found with their verb, and the verb fits, except for one constant that is used with three verbs on purpose (`deliveryBoyIdUrl`, with the number added behind it) | Script over the Dart source and `route:list`; shapes by the `Contract` suite |
| Customer app (`mobile/white-label`) | 40 calls of the Store Syria adapters | Each has a route of `api/v1/{store}` with that verb; `checkout/quote` is new with this review | The same script; and a real purchase, see section 3 |
| Shop pages (web) | Session routes in `routes/web.php` and `routes/customer.php` | The same rules for delivery, coupons and totals as the app since this review | Two purchases in a real browser |
| App Builder | Its doors under `api/admin/app-studio` | The merchant app's screens use them; they are only on this branch, so the merchant app must not be released before the server | `tests/Feature/AppStudio`; two real apps generated |

Routes of `api/v1` that no screen uses yet: `cart/check`, `categories` (the app reads them from `config`), `loyalty/reward`,
`orders/returns`, `payment-methods`, `session`, `shipping-charge` (the quote replaces it). They are tested on the server.

## 2. The rules both sides have to share

| Subject | Rule | State |
|---|---|---|
| Envelope | `{status, message, data}`. A refusal is HTTP 200 with `status: 0`; `data.code` names it on `api/v1` | Kept. 401 only for a missing or invalid token, because the merchant app signs out on any 401. A lapsed subscription answers 403 |
| Message | In the language of the request | **Fixed.** The customer app never named its language, so a shopper always read English; it also showed the word "fail" instead of the reason |
| Money | Text or number with the decimals of the store; the server works out every total | **Fixed.** The app shows the server's quote and sends the total it showed; another total is refused with `total_changed`. The price of an option lost its cents |
| Nullable fields | Names of places, pictures, brand, option | The adapters accept null. The stock of an option was always null: **fixed** |
| Pages | Orders 10 a page, products at most 50 a page | Kept |
| Sign-in | Sanctum token, no expiry | Known and open: `docs/security/P01-TOKEN-EXPIRY-PROPOSAL.md` |
| Session | None on `api/v1`; the web basket belongs to a cookie or an account | Kept |
| Which store | The name in the address. The customer comes from the token and must belong to that store | Kept; proved with two stores |
| Time zone | `APP_TIMEZONE`, default UTC. Two models and `helper.php` set `Asia/Kolkata` for the whole process | Known deferral, `R-FINAL-REVIEW-2026-12-22.md` |
| Languages | Arabic and English | Kept |
| Currency | The store's own | Kept; the app has no list of currencies of its own |
| Product | Number and `slug`; both open the same page | Kept |
| Option of a product | Its own number, not its name | **Fixed.** The app sent the wrong thing, so a product with options could not be bought |
| Places | Numbers from `geo/*`; the country, state and city must belong together | **Fixed** on both sides |
| Basket line | The server's number of the line | **Fixed.** Lowering a quantity right after raising it did nothing |
| Order | The server's number; a shopper sees only their own | Kept |
| Version | `v1` in the address. The older doors (`api/{store}/...`, `api/admin/...`) keep their shapes | Kept |

## 3. Runs against a real server

`tests/Support/bin/run-customer-app-journey.php` makes a shop in a real MariaDB, starts Laravel, and buys: first with the
customer app's own code (sign up, address, option, coupon, quote, order, history, cancel, password reset), then in a browser,
signed in and as a guest. It then checks totals, stock, coupon use and owner in the database. All checks pass. No mock is involved.

Not run: the one-page checkout of the bundled SkipCart module in a browser. The script it shares with the normal
checkout was changed with it in mind, and that is all that can be said about it.

## 4. Around it

| Part | Version or rule | Checked |
|---|---|---|
| PHP | `^8.2`; 8.3 is what was tested | Every suite on 8.3.6. Needs `max_input_vars`, upload sizes and memory from `deployment/php.ini.example` |
| Laravel | 12.78 | Raised from 12.75 in this review for published security notices, with Symfony 7.4.27, Guzzle, commonmark and phpseclib |
| WorkDo modules | 70 under `packages/workdo` | Not changed, except the own module LynomiaChat |
| Database | MySQL 8 or MariaDB 10.11 | The 138 `verify-*-on-mysql.php` scripts, on MariaDB 10.11.14. MySQL 8 itself: in CI only |
| Cache, session, queue | The `database` drivers; Redis is not needed | A deploy must never run `cache:clear`. Payment claims now survive it anyway |
| Queue worker | `deployment/systemd/storesyria-queue.service` | Mails are queued: without a worker nobody gets one |
| Scheduler | One line of cron, nine commands | `deployment/crontab.example` |
| Storage | Local disk, or an S3-like one | App Builder keeps its archives on a private disk |
| Web server | Apache or nginx, web root is the repository | The deny rules in `docs/security/p1-sec-40-*` are required |
| Node | Only for the browser checks | The merchant and shop pages need no build |
| Firebase | One file per platform in App Builder; it must name the app's own identifier | Checked at upload and again in the generator. Without a file the app is built without notifications |
| Payment and sign-in services | Per store, in the merchant's settings | No live call was made. The customer app offers cash on delivery only |
| Merchant app | Flutter 3.47.7, Dart 3.11 or later | Tests and `analyze` |
| Customer app | Flutter 3.47.7, Android SDK 36, Java 21, Gradle 8.14.3 | Tests, `analyze`, and a debug app built in CI from a generated package. iOS needs a Mac and was not built |
| Generator | A compiled Dart program, `APP_STUDIO_GENERATOR_COMMAND` | Two apps generated with their own name, identifier and store address, 4,795 checks on the archives |
