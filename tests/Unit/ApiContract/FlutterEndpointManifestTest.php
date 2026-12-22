<?php

namespace Tests\Unit\ApiContract;

use PHPUnit\Framework\TestCase;

/**
 * THE CROSS-REPO CONTRACT CHECK WAS CHECKING A STALE SNAPSHOT.
 * =============================================================================================
 *
 * WHAT THE CI STEP CLAIMS. .github/workflows/ci.yml runs
 * tests/Support/ApiContract/bin/check-contract.php on every push and pull request, under the
 * heading "the shipped Flutter app must not be broken", and the reasoning is sound: the admin
 * app compiles its endpoint paths into a binary that is already on merchants' phones, so a
 * server-side rename breaks every installed copy and shows up only as 404s in a log.
 *
 * WHAT IT ACTUALLY CHECKED. Only the endpoints listed in the COMMITTED manifest
 * tests/Support/ApiContract/manifests/flutter-endpoints.json, which has no Flutter checkout to
 * compare itself against -- that is the whole point of committing it, and it is also its
 * weakness. MEASURED on this branch, by copying repo B's lib/utils/base_api.dart from
 * p1f/agent4-flutter into a fixture directory and re-running the generator:
 *
 *     committed manifest : 89 endpoints
 *     regenerated        : 92 endpoints
 *     MISSING FROM THE COMMITTED MANIFEST:
 *         createOrderNoteUrl     /orders/notes/create
 *         deleteOrderNoteUrl     /orders/notes/delete
 *         updateOrderStatusUrl   /orders/update-status
 *
 * So three endpoints the app really calls were outside the gate. Renaming or removing any of the
 * three in routes/api.php would have passed CI and 404'd on every installed phone -- and these
 * are not obscure: they are the order-note write, the order-note delete and the order-status
 * update, and all three were newly gated with custom.auth this phase, i.e. exactly the endpoints
 * that moved.
 *
 * The committed server-side snapshot was stale in the same way: server-api-routes.json recorded
 * 209 routes including /api/delivery-syria/zid-statuses-test, which repo A had already deleted
 * (it is present at main:routes/api.php:381 and absent from the integration branch). 208 now.
 *
 * NOTHING WOULD HAVE NOTICED. The CI comment on the sibling auth-coverage step says
 * "AdminApiSurfaceTest now PINS the manifest's contents, so the file cannot drift from reality
 * again without a test failing". That is true, and it is true of a DIFFERENT manifest:
 * AdminApiSurfaceTest reads admin-auth-coverage-baseline.json (AdminApiSurfaceTest.php:430) and
 * nothing else. Measured: the full Security suite passes both before and after this
 * regeneration, so no test was pinning flutter-endpoints.json at all.
 *
 * WHAT THIS FILE CAN AND CANNOT DO -- stated plainly, because an overstated guard is how the
 * drift above survived.
 *
 *   IT CAN catch a hand-edit, a partial regeneration, or a dropped entry: the field-to-path map
 *   is pinned whole, so any change to the committed manifest that was not deliberate reddens.
 *
 *   IT CANNOT tell whether the manifest is CURRENT with repo B. There is no Flutter checkout in
 *   this repository and no network in this job, so "the app added an endpoint and nobody
 *   regenerated" is undetectable from here, and this file must not be read as covering it.
 *   Closing that gap needs a step with BOTH repositories present:
 *       php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>
 *       git diff --exit-code tests/Support/ApiContract/manifests/
 *   which is a cross-repo CI job, and is recorded as an owner action in
 *   docs/STABILIZATION-REGISTER.md rather than claimed as done.
 */
class FlutterEndpointManifestTest extends TestCase
{
    private function manifestPath(): string
    {
        return dirname(__DIR__, 3) . '/tests/Support/ApiContract/manifests/flutter-endpoints.json';
    }

    private function manifest(): array
    {
        $path = $this->manifestPath();

        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($decoded, 'flutter-endpoints.json is not valid JSON: ' . json_last_error_msg());

        return $decoded;
    }

    /**
     * The three that were missing, named individually rather than counted. A count alone would
     * go green again if three different entries were dropped and three others added.
     */
    public function test_the_three_endpoints_the_manifest_had_lost_are_present(): void
    {
        $paths = array_column($this->manifest()['endpoints'], 'path', 'field');

        foreach ([
            'createOrderNoteUrl'   => '/orders/notes/create',
            'deleteOrderNoteUrl'   => '/orders/notes/delete',
            'updateOrderStatusUrl' => '/orders/update-status',
        ] as $field => $path) {
            $this->assertArrayHasKey(
                $field,
                $paths,
                $field . ' is missing from flutter-endpoints.json. The app calls it, so the '
                . 'cross-repo contract check is not covering it and a rename of ' . $path
                . ' would 404 on every installed phone without failing CI. Regenerate: '
                . 'php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>'
            );

            $this->assertSame($path, $paths[$field], $field . ' no longer points at ' . $path . '.');
        }
    }

    public function test_the_endpoint_count_is_the_measured_one(): void
    {
        $this->assertCount(
            159,
            $this->manifest()['endpoints'],
            /*
             * 92 -> 94 on 2026-11-27 [SUPPORT-002], and it was a REGENERATION rather than an
             * edit: `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B's branch `claude/magical-bardeen-b04pbh`.
             *
             * THE DELTA, both additions and both GETs:
             *     announcementsUrl   /announcements
             *     helpTopicsUrl      /help-topics
             *
             * Repo A declares both inside `Route::prefix('admin')` in the same change, so they are
             * `api/admin/announcements` and `api/admin/help-topics`, and `server-api-routes.json`
             * moved 208 -> 210 in step. `SUPPORT-002` is contextual help and announcements on the
             * web AND Flutter, and a merchant who only uses the app had NO announcement surface at
             * all -- `CTRL-003` shipped the web banner and left `api/admin` untouched.
             *
             * The two new query FRAGMENTS (`langUrl`, `andSurfaceUrl`) are in the manifest's
             * `fragments` list, which this count does not cover.
             *
             * 94 -> 95 on 2026-11-30 [ORD-008], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B's branch `claude/youthful-heisenberg-02sy7g`.
             *
             * THE DELTA, one addition, a POST:
             *     updateFulfilmentStageUrl   /orders/fulfilment-stage
             *
             * The picked/packed fulfilment-stage WRITE. `ORD-008` shipped the read side -- those
             * four keys on `vieworder` -- and the write only on the web door, which needs a
             * session, so the admin app could see a stage and not move one. The route is declared
             * inside `Route::prefix('admin')` in the same change with `custom.auth` +
             * `AdminApiLog`, so it is `api/admin/orders/fulfilment-stage`, and
             * `server-api-routes.json` moved 210 -> 211 in step. Repo B's own contract
             * (`test/contract/endpoint_contract_test.dart`, 86 -> 87) and its published mirror
             * moved in the same pass.
             *
             * 95 -> 95 on 2026-12-13 [P02-K8 / P02-K12 / lane K], and a REGENERATION rather than an
             * edit: `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B at `611b442` (`claude/admiring-goldberg-74e7u4`).
             *
             * THE COUNT DID NOT MOVE AND THAT IS THE INTERESTING PART: seven live constants
             * ARRIVED and six LEFT, so a count-only pin reads as "nothing happened" over a
             * thirteen-field change. The map hash below is what moved, which is why this file pins
             * both and why the delta is written out here rather than inferred from the number.
             *
             *     ARRIVED (live)                 LEFT (all six commented out, ruling `D-31`)
             *     productBrandListUrl            getCodPaymentUrl
             *     productLabelListUrl            codPaymentUrl
             *     notificationMarkReadUrl        getBankPaymentUrl
             *     notificationMarkAllReadUrl     bankPaymentUrl
             *     recordCodCollectionUrl         getStripePaymentUrl
             *     recordOrderShipmentUrl         stripePaymentUrl
             *     updateOrderShipmentStateUrl
             *
             * A seventh field CHANGED STATE rather than arriving: `reviewStatusUrl` went
             * `commented: true` -> `false`, i.e. the app started calling `/reviewstatus`. Its PATH
             * was already in the map, so the hash below does not move for it — `commented` is not
             * part of the field-to-path projection. The endpoint-coverage case above is what
             * covers that transition.
             *
             * `server-api-routes.json` moved 211 -> 221 in step: the seven above plus
             * `/api/admin/cod-collection-confirm` (the courier's own door, which this app does not
             * call and correctly has no constant for) and two more declared since.
             *
             * WHY THE MANIFEST WAS THREE WEEKS STALE AND NOTHING SAID SO: regenerating is a
             * cross-repo act and the Flutter side cannot do it — `docs/evidence/
             * api-contract-manifests-2026-12-06/README.md` in repo B records the lane that
             * measured the drift, could not write this repository, and handed over these two
             * values. They are the ones measured here.
             *
             * 95 -> 97 on 2026-12-13 [P02-K8 / lane K], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, two additions, both POSTs:
             *     addProductBrandUrl   /addproductbrand   (multipart: `logo` is required)
             *     addProductLabelUrl   /addproductlable   (the server's spelling, not a typo here)
             *
             * CREATING a brand or a label from the product form. Repo A declared NINE brand/label
             * routes inside `Route::prefix('admin')` and this app could reach only the two LIST
             * ones, so a store with no brands showed an empty picker and the merchant had to open
             * the web admin mid-task. These are the two the form needs; rename, delete and the
             * status/popular toggles stay unreachable on purpose, which is a scope decision and
             * not an omission. No route was added on the server side -- the doors already
             * existed, which is why `server-api-routes.json` does NOT move with this one.
             *
             * Repo B's own contract moved in the same pass (`endpoint_contract_test.dart`
             * 94 -> 96, and `client-endpoints.json` with it), so neither side can drift alone.
             *
             * 97 -> 99 on 2026-12-13 [INV-002 / lane K], the same regeneration command against the
             * same repo on `lane/k-flutter-1797156202`.
             *
             * THE DELTA, two additions covering THREE doors:
             *     stockHoldsUrl         /stock-holds                 (GET lists, POST places --
             *                                                         one URI, two verbs, which
             *                                                         the server's route comment
             *                                                         records as not colliding
             *                                                         because the replacement rule
             *                                                         is per method+URI)
             *     stockHoldReleaseUrl   /stock-holds/{hold}/release   (POST)
             *
             * RESERVED STOCK. The server published all three doors with the note that *"no
             * installed copy of the app calls it yet"*, so a merchant holding only a phone could
             * not see which units were promised, could not free units a stale reservation was
             * freezing, and could not promise any -- the whole screen existed in the browser
             * alone. Again NO route was added here, so `server-api-routes.json` does not move:
             * it reads 221 before and after, which is itself the evidence that this is a client
             * closing a gap rather than a new surface.
             *
             * THE RELEASE FIELD CARRIES THE SERVER'S `{hold}` PLACEHOLDER VERBATIM, and that is
             * load-bearing: `ContractChecker::resolve()` matches a route-parameter segment
             * against anything, so the constant resolves EXACTLY against the registered URI and a
             * rename on the server reddens `check-contract.php`. A path assembled in Dart from a
             * bare id would have been invisible to that gate. It is repo B's only parameterised
             * endpoint constant, which is why the convention is written down here as well as
             * there.
             *
             * 99 -> 102 on 2026-12-13 [MKT-005 / GAP-191 and ORD-008 / lane M], the same
             * regeneration command against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, three additions, all GETs:
             *     customerSegmentsUrl      /customer-segments
             *     customerSegmentTierUrl   /customer-segments/{segment}/tier
             *     orderPickListUrl         /orders/pick-list
             *
             * **AND `server-api-routes.json` MOVES WITH THIS ONE -- 221 -> 224 -- WHICH IS THE
             * DIFFERENCE FROM EVERY DELTA ABOVE.** The previous five were a client closing a gap
             * against doors that already existed; these THREE ROUTES DID NOT EXIST. Both parity
             * items were reported as residuals by an earlier lane precisely because neither had an
             * `api/admin` door: the membership tier was declared only inside `routes/web.php`'s
             * panel group, and the wave pick list was a web GET returning a Blade keyed on
             * `?orders[]=`. So the route count moving is the evidence that this is a new SURFACE
             * rather than a new caller, and the two numbers say which kind of change a delta was.
             *
             * THREE CONSTANTS FOR TWO ITEMS, and the third is not padding: nothing in repo B
             * carried a segment id -- measured before either door was written, the string `segment`
             * occurred in three files of its `lib/` and in none of them as an identifier -- so a
             * tier endpoint without a LIST endpoint is a screen a merchant cannot open. The list
             * mirrors `CustomerSegmentController::index()`, which has shipped on the web since
             * `MKT-004`.
             *
             * `customerSegmentTierUrl` CARRIES A `{segment}` PLACEHOLDER for the reason the release
             * field's note above gives, and it is now repo B's SECOND parameterised constant, so
             * that note's "only" is history.
             *
             * 102 -> 104 on 2026-12-15 [INV-001 / INV-002, P04-P4-02 gap (b)], the same
             * regeneration command against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, two additions, both GETs:
             *     warehousesUrl        /warehouses
             *     warehouseStockUrl    /warehouses/stock
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 224 -> 226 -- so by the rule the
             * previous delta wrote down, this is a new SURFACE rather than a new caller. It is:
             * `routes/api.php` held ZERO warehouse routes before this change (measured by grep
             * over the whole file), while the web panel has shipped `warehouses.index`,
             * `.stock`, `.allocate` and `.transfer` since Phase 04. A merchant holding only the
             * app could not see WHICH warehouse held the units they were selling.
             *
             * **THAT PARAGRAPH SAID THE WRITES WERE "ABSENT BY DECISION" AND ENDED BY NAMING
             * THIS DOCBLOCK AS WHERE A LATER CHANGE WOULD SAY OTHERWISE. IT IS BELOW.** Its
             * reasoning, kept: *"`warehouses.allocate` and `.transfer` rest on `lockForUpdate()`,
             * which compiles to NOTHING on SQLite, so no test in this repository can fail for the
             * concurrency guarantee those doors would be published on."* True, and it does not
             * follow -- the doors call mutators the WEB panel has called since `INV-001`, whose
             * locks are measured on MariaDB by two harnesses this repository already shipped.
             *
             * 104 -> 106 on 2026-12-15 [INV-001 / INV-003, the write half], the same regeneration
             * command against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, two additions, both POSTs:
             *     warehouseAllocateUrl    /warehouses/stock/{product}
             *     warehouseTransferUrl    /warehouses/transfer/{product}
             *
             * `server-api-routes.json` MOVES WITH THIS ONE TOO -- 226 -> 228 -- so again a new
             * SURFACE and not a new caller. **AND BOTH ARE PARAMETERISED, which the two READ
             * doors were not:** `{product}` is a PATH segment and `ContractChecker::resolve()`
             * does see those, unlike the query values named in the paragraph below. The two
             * harnesses were re-run before the doors were declared: `verify-warehouse-allocation-on-mysql`
             * 18 checks / 0 failures, `verify-warehouse-transfer-on-mysql` 16 checks / 0 failed,
             * both exit 0 on MariaDB 10.11.14.
             *
             * NEITHER CONSTANT IS PARAMETERISED. `/warehouses/stock` takes `?page=` and
             * `?product_id=` as QUERY values, which `ContractChecker::resolve()` never sees --
             * the path resolves exactly, and the pagination contract is pinned by
             * `Inv001WarehouseApiContractTest` instead.
             *
             * 106 -> 109 on 2026-12-15 [INV-003, stocktake and adjustment]:
             *
             *     stocktakeUrl         /stocktake          (GET -- the catalogue with each line's
             *                                               recorded, available and held figures)
             *     stocktakeCountUrl    /stocktake/count    (POST -- "I counted the shelf")
             *     stocktakeAdjustUrl   /stocktake/adjust   (POST -- damaged, lost, found, returned)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 228 -> 231 -- so the pair again says
             * a NEW SURFACE on `api/admin` rather than a new caller of a door that already existed.
             *
             * AND THE SURFACE IS OLDER THAN THE DOORS, which is this delta's whole shape. The web
             * panel has had `StocktakeController` with `stocktake`, `stocktake/count` and
             * `stocktake/adjust`, their Blade views and `StockCorrections`' audit history since
             * 2026-12-06; `routes/api.php` held ZERO stocktake routes before this change, measured
             * by `php artisan route:list --path=api/admin/stocktake` returning nothing. So a
             * merchant holding only repo B could read a stock figure and had no way to correct it
             * from the device in their hand while standing at the shelf. `INV-003` is literally
             * «حركات مخزنية وجرد وتحويلات وتسويات» -- movements, STOCKTAKES, transfers and
             * ADJUSTMENTS -- and the stocktake and adjustment halves were the ones with no door.
             *
             * NO NEW SERVICE AND NO NEW ARITHMETIC CAME WITH THEM. `StocktakeApiController` holds
             * not one stock write and not one sentence of its own: the figures come from
             * `InventoryFigures::forLine()`, the writes from `ProductStockService`, the vocabulary
             * from `StocktakeOutcomes`, the history from `StockCorrections` and the gate from
             * `StocktakeController::permits()` -- the web twin's own, promoted to `public static`
             * so the limb ORDER lives in one place. The two outcomes that ARE new,
             * `NOT_AUTHORISED` and `NO_STORE`, exist because this door answers a refusal in the
             * same envelope as a success and `outcome` is the only discriminator; both reuse the
             * panel's existing `ar.json` sentences.
             *
             * NONE OF THE THREE IS PARAMETERISED, so the parameterised count stays at FOUR. The
             * product and variant travel in the POST BODY and the store in `?store_id=`, and
             * `ContractChecker::resolve()` sees neither -- which is why the body's shape is pinned
             * by `Inv003StocktakeApiContractTest` rather than here.
             *
             * 109 -> 111 on 2026-12-16 [`GAP-1045`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, two additions, both GETs:
             *     merchantReleaseNotesUrl   /merchant-release-notes   (`J46`)
             *     myFeaturesUrl             /my-features              (`J47`)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 231 -> 233 -- so by the rule the
             * `MKT-005` delta above wrote down, this is a new SURFACE rather than a new caller. It
             * is: `routes/api.php` held ZERO release-note and ZERO feature-availability routes
             * before this change, measured by grep over the whole file, while `routes/web.php` has
             * shipped `merchant.release_notes` and `merchant.features` since the `J46`/`J47` work
             * of 2026-12-02.
             *
             * **AND `GAP-1045` NAMES THREE SURFACES WHILE THIS DELTA IS TWO, WHICH IS THE PART
             * WORTH WRITING DOWN.** The row's third -- the audience-targeted maintenance
             * announcements of `J45` -- was ALREADY CLOSED on both halves: `announcementsUrl`
             * entered this manifest in the `SUPPORT-002` delta above, and
             * `MerchantAnnouncements::feed()` has matched the audience through
             * `AnnouncementAudience::reaches()` since the `GAP-1300` fix. The row said otherwise
             * and was corrected rather than built twice; a reader comparing the row's "three" with
             * this "+2" would otherwise conclude one was dropped.
             *
             * NEITHER CONSTANT IS PARAMETERISED, so the parameterised count stays at FOUR. Both
             * take `?lang=` as a QUERY value, which `ContractChecker::resolve()` never sees -- the
             * paths resolve exactly, and the payloads are pinned by
             * `Gap1045ReleaseNotesAndFeaturesContractTest` instead.
             *
             * THE PATHS ARE LONGER THAN THIS FAMILY'S HABIT AND THAT IS DELIBERATE, not a stray
             * `merchant-` prefix: repo A's `routes/web.php` records `merchant-release-notes` NOT
             * `release-notes` (the operator's `platform/release-notes` is `J46`'s other surface)
             * and `my-features` NOT `features` (the vendored `LandingPage` module declares
             * `Route::resource('features', ...)`). `merchant-announcements` -> `announcements`
             * above went the other way because the short name was free there.
             *
             * 111 -> 113 on 2026-12-17 [`RET-003` / `RET-004`], and a REGENERATION rather than an
             * edit: `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, two additions:
             *     orderExchangesUrl        /order-exchanges   (GET -- this order's recorded exchanges)
             *     recordOrderExchangeUrl   /order-exchange    (POST -- record one against the order)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 233 -> 235 -- so by the rule the
             * deltas above wrote down, this is a new SURFACE rather than a new caller: `routes/api.php`
             * held ZERO exchange routes before this change, while `OrderController::order_exchange`
             * and its web route have recorded exchanges against a delivered order since `RET-003`. A
             * merchant holding only repo B could not serve an exchange from the device at the counter.
             *
             * NEITHER CONSTANT IS PARAMETERISED, so the parameterised count stays at FOUR. The order
             * id travels as `?order_id=` on the GET and in the POST BODY on the write, and
             * `ContractChecker::resolve()` sees neither -- which is why the row shape and the
             * never-401 refusal envelope are pinned by `OrderExchangeApiContractTest` instead.
             *
             * 113 -> 114 on 2026-12-17 [`RET-002`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     orderReturnsUrl   /order-returns   (the return-inspection worklist for the store)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 235 -> 236 -- so by the rule the deltas
             * above wrote down, this is a new SURFACE rather than a new caller: `routes/api.php` held
             * ZERO return-queue routes before this change, while `OrderReturnQueueController` and its
             * web route have shown the return-inspection worklist since `RET-002`. A merchant holding
             * only repo B could not work the return worklist from the counter.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. The state, page and
             * per-page travel as QUERY values (`?return_state=`, `&page=`, `&per_page=`), which
             * `ContractChecker::resolve()` never sees -- the path resolves exactly, and the envelope
             * and the no-money guarantee are pinned by `OrderReturnQueueApiContractTest` instead.
             *
             * 114 -> 115 on 2026-12-17 [`RET-002` WRITE], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a POST:
             *     orderReturnInspectionUrl   /order-return-inspection   (record one line's verdict)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 236 -> 237 -- a new SURFACE, the write
             * twin of the web panel's `order.return.inspection`, not a new caller: the read door
             * above lists the worklist, this one records a line's verdict, so `routes/api.php` gains
             * its first return-inspection WRITE route. A merchant holding only repo B could read
             * returns but could not clear a returned item from the counter.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. `lang` rides the query and
             * the order/line/verdict travel in the POST BODY, which `ContractChecker::resolve()`
             * never sees -- the recorded-verdict envelope, the no-money guarantee and the never-401
             * refusal are pinned by `OrderReturnQueueApiContractTest` instead.
             *
             * 115 -> 116 on 2026-12-17 [`ANA-002`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     orderStatusReportUrl   /order-status-report   (order count by status)
             *
             * `server-api-routes.json` DID NOT MOVE for this -- it went 237 -> 238 in the PAIRED
             * repo-A commit (`ANA-002` read door) that landed before this Flutter constant, so the
             * server route already existed when this caller was added. A new SURFACE, the admin-API
             * twin of the web order-status report, not a new caller of an old route.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. `lang` and the opt-in
             * `ss_period` ride the query, which `ContractChecker::resolve()` never sees -- the
             * counts/total/period envelope, the no-money guarantee and the never-401 refusal are
             * pinned by `OrderStatusAnalyticsApiContractTest` instead.
             *
             * 116 -> 117 on 2026-12-17 [`MKT-007`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     recoveryQueueUrl   /recovery-queue   (held recovery candidates, read-only)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 239 -> 240 -- a new SURFACE, the
             * admin-API twin of the web `RecoveryQueueController::index` abandoned-cart panel, not
             * a new caller of an old route: `routes/api.php` gains its first recovery-queue route.
             * The envelope lists held candidates and reports whether sending is enabled; it never
             * sends and carries no money. A merchant holding only repo B could not see which
             * baskets and payments were held for recovery.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. `lang` rides the query
             * and the opt-in `limit`/`offset` are plain query integers, which
             * `ContractChecker::resolve()` never sees -- the candidates/total/sending envelope, the
             * no-money guarantee and the never-401 refusal are pinned by
             * `RecoveryQueueApiContractTest` instead.
             *
             * 117 -> 119 on 2026-12-17 [`SAAS-001`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, TWO additions in one slice, both GET:
             *     subscriptionInvoicesUrl   /subscription-invoices   (the account's issued invoices)
             *     subscriptionInvoiceUrl    /subscription-invoice    (one invoice in full, ?number=)
             *
             * `server-api-routes.json` MOVES WITH THIS ONE -- 240 -> 242 -- a new SURFACE, the
             * admin-API twin of the web billing screen's invoice list and single-invoice view, not a
             * new caller: `routes/api.php` gains its first two subscription-invoice routes. A
             * merchant holding only repo B could not see what they had paid for their plan.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. `lang` rides the query and
             * the single door's `number` is an inline `?number=` fragment, which
             * `ContractChecker::resolve()` never sees -- the list/single envelopes, the money-IS-
             * present guarantee (an invoice is a statement, quoted as a two-place string) and the
             * never-401 refusal are pinned by `Saas001SubscriptionInvoicesApiContractTest` instead.
             *
             * 119 -> 120 on 2026-12-18 [`PRICE-006`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     priceExplanationUrl   /product-price-explanation   (explain how a price is calculated)
             *
             * **AND `server-api-routes.json` DID NOT MOVE -- it stayed at 242 -- WHICH IS THE WHOLE
             * SHAPE OF THIS DELTA.** Every delta since `MKT-005` moved both counts because the route
             * was new; this one moves only the client count, because repo A declared
             * `GET api/admin/product-price-explanation` under `PRICE-006` ITSELF, with the note that
             * no installed copy of the app called it yet. So the route already existed and this is a
             * CLIENT closing a gap against an existing door -- the pair of counts says which, the
             * same rule the `SUPPORT-002` and stock-hold deltas wrote down. The web panel has shown
             * the price-explanation preview since `PRICE-006`; a merchant holding only repo B could
             * not ask a product why it costs what it costs.
             *
             * NO NEW FRAGMENT: `id`, the optional `variant_id`/`qty` and `lang` all ride the query,
             * built inline in repo B's `price_explanation_repository.dart`, so its `expectedFragments`
             * does not move. The envelope -- `product`, `explanation` with its eleven documented keys,
             * `notes`, the money that legitimately travels and the `reconciled` flag -- is pinned by
             * `ProductPriceExplanationApiContractTest`, written before this client half.
             *
             * 120 -> 121 on 2026-12-18 [`INV-006`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     backorderPolicyUrl   /backorder-policy   (which products accept backorders, and when they restock)
             *
             * **AND `server-api-routes.json` DID NOT MOVE -- it stayed at 243 -- WHICH IS THE WHOLE
             * SHAPE OF THIS DELTA**, the same as `PRICE-006` above. Repo A declared
             * `GET api/admin/backorder-policy` under `INV-006(a)` ITSELF (which moved the server
             * count 242 -> 243), with the note that no installed copy of the app called it yet. So
             * the route already existed and this is a CLIENT closing a gap against an existing door.
             * The web panel has shown the backorder policy since `INV-006`; a merchant holding only
             * repo B could not see which products accept backorders or when they restock.
             *
             * NO NEW FRAGMENT: `per_page`, `page` and `lang` all ride the query, built inline in repo
             * B's `backorder_policy_repository.dart`, so its `expectedFragments` does not move. The
             * envelope -- `store_default`, `choices`, `products` with their four keys, the page window
             * and the `max_price` constant -- and the NO-MONEY guarantee (a backorder is a permission
             * and a date) are pinned by `BackorderPolicyApiContractTest`, written before this half.
             *
             * 121 -> 122 on 2026-12-18 [`PRICE-002(b)`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     priceListsUrl   /price-lists   (the store's configured price-list rows)
             *
             * **AND `server-api-routes.json` DID NOT MOVE -- it stayed at 244 -- WHICH IS THE WHOLE
             * SHAPE OF THIS DELTA**, the same as `PRICE-006` and `INV-006` above. Repo A declared
             * `GET api/admin/price-lists` under `PRICE-002(a)` ITSELF (which moved the server count
             * 243 -> 244), with the note that no installed copy of the app called it yet. So the
             * route already existed and this is a CLIENT closing a gap against an existing door. The
             * web panel has shown the price-list screen since `PRICE-002`; a merchant holding only
             * repo B could not see the configured prices their shoppers are charged against.
             *
             * NO NEW FRAGMENT: `per_page`, `page` and `lang` all ride the query, built inline in repo
             * B's `price_list_repository.dart`, so its `expectedFragments` does not move. The envelope
             * -- `rows` with their eleven keys, the page window, the trimmed `unit_price` string and
             * the `max_price` constant -- and the no-steering guarantee (no store/market/segment id is
             * sent, so a caller cannot steer which rows or market a basket is priced in) are pinned by
             * `PriceListApiContractTest`, written before this half.
             *
             * 122 -> 123 on 2026-12-18 [`PRICE-002(c)`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     storeMarketsUrl   /store-markets   (the store's markets)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 244 -> 245 -- WHICH IS THE OPPOSITE
             * SHAPE FROM THE TWO STEPS ABOVE**: this time repo A declared the new server route
             * `GET api/admin/store-markets` (`PRICE-002(c)`) in the SAME change as the client caller,
             * so both manifests move together. A new DOOR, not a client catching up to an existing
             * one -- the pair of counts says which kind of change this was. The web panel has shown
             * the markets screen since `PRICE-002`; a merchant holding only repo B could not see the
             * regions their price lists target.
             *
             * NO NEW FRAGMENT: `per_page`, `page` and `lang` all ride the query, built inline in repo
             * B's `store_market_repository.dart`, so its `expectedFragments` does not move. The
             * envelope -- `markets` with their six keys, `default_market_id`, the page window and the
             * `max_price` constant -- and the NO-MONEY guarantee (a market is a name, a handle and two
             * flags; the only number is a price-row count) and the no-naming guarantee (no `market_id`
             * is sent) are pinned by `StoreMarketApiContractTest`, written before this half.
             *
             * 123 -> 124 on 2026-12-18 [`INV-009(a)`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     inventoryUrl   /inventory   (the store's stock-levels catalogue)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 245 -> 246 -- the same SHAPE as
             * `PRICE-002(c)` above**: repo A declared the new server route `GET api/admin/inventory`
             * (`INV-009(a)`) in the SAME change as the client caller, so both manifests move together.
             * A new DOOR, not a client catching up to an existing one. The web panel has shown the
             * stock-levels screen since `INV-002`; a merchant holding only repo B could read a
             * reserved-stock ledger (`stock-holds`) but not the whole catalogue of
             * recorded/held/available figures a reorder decision needs.
             *
             * NO NEW FRAGMENT: `per_page`, `page` and `lang` all ride the query, built inline in repo
             * B's `inventory_repository.dart`, so its `expectedFragments` does not move. The door
             * REUSES the `StockHoldPayload::line()` shape the stock-holds door already emits -- the
             * admin app reads a line with the SAME `StockHoldLine` class, not a second parser. The
             * envelope -- `products` rows each carrying a `product` line and its `variants`, the
             * sixteen line keys, the `warehouses_installed`/`ledger_installed` flags, the page window
             * and the `max_price` constant -- plus the `INV-009` clamp (a negative recorded reads as
             * zero available) and the no-steering guarantee (no store id is sent) are pinned by
             * `InventoryApiContractTest`, written before this half.
             *
             * 124 -> 125 on 2026-12-18 [`SHIP-ZONES(a)`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     shippingZonesUrl   /shipping-zones   (the store's shipping zones + method names)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 246 -> 247 -- the same SHAPE as
             * `INV-009(a)` above**: repo A declared the new server route `GET api/admin/shipping-zones`
             * (`SHIP-ZONES(a)`) in the SAME change as the client caller, so both manifests move
             * together. A new DOOR, not a client catching up to an existing one. The web panel has
             * configured shipping zones since the WorkDo base; a merchant holding only repo B had no
             * way to read which zones and methods their store ships to.
             *
             * NO NEW FRAGMENT: `per_page`, `page` and `lang` all ride the query, built inline in repo
             * B's `shipping_zone_repository.dart`, so its `expectedFragments` does not move. The
             * envelope -- `shipping_zones` rows each carrying a zone name, a resolved country/state
             * region, the `method_names` list in CSV order, a `method_count`, the page window and the
             * `max_price` constant -- plus the NO-MONEY guarantee (a zone is a name, a region and a
             * list of method NAMES; no `cost` key travels) and the no-steering guarantee (no store id
             * is sent, method names confined through the store's own zone ids) are pinned by
             * `ShippingZoneApiContractTest`, written before this half.
             *
             * 125 -> 126 on 2026-12-18 [`MKT-005(a)`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     loyaltyProgrammeUrl   /loyalty-programme   (the merchant's loyalty rules + summary)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 247 -> 248 -- the same SHAPE as
             * `SHIP-ZONES(a)` above**: repo A declared the new server route
             * `GET api/admin/loyalty-programme` (`MKT-005(a)`) in the SAME change as the client
             * caller, so both manifests move together. A new DOOR, the Flutter twin of the web
             * loyalty screen, onto the same first-party `LoyaltyProgramme` authority; a merchant
             * holding only repo B had no way to read their loyalty rules or performance summary.
             *
             * NO NEW FRAGMENT: `lang` rides the query, built inline in repo B's
             * `loyalty_programme_repository.dart`, so `expectedFragments` does not move. The
             * envelope -- a `programme` block (configured flag, points-per-unit, point value and
             * redemption rules) and a `summary` block (members, earned/redeemed/outstanding and the
             * outstanding balance's value) plus `availability` in words -- is pinned by
             * `LoyaltyProgrammeApiContractTest`. NO per-shopper balance and NO ledger row travels,
             * and the only money (the point value and the outstanding value) is a server-composed
             * STRING; the authz door carries NO tenant-owner pass, mirroring the web twin's
             * `MarketingScreenAccess`.
             *
             * 126 -> 127 on 2026-12-18 [`INV-003`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     inventoryHistoryUrl   /inventory-history   (one product's stock-movement history)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 248 -> 249 -- the same SHAPE as
             * `MKT-005(a)` above**: repo A declared the new server route
             * `GET api/admin/inventory-history` (`INV-003`) in the SAME change as the client caller,
             * so both manifests move together. A new DOOR, the Flutter twin of the web history screen,
             * onto the same `StockHistory::forProduct` reader; a merchant holding only repo B could
             * not read a product's stock-movement history at all.
             *
             * NO NEW FRAGMENT: `lang`, `limit` and the `product` id all ride the query, built inline
             * in repo B's `stock_history_repository.dart`, so `expectedFragments` does not move. The
             * envelope -- a `product` header, a `variants` list, a three-state `records_available`
             * flag and a `history` list whose rows keep movements and corrections distinguishable --
             * is pinned by `Inv003StockHistoryApiContractTest`. NO balance, NO total and NO money
             * travel; a foreign product id is a refusal (`foreign_product`), never another store's
             * history.
             *
             * 127 -> 128 on 2026-12-18 [`ORD-009`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     orderFollowUpUrl   /order-follow-up   (the "needs follow-up" centre)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 249 -> 250 -- the same SHAPE as the two
             * above**: repo A declared the new server route `GET api/admin/order-follow-up` (`ORD-009`)
             * in the SAME change as the client caller, so both manifests move together. A new DOOR, the
             * Flutter twin of the web follow-up screen, onto the same `OrderFollowUp::reasonsFor`
             * authority; a merchant holding only repo B could not see which orders needed a human.
             *
             * NO NEW FRAGMENT: `lang`, `page` and `per_page` all ride the query, built inline in repo
             * B's `order_follow_up_repository.dart`, so `expectedFragments` does not move. The envelope
             * -- an `orders` list whose rows each carry a `reasons` list of {key,label,guidance}
             * composed and translated server-side, plus `counts`/`reasons`/the page window -- is pinned
             * by `Ord009FollowUpApiContractTest`. NO money travels (a reason is a fact about the order's
             * status columns), and the permission gate is STORE-SCOPED.
             *
             * 128 -> 129 on 2026-12-18 [`RET-02`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     returnPolicyUrl   /return-policy   (the return window, READ ONLY)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 250 -> 251 -- the same SHAPE as the three
             * above**: repo A declared the new server route `GET api/admin/return-policy` (`RET-02`) in
             * the SAME change as the client caller, so both manifests move together. A new DOOR, the
             * Flutter READ twin of the web Refund-tab panel, onto the same `ReturnWindowPolicy`
             * authority the storefront refund gate uses; a merchant holding only repo B could not see
             * the window a shopper's return is measured against or the reasons it can never bound.
             *
             * NO NEW FRAGMENT: only `lang` rides the query, built inline in repo B's
             * `return_policy_repository.dart`, so `expectedFragments` does not move. The envelope --
             * `window_days` (with the authorised fallback already applied), `default_window_days`,
             * `max_window_days`, `basis`, `terms_version`, a `protected_reasons` list of the exact
             * stored carve-out strings, plus `store_id`/`locale` -- is pinned by
             * `Ret02ReturnPolicyApiContractTest`. NO money travels (a window is a number of days and a
             * policy), and the permission gate is STORE-UNAWARE (faithful parity with the web twin's
             * own gate).
             *
             * 129 -> 130 on 2026-12-18 [`CHAN-001`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     salesChannelsUrl   /sales-channels   (the store's sales channels, READ ONLY)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 251 -> 252 -- the same SHAPE as the ones
             * above**: repo A declared the new server route `GET api/admin/sales-channels` (`CHAN-001`)
             * in the SAME change as the client caller, so both manifests move together. A new DOOR, the
             * Flutter READ twin of the web `MerchantChannelController::index` screen, onto the SAME
             * channel services through `MerchantChannelAccess`; a merchant holding only repo B could not
             * see which channels were in step or failing, or the external orders claimed.
             *
             * NO NEW FRAGMENT: only `lang` rides the query, built inline in repo B's
             * `sales_channel_repository.dart`, so `expectedFragments` does not move. The envelope -- a
             * `channels` list (id/code/name/is_enabled/is_ready/catalogue_authority/default_publication/
             * rule_count and a `sync` tally {synced,failed,refused}), an `imports` list projected to the
             * web table's five columns, the server's `authorities`/`publication_states`/`sync_states`
             * vocabularies, `available`/`sync_available`, plus `store_id`/`locale` -- is pinned by
             * `Chan001SalesChannelApiContractTest`. NO money travels, and the permission gate is
             * STORE-UNAWARE (faithful parity with the web twin's own `MerchantChannelAccess` gate).
             *
             * 130 -> 131 on 2026-12-18 [`ANA-SUMMARY`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     merchantAnalyticsUrl   /merchant-analytics   (the five operational KPIs, READ ONLY)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 252 -> 253 -- the same SHAPE as the ones
             * above**: repo A declared the new server route `GET api/admin/merchant-analytics`
             * (`ANA-SUMMARY`) in the SAME change as the client caller, so both manifests move together.
             * A new DOOR, the Flutter READ twin of the web `/analytics` summary, onto the SAME
             * `MerchantAnalyticsFigures::forStore()` reader the web screen uses, gated by the SAME
             * `ReportAccess::permits()` predicate the `ReportPermission` middleware enforces; a merchant
             * holding only repo B could not read their orders/visits/conversion/customers/retention KPIs.
             *
             * NO NEW FRAGMENT: only `lang` and the opt-in `ss_period` ride the query, built inline in
             * repo B's `merchant_analytics_repository.dart`, so `expectedFragments` does not move. The
             * envelope -- a `kpis` block of five {value,caveats,authoritative} figures, a `period` block
             * (key/from/to/days/was_asked_for/clamped) and `store_id`/`locale` -- is pinned by
             * `AnaSummaryMerchantAnalyticsApiContractTest`. **NO money travels**: the five surfaced
             * figures are operational counts and ratios, and the web reader's `payments`/`profit` money
             * tiles are deliberately NOT projected (the H2 financial-review gate is deferred). Caveats
             * travel as machine KEYS, not web-locale prose, so the app owns its own labels and no
             * SetLocate runs. The permission gate is STORE-UNAWARE (faithful parity with the web twin's
             * `ReportAccess`), and the store is resolved from the authenticated principal, never input.
             *
             * 131 -> 132 on 2026-12-18 [`TAX-RATES`], and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, one addition, a GET:
             *     taxRatesUrl   /tax-rates   (the store's tax classes and their rates, READ ONLY)
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 253 -> 254 -- the same SHAPE as the
             * `ANA-SUMMARY` delta above**: repo A declared the new server route
             * `GET api/admin/tax-rates` (`TAX-RATES`) in the SAME change as the client caller, so both
             * manifests move together. A new DOOR, the Flutter READ twin of the web `TaxController::
             * index` (the classes) + `::show` (one class's rate methods) rendered in one list, onto the
             * SAME store-scoped `taxes`/`tax_methods` tables. The admin API exposed only the bare class
             * NAMES (`taxlist`) and never the rates, so a merchant holding only repo B saw that a "VAT"
             * class existed and not what percentage it charges or where it applies.
             *
             * NOT PARAMETERISED, so the parameterised count stays at FOUR. Only `lang` rides the query,
             * built inline in repo B's `tax_rate_repository.dart`, so its `expectedFragments` does not
             * move. The envelope -- `tax_enabled`, a `classes` list each carrying its `methods` (rate,
             * priority, shipping flag, country/state/city jurisdiction), the page window and
             * `store_id`/`locale` -- is pinned by `TaxRateApiContractTest`. **NO money travels**: a tax
             * rate is a percentage, a policy parameter, not a currency amount; the contract pins
             * `max_price => 0` and a money-key regex over the body. `Tax`/`TaxMethod` are in no
             * `scoped_models` list, so an explicit `store_id` from the principal is the whole tenancy
             * control, and the gate is `Manage Tax` (the web twin's own, operator-first with a
             * tenant-owner limb). READ ONLY; every tax write stays on the web panel.
             *
             * 132 -> 135 on 2026-12-18 [`TAX-RATES`, the tax-method WRITE doors], and a REGENERATION
             * rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/admiring-goldberg-74e7u4`.
             *
             * THE DELTA, three additions -- two POSTs and a DELETE:
             *     addTaxMethodUrl      /addtaxmethod      POST
             *     updateTaxMethodUrl   /updatetaxmethod   POST
             *     deleteTaxMethodUrl   /deletetaxmethod   DELETE
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 254 -> 257 -- the same SHAPE as the
             * read-door deltas above**: repo A declared all three server routes onto
             * `DashboardController::AddTaxMethod` / `UpdateTaxMethod` / `DeleteTaxMethod` in the SAME
             * change as the client callers, so both manifests move together. The WRITE half of the
             * `TAX-RATES` surface: the read door surfaced the classes and their rates; these three let
             * the merchant create, edit and delete a RATE (a tax method) in the app. The tax CLASSES
             * themselves are still managed on the web.
             *
             * ONE NEW FRAGMENT (`taxMethodIdUrl`, `&tax_method_id=`), the DELETE's row selector, built
             * inline in repo B's `tax_rate_repository.dart` beside the existing `storeIdUrl`; it rides
             * the `fragments` list this count does not cover. **NO money travels** on any of the three:
             * a rate is a percentage, and the POST bodies carry name, rate, priority, a shipping flag
             * and the round-tripped jurisdiction ids, never a currency amount. The doors follow the
             * admin-API WRITE convention: ownership via `resolveOwnedStore` (operator-first, else the
             * caller's own tenant store, else refused HTTP 200 `{status:0}`), the `Manage Tax` /
             * `Create|Edit|Delete Tax Method` permission via `callerMayActInStore`, the F263
             * `tax_id`-through-the-caller's-store rule on create, and the AUD-4 jurisdiction rule;
             * `UpdateTaxMethod` never reassigns `store_id`/`tax_id` (no row theft). Pinned by repo A's
             * `AdminApiTaxMethodWritePermissionTest` and the `TaxRateApiContractTest` round-trip ids.
             *
             * 135 -> 136 on 2026-12-18 [`INV-001`, the warehouse-PLACE WRITE doors], and a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, ONE addition:
             *     warehousePlaceUrl    /warehouses/{warehouse}
             *
             * The create POST reuses the EXISTING `warehousesUrl` (`/warehouses`, already in the
             * manifest from the read door), so only the rename/remove selector is a new constant.
             * `warehousePlaceUrl` is the ONE traceable path for both the rename (POST) and the
             * remove (DELETE); the `{warehouse}` id is substituted inline with `.replaceFirst` in
             * repo B's `warehouse_repository.dart`, so this is a PARAMETERISED endpoint and its
             * placeholder rides the `fragments` list, not this count.
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 257 -> 258 -- the same SHAPE**: repo A
             * declared `POST warehouses`, `POST warehouses/{warehouse}` and
             * `DELETE warehouses/{warehouse}` onto `WarehouseApiController::storePlace` /
             * `updatePlace` / `destroyPlace` in the SAME change as the client callers (the create
             * POST shares the already-declared `warehouses` path, so the dedup server list moves by
             * one, not three). The WRITE half of the `INV-001` surface: the read door surfaced the
             * warehouse roster and allocations; these three let the merchant create, rename and
             * remove a WAREHOUSE in the app. **NO money travels** on any of the three: the bodies
             * carry name, code, address, a numeric priority and the active/default flags, never a
             * currency amount. The doors follow the admin-API WRITE convention: ownership via
             * `AdminApiStore::forPrincipal` (operator-first, else the caller's own tenant store, else
             * refused HTTP 200 `{status:0}`), the `Manage Products` permission via
             * `WarehouseController::permits`, the target warehouse id taken from the ROUTE param
             * (`strictInt` + `WarehouseInventory::ownsWarehouse`, never request body), and the
             * default-while-others lock on remove. Pinned by repo A's `WarehousePlaceWriteDoorTest`
             * and the `Inv001WarehouseApiContractTest` round-trip.
             *
             * 136 -> 137 on 2026-12-18 [`PRICE-002` WRITE, the price-list write doors], and a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, ONE addition:
             *     priceListRowUrl    /price-lists/{priceList}
             *
             * The create POST reuses the EXISTING `priceListsUrl` (`/price-lists`, already in the
             * manifest from the read door), so only the re-price/remove selector is a new constant --
             * the same shape as `warehousePlaceUrl` above it. `priceListRowUrl` is the ONE traceable
             * path for both re-price (POST) and remove (DELETE); the `{priceList}` id is substituted
             * inline with `.replaceFirst` in repo B's `price_list_repository.dart`, a PARAMETERISED
             * endpoint whose placeholder rides the `fragments` list, not this count.
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 258 -> 259 -- the same SHAPE**: repo A
             * declared `POST price-lists`, `POST price-lists/{priceList}` and
             * `DELETE price-lists/{priceList}` onto `PriceListApiController::store`/`update`/`destroy`
             * in the SAME change as the client callers (the create POST shares the already-declared
             * `price-lists` path, so the dedup server list moves by one, not three). The WRITE half of
             * the `PRICE-002` surface: the read door surfaced the store's price lists; these three let
             * the merchant create, re-price and remove a row, reusing the web twin's own store-scoped
             * `PriceListDirectory::create/update/delete` and its product/segment/market ownership
             * checks. A `unit_price` travels (a merchant re-prices by typing one) but the server rounds
             * it to 2 dp and `price_lists` is in no `scoped_models` list, so the writer's
             * `where('store_id')` is the whole tenancy control; customer-segment targeting stays on the
             * web (no segment catalogue on the admin API), so a row created in-app is every-customer.
             * Pinned by repo A's `PriceListApiWriteDoorTest` and the `PriceListApiContractTest`
             * round-trip.
             *
             * 137 -> 139 on 2026-12-18 [`INV-006` WRITE, the backorder-policy write doors], and a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, TWO additions, both POSTs:
             *     backorderPolicyDefaultUrl   /backorder-policy/default
             *     backorderPolicyPromiseUrl   /backorder-policy/products/{product}/promise
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 259 -> 261 -- TWO new paths**: unlike the
             * `PRICE-002` delta above (whose create POST shared an existing path), both backorder write
             * doors are NEW paths, so the dedup server list moves by two. Repo A declared
             * `POST backorder-policy/default` and `POST backorder-policy/products/{product}/promise`
             * onto `Api\BackorderPolicyApiController::storeDefault`/`promise`, reusing the web twin's own
             * `Edit Products`-gated `BackorderPromises::rememberDefault`/`rememberPromise` and its store +
             * product-ownership checks; the client invents no rule. The WRITE half of the `INV-006`
             * surface: the read door surfaced which products accept backorders and their promised dates;
             * these two let the merchant raise the store default (future products only, no existing row
             * touched) and promise or clear one product's restock date. `backorderPolicyPromiseUrl`
             * carries a `{product}` PATH placeholder substituted inline with `.replaceFirst` in repo B's
             * `backorder_policy_repository.dart` -- a PARAMETERISED endpoint whose placeholder rides the
             * `fragments` list, not this count -- so a body `product` key could never redirect the write.
             * NO money travels (a backorder is a permission and a date, not a figure). Pinned by repo A's
             * `BackorderPolicyApiWriteDoorTest` and the `BackorderPolicyApiContractTest` round-trip.
             *
             * 139 -> 140 on 2026-12-18 [`ORD-005` note EDIT door], REGENERATION as above.
             *
             * THE DELTA, ONE addition, a POST:
             *     editOrderNoteUrl   /orders/notes/update
             *
             * **AND `server-api-routes.json` MOVED WITH IT -- 261 -> 262 -- ONE new path.** The EDIT twin
             * of the existing create/delete note doors: `Api\DashboardController::UpdateOrderNote`
             * reproduces `OrderNotePolicy::update()` (author-only -- the operator included; both
             * `Create` AND `Delete Order Note`; a generated note uneditable; the note the caller's store's)
             * and rewrites the `notes` text column ALONE. `note_type`/`order_id`/`store_id`/`created_by`
             * are not accepted, so a `to_customer` note cannot be silently disclosed by an edit. The store
             * rides the body (`resolveOwnedStore`), the sibling shape, so `editOrderNoteUrl` is a plain
             * endpoint, not a parameterised one, and `fragments` does not move. NO money travels (a note is
             * free text). Pinned by repo A's `OrderNoteAuthorizationTest` (API edit cases), the Census4
             * behavioural case, and the repo B `order_note_update_write_test`.
             *
             * 140 -> 142 on 2026-12-18 [`TAX-RATES(b)`, the Flutter tax-rate region picker], and a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, TWO additions, both GETs:
             *     getCountriesUrl   /countries
             *     getCitiesUrl      /getCitiesByState
             *
             * **AND `server-api-routes.json` DID NOT MOVE -- it stayed at 262 -- WHICH IS THE WHOLE
             * SHAPE OF THIS DELTA**, the same as the `PRICE-006`/`INV-006` client-catch-up deltas
             * above: the three geo READ doors (`/countries`, `/getStatesByCountry`,
             * `/getCitiesByState`) already existed on `api/admin` and already validated AUD-4, so this
             * is a CLIENT closing a gap against existing doors, not a new surface. `getStatesByCountry`
             * was already in the manifest (the customer address flow calls it); the two added here are
             * the countries list and the cities-by-country list the tax-method FORM now needs. Before
             * this slice a merchant could create a tax RATE in-app (the `TAX-RATES` write doors above)
             * but could not choose WHERE it applies -- the jurisdiction was web-only.
             *
             * ONE NEW FRAGMENT (`countryQueryUrl`, `?country_id=`), the states/cities selector, built
             * inline in repo B's `geo_repository.dart`; it rides the `fragments` list this count does
             * not cover (20 -> 21). NO money travels: a region is an id and a name. The form rounds no
             * figure and the server re-checks AUD-4 (state needs country, city needs state) and F263
             * store ownership regardless of what the client sends. Pinned by repo B's
             * `endpoint_contract_test` (139 -> 141 / 20 -> 21), `client-endpoints.json`, the orphan-
             * constant call-site census, and `tax_rate_region_picker_test` + `geo_region_test`.
             *
             * 142 -> 143 on 2026-12-18 [`MKT-004`, the segment create + delete client half], and a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, ONE addition, a DELETE:
             *     customerSegmentUrl   /customer-segments/{segment}
             *
             * The segment lifecycle's create and delete on the phone, the client half of the
             * `MKT-004` write doors shipped server-side on `737d549fd`. CREATE reuses the EXISTING
             * `customerSegmentsUrl` (`POST /customer-segments`, the web UPSERT — same shape as the
             * warehouse create against `warehousesUrl`), so it adds NO constant; only the DELETE's row
             * selector is new. `customerSegmentUrl` is PARAMETERISED — it carries the server's
             * `{segment}` placeholder verbatim, `membership_tier_repository`'s `.replaceFirst` idiom,
             * so `ContractChecker::resolve()` matches the registered `customer-segments/{id}` URI and a
             * rename reddens the cross-repo check. It is repo B's third parameterised constant.
             *
             * **AND `server-api-routes.json` DID NOT MOVE HERE -- it stayed at 263 -- because the two
             * routes were declared in the SERVER half (`737d549fd`, 262 -> 263) and this is the CLIENT
             * catching up**, the same client-closes-a-gap shape as the `PRICE-006`/`INV-006` deltas
             * above. NO new fragment: `store_id`/`lang` ride the query on both doors and the id is a
             * PATH placeholder. NO money travels (a segment is a name, a kind and a tier label). Pinned
             * by repo B's `endpoint_contract_test` (141 -> 142), `client-endpoints.json`, the orphan-
             * constant call-site census, and `membership_tier_screen_test`'s create/delete journeys.
             *
             * 143 -> 144 on 2026-12-18 [`MKT-005(a)`, the referral-programme read door's client half],
             * and a REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, ONE addition, a GET:
             *     referralProgrammeUrl   /referral-programme
             *
             * The first-party referral programme on the phone, the sibling of `loyaltyProgrammeUrl`.
             * **`server-api-routes.json` DID NOT MOVE HERE -- it stayed at 264 -- because the route was
             * declared in the SERVER half (`c5e9fbf38`, 263 -> 264) and this is the CLIENT catching
             * up**, the same shape as the loyalty client half. NO new fragment: the store comes from
             * the principal (none sent) and `lang` is an existing fragment. SUMMARY ONLY (no reward
             * ledger row); the two money figures (payout threshold, total granted) travel as STRINGS.
             * Pinned by repo B's `endpoint_contract_test` (142 -> 143), `client-endpoints.json`, the
             * orphan-constant call-site census, and the `screen_state_census`/`semantics_breadth`
             * screen censuses.
             *
             * 144 -> 146 on 2026-12-18 [`MKT-004`, static-segment member management client half], a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`
             * against repo B on `claude/focused-shannon-23zfkl`.
             *
             * THE DELTA, TWO additions, both PARAMETERISED:
             *     customerSegmentMembersUrl   /customer-segments/{segment}/members              (GET+POST)
             *     customerSegmentMemberUrl    /customer-segments/{segment}/members/{customer}   (DELETE)
             *
             * The members-curation client half of the `MKT-004` doors shipped server-side on
             * `7462f1fc3`. The LIST (GET) and ADD (POST) share the first constant, the server keying
             * them by method; the REMOVE selector is the second. Both carry the server's
             * `{segment}`/`{customer}` placeholders verbatim (`.replaceFirst` in
             * `segment_member_repository`), so they are repo B's fourth and fifth parameterised
             * constants and `ContractChecker::resolve()` matches the registered URIs.
             *
             * **`server-api-routes.json` DID NOT MOVE HERE -- it stayed at 266 -- because the three
             * routes were declared in the SERVER half (`7462f1fc3`, 264 -> 266) and this is the CLIENT
             * catching up.** NO new fragment: the add's customer id rides the POST body, the remove's
             * is a PATH segment, and `store_id`/`lang` ride the query. NO money and NO e-mail travel
             * (the members list is id + name only). Pinned by repo B's `endpoint_contract_test`
             * (143 -> 145), `client-endpoints.json`, the orphan-constant call-site census, and the
             * `screen_state_census`/`semantics_breadth` screen censuses.
             *
             * 146 -> 147 on 2026-12-19 [`MKT-camp`, the marketing-campaigns list client half], a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`.
             *
             * THE DELTA, ONE addition, a GET:
             *     marketingCampaignsUrl   /marketing-campaigns
             *
             * The third marketing read surface, after loyalty and referral. **`server-api-routes.json`
             * DID NOT MOVE -- it stayed at 267 -- because the route shipped in the SERVER half
             * (`1d8ba7328`, 266 -> 267) and this is the CLIENT catching up.** No new fragment (store
             * from the principal, `lang` existing). READ ONLY — sending stays on the web (consent-gated)
             * — so NO message body travels, and NO money (send counts are integers). Pinned by repo B's
             * `endpoint_contract_test` (145 -> 146), `client-endpoints.json`, the orphan-constant
             * call-site census, and the `screen_state_census`/`semantics_breadth` screen censuses.
             *
             * 147 -> 148 on 2026-12-19 [`ANA-003`, the custom-report definitions client half], a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`.
             *
             * THE DELTA, ONE addition — ONE path, THREE verbs (GET list / POST save / DELETE remove):
             *     analyticsCustomReportsUrl   /analytics-custom-reports
             *
             * The admin-API twin of the web `analytics/reports` journey. **`server-api-routes.json`
             * moved in the SAME change (266 -> 269; three routes that collapse to one admin path plus
             * its storefront mirror), because this is a NEW DOOR and not just a new caller.** No new
             * fragment (store from the principal; `lang` and the DELETE's `name` ride the query). A
             * definition is METADATA — one grouping, one-to-five measures, an optional order-state
             * filter and a name — so NO figure is computed and NO money or PII travels. Pinned by repo
             * B's `endpoint_contract_test` (146 -> 147), `client-endpoints.json`, the orphan-constant
             * call-site census, and the `screen_state_census`/`semantics_breadth` screen censuses.
             *
             * 148 -> 149 on 2026-12-19 [`ANA-003` run door, the client half], a REGENERATION rather
             * than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`.
             *
             * THE DELTA, ONE addition, a GET:
             *     analyticsCustomReportRunUrl   /analytics-custom-report-run
             *
             * The COMPLETION of the ANA-003 journey (run a saved definition, see its result), reached
             * by tapping a saved report on the custom-report screen. **`server-api-routes.json` moved
             * in the SAME change (269 -> 270).** No new fragment (store from the principal; `lang`,
             * `report` and the opt-in `ss_period` ride the query). THE ONE door of this family that
             * carries money, as a SERVER-COMPOSED STRING never a float (counts as ints). Pinned by
             * repo B's `endpoint_contract_test` (147 -> 148), `client-endpoints.json`, the
             * orphan-constant call-site census, and the screen file it is reached from.
             *
             * 149 -> 150 on 2026-12-19 [`STAFF-001` store-staff roster, the client half], a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`.
             *
             * THE DELTA, ONE addition, a GET:
             *     storeStaffUrl   /store-staff
             *
             * The merchant's own TEAM roster, the READ twin of the web `users` roster, reached from
             * the Settings hub. **`server-api-routes.json` moved in the SAME change (270 -> 271).** No
             * new fragment (store from the principal; `lang` existing). NO contact PII travels — name,
             * role names, type and two status flags, never email or phone. Pinned by repo B's
             * `endpoint_contract_test` (148 -> 149), `client-endpoints.json`, the orphan-constant
             * call-site census, and the `screen_state_census`/`semantics_breadth` screen censuses.
             *
             * 150 -> 151 on 2026-12-19 [`ROLE-001` store-roles roster, the client half], a
             * REGENERATION rather than an edit:
             * `php tests/Support/ApiContract/bin/generate-manifests.php --app-repo=<repo B>`.
             *
             * THE DELTA, ONE addition, a GET:
             *     storeRolesUrl   /store-roles
             *
             * The tenant's ROLES and their permission names, the companion to `store-staff`, reached
             * from the Settings hub. **`server-api-routes.json` moved in the SAME change (271 -> 272).**
             * No new fragment (store from the principal; `lang` existing). NO PII — role and
             * permission names only. Pinned by repo B's `endpoint_contract_test` (149 -> 150),
             * `client-endpoints.json`, the orphan-constant call-site census, and the
             * `screen_state_census`/`semantics_breadth` screen censuses.
             *
             * 151 -> 159 on 2026-12-22, a REGENERATION: the eight App Builder paths the app calls
             * (`/app-studio` and its `project`, `draft`, `assets`, `validate`, `capabilities`,
             * `generate`, `exports`). Six of them had been called for a day while outside this gate.
             */
            'flutter-endpoints.json no longer holds the expected number of endpoints. That is not automatically '
            . 'wrong -- repo B may legitimately have added or removed one -- but it must be a '
            . 'REGENERATION rather than an edit, and this number moves in the same commit. If it '
            . 'DROPPED, find out which endpoint left the gate before accepting it.'
        );
    }

    /**
     * The whole field-to-path map, pinned. This is the assertion that would have caught the
     * three missing entries, and it is deliberately the entire map rather than a sample.
     */
    public function test_the_field_to_path_map_is_pinned_whole(): void
    {
        $actual = array_column($this->manifest()['endpoints'], 'path', 'field');
        ksort($actual);

        $hash = hash('sha256', json_encode($actual, JSON_UNESCAPED_SLASHES));

        $this->assertSame(
            '773bacb4473bb00f9d695ebcd886923414255863d94f0a3553c1a4767d657b9d',
            $hash,
            "The committed field-to-path map has changed.\n\n"
            . "If you regenerated from repo B, this is expected: recompute the hash with\n"
            . "  php -r '\$m=json_decode(file_get_contents(\"tests/Support/ApiContract/manifests/flutter-endpoints.json\"),true);\n"
            . "          \$a=array_column(\$m[\"endpoints\"],\"path\",\"field\"); ksort(\$a);\n"
            . "          echo hash(\"sha256\", json_encode(\$a, JSON_UNESCAPED_SLASHES)), PHP_EOL;'\n"
            . "and update it in the SAME commit as the manifest, with the endpoint delta in the\n"
            . "message.\n\n"
            . "If you did NOT regenerate, something edited a generated file by hand. The header\n"
            . "says not to: check-contract.php is the only consumer, and a hand-edit silently\n"
            . "narrows what it protects -- which is exactly how three order endpoints spent this\n"
            . "phase outside the gate."
        );
    }

    public function test_every_entry_is_shaped_like_an_endpoint(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('/api/admin', $manifest['base_path']);

        foreach ($manifest['endpoints'] as $i => $entry) {
            $this->assertArrayHasKey('field', $entry, "endpoint #{$i} has no field name.");
            $this->assertArrayHasKey('path', $entry, "endpoint #{$i} has no path.");

            $this->assertStringStartsWith(
                '/',
                (string) $entry['path'],
                $entry['field'] . ' has a path that does not start with "/": ' . $entry['path']
                . '. check-contract.php concatenates base_path and path, so a missing slash '
                . 'produces a URI that matches nothing and is reported as unresolved.'
            );
        }
    }

    /**
     * The manifest is GENERATED, and saying so inside the file is what stops the next person
     * hand-editing it. Asserted so the warning cannot be dropped along with the discipline.
     */
    public function test_the_manifest_still_declares_itself_generated(): void
    {
        $manifest = $this->manifest();

        $this->assertStringContainsString(
            'GENERATED',
            (string) ($manifest['_comment'] ?? ''),
            'flutter-endpoints.json no longer says it is generated.'
        );

        $this->assertSame(
            'StoreSyria_app98/lib/utils/base_api.dart',
            $manifest['_source'] ?? null,
            'The manifest no longer records which file in repo B it was extracted from, which is '
            . 'the only pointer anyone has to what to regenerate it against.'
        );
    }
}
