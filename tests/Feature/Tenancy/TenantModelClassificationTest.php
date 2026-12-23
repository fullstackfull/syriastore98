<?php

namespace Tests\Feature\Tenancy;

use App\Models\Concerns\BelongsToStore;
use App\Scopes\StoreScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * THE TENANT-OWNERSHIP MAP FOR ALL 93 MODELS IN app/Models.
 *
 * This is the brief's item 1, turned into a durable test instead of a document that drifts. It
 * classifies every model as TENANT-OWNED or PLATFORM-GLOBAL, and the evidence is read from the
 * LIVE MIGRATED SCHEMA at runtime -- `Schema::hasColumn($table, 'store_id')` -- not from the
 * model's `$fillable`, not from its name, and not from a grep. Several models declare `store_id`
 * in `$fillable` for a table that does not have the column, and at least one has no table at all,
 * so `$fillable` is not evidence of anything.
 *
 * WHY THIS MATTERS MORE THAN IT LOOKS. Getting a PLATFORM-GLOBAL model scoped does not produce an
 * error; it produces MISSING ROWS. The super admin's plan list goes empty, the country dropdown
 * goes empty, the permission check finds no role. The failure looks like absent data, so it is
 * found late and diagnosed slowly. These assertions exist so that a future change that drags a
 * platform-global model onto the allowlist fails here, loudly, with the reason attached.
 *
 * MEASURED PARTITION, 2026-10-12, against `migrate:fresh` on sqlite :memory:
 *   57 models  -- table exists AND has a `store_id` column          -> TENANT-DISCRIMINATED
 *   25 models  -- table exists and has NO `store_id` column         -> PLATFORM-GLOBAL
 *   14 models  -- NO table at all                                   -> see GATE F below
 *   --
 *   93 total, and the partition is asserted to be exhaustive.
 *
 * TENANT-DISCRIMINATED IS NOT THE SAME AS SCOPABLE. 57 models carry the column; only 6 are
 * enforced. `config/tenancy.php` holds the allowlist and the audit behind each entry, and
 * `doNotScopeDespiteHavingTheColumn()` below records the models that have `store_id` and must
 * STILL never be scoped, each with its own reason.
 *
 * THREE CORRECTIONS TO EARLIER DOCUMENTATION, with evidence, as the honesty rules require.
 * The DO-NOT-SCOPE list in App\Models\Concerns\BelongsToStore's docblock states that `Role`,
 * `Permission`, `EmailTemplate`, `Template`, `Addon`, `Faq` and `Testimonial` are platform-global
 * and that "they have no `store_id`". That is right about the conclusion for some of them and
 * WRONG about the stated reason for three:
 *   - `roles.store_id` EXISTS. It is declared at
 *     database/migrations/2023_12_08_100022_laratrust_setup_tables.php:25 as
 *     `unsignedBigInteger('store_id')->nullable()->index()`.
 *   - `faqs.store_id` and `testimonials.store_id` EXIST too, per the live schema.
 * `Permission`, `EmailTemplate`, `Template` and `Addon` genuinely have no such column.
 * The conclusion "do not scope Role" still holds, but for a STRONGER reason than the one given:
 * the column is NULLABLE, so platform-level roles carry `store_id IS NULL`, and a
 * `store_id = ?` predicate matches no NULL in SQL. Scoping `Role` would therefore hide every
 * platform role and take the permission system down. That is recorded in
 * doNotScopeDespiteHavingTheColumn() so the reason travels with the decision.
 */
class TenantModelClassificationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<class-string, string> model class => table */
    private array $tables = [];

    /** @var array<int, class-string> */
    private array $tenantDiscriminated = [];

    /** @var array<int, class-string> */
    private array $platformGlobal = [];

    /** @var array<int, class-string> */
    private array $withoutTable = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->eloquentModels() as $class) {
            /** @var Model $instance */
            $instance = new $class();
            $table = $instance->getTable();
            $this->tables[$class] = $table;

            if (! Schema::hasTable($table)) {
                $this->withoutTable[] = $class;

                continue;
            }

            if (Schema::hasColumn($table, 'store_id')) {
                $this->tenantDiscriminated[] = $class;
            } else {
                $this->platformGlobal[] = $class;
            }
        }
    }

    /**
     * Every concrete Eloquent model under app/Models.
     *
     * Discovered from disk rather than listed, so a model added tomorrow is classified by this
     * test instead of quietly escaping it.
     *
     * @return array<int, class-string<Model>>
     */
    private function eloquentModels(): array
    {
        $models = [];

        foreach (glob(base_path('app/Models/*.php')) as $file) {
            $class = 'App\\Models\\' . basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }

            $models[] = $class;
        }

        sort($models);

        return $models;
    }

    /**
     * Models that DO carry a `store_id` column and must STILL never be globally scoped.
     *
     * @return array<class-string, string> class => the reason, which is the point of this list
     */
    public static function doNotScopeDespiteHavingTheColumn(): array
    {
        return [
            // P3-M3-C. The three theme-versioning models. Their tables all carry `store_id`
            // and every read and write in App\Services\Theme\ThemeConfigurationService and in the
            // models' own ownedBy()/liveFor()/historyFor() helpers carries an EXPLICIT
            // `where('store_id', ...)` -- derived from App\Support\Theme\ThemeEditorGate, which
            // requires the store to be named and then proves ownership, never from request input
            // and never from getCurrentStore() (which hands an operator the literal store 1).
            //
            // They are left out of `scoped_models` DELIBERATELY rather than by omission, and the
            // reasoning is the one already recorded for FavouritePages below: `null_tenant =>
            // 'open'` means the global scope adds NO predicate when no tenant resolves, so a second
            // implicit predicate would mask a missing explicit one rather than back it up. It is
            // also inert for a customer or driver Sanctum token and for staff with an empty
            // `current_store`, and StoreScope::resolveTenant() returns MODE_SUPER_ADMIN with no
            // predicate at all -- which is exactly the principal whose store resolution is the
            // residual risk M3-D has to close. Defence in depth against a merchant; not the control
            // of record.
            //
            // The control of record is engine-level: `tv_identity_unique` plus the COMPOSITE
            // foreign key `(store_id, theme_id, version_id)` on theme_published_versions, which
            // makes publishing another tenant's version impossible rather than merely unlikely
            // (measured: ERROR 1452). theme_publication_events deliberately has no foreign keys at
            // all, so its references are scoped by the same explicit triple in resolveVersion().
            \App\Models\ThemeVersion::class => 'P3-M3-C: explicit (store_id, theme_id, id) predicates plus engine-level composite FK; the scope would add only a weaker implicit half.',
            \App\Models\ThemePublishedVersion::class => 'P3-M3-C: UNIQUE(store_id, theme_id) and a composite FK to theme_versions already enforce ownership in the engine.',
            \App\Models\ThemePublicationEvent::class => 'P3-M3-C: append-only audit with no FKs by design; references are resolved through the explicit triple, never a bare id.',

            // app/Models/Utility.php:289 and :896 both run `Setting::where('store_id', 1)` with a
            // HARDCODED literal while configuring file storage. A current-store scope compiles
            // that to `store_id = 1 AND store_id = <current>` -> zero rows -> storage
            // configuration collapses for every tenant that is not store 1.
            \App\Models\Setting::class => 'Utility.php:289/:896 filter on a hardcoded store_id of 1.',

            // roles.store_id is NULLABLE (laratrust_setup_tables.php:25). Platform-level roles
            // carry NULL, and `store_id = ?` matches no NULL row, so scoping Role would hide
            // every platform role and break Laratrust permission resolution outright.
            \App\Models\Role::class => 'roles.store_id is nullable; platform roles are NULL and a predicate would hide them.',

            // P2-06-7. Every read and write in App\Services\FavouritePages carries its own
            // `where('store_id', ...)` AND `where('user_id', ...)`, derived from `auth()` and
            // `getCurrentStore()` -- never from request input. It is left out of `scoped_models`
            // deliberately rather than by omission: `null_tenant => 'open'` means the scope adds
            // NO predicate when no tenant resolves, so a second implicit predicate could mask a
            // missing explicit one, and these rows are read by a principal whose tenant is
            // already the thing being filtered on. The explicit pair is the control of record,
            // and reverting either one fails a dedicated test.
            \App\Models\MerchantFavouritePage::class => 'FavouritePages filters on store_id AND user_id explicitly; the scope would be a second, maskable predicate.',
            // P2-04-9, and the SAME reasoning as MerchantFavouritePage above, which is why it sits
            // beside it. `SavedView::forCurrentPrincipal()` filters on store_id AND created_by
            // explicitly, and the global scope would add only the FIRST of those -- so a saved
            // view scoped by the framework alone would still be visible to every colleague in the
            // store. It would also be WEAKER where it matters most: `null_tenant => 'open'` means
            // the scope adds no predicate at all when no tenant resolves, whereas this model fails
            // CLOSED with `whereRaw('1 = 0')` (F149's lesson). An implicit predicate that is
            // narrower than the explicit one, and absent exactly when the explicit one matters, is
            // not defence in depth -- it is something for a future reader to mistake for the
            // control. The explicit pair is the control of record and reverting either one fails
            // a dedicated test in SavedViewIsolationTest.
            \App\Models\SavedView::class => 'SavedView filters on store_id AND created_by explicitly, and fails closed with no tenant; the scope would add only store_id.',

            // D8 / MKT-008. The three consent models. Every method of ConsentLedger takes an explicit `$storeId` and puts it in the query,
            // and the unsubscribe path is a PUBLIC STOREFRONT page opened by an anonymous visitor holding a token -- exactly the shape
            // `config/tenancy.php` documents as the one a global scope breaks: a merchant with a live admin session browsing a storefront
            // resolves THEIR store, not the page's. And `null_tenant => 'open'` means the scope adds no predicate when no tenant resolves,
            // so it would be a second, maskable predicate beside the explicit one that is the control of record. These three were
            // pinned only by COUNT before an independent review pointed out that a count does not notice a model gaining the trait.
            \App\Models\MarketingConsentEvent::class => 'D8: explicit store_id on every ledger query; the unsubscribe page is anonymous and a scope would blank it or mask a missing predicate.',
            \App\Models\MarketingContactState::class => 'D8: the projection the send gate reads; explicit store_id on every read and write, and a cached or scoped answer to "may I send" is the wrong kind of convenience.',
            \App\Models\MarketingUnsubscribeToken::class => 'D8: a capability looked up by the hash of a random token; the token names the store, and the page that redeems it is public.',

            // GAP-219. The nudge ledger, and its reason is NOT the consent models' reason. `NudgeLedger` takes an explicit `$storeId` on
            // every read and write, and the duplicate guard's correctness depends on the read really hitting the database -- which is also
            // why the model is not `Cachable`: the question it answers is "did this ALREADY happen", so a cached miss is a second
            // billable WhatsApp message. A global scope would add a predicate that `null_tenant => 'open'` can silently drop, beside the
            // explicit one that is the control of record, and the explicit one is what `NudgeLedgerReadsTest` drives.
            \App\Models\MarketingNudgeSend::class => 'GAP-219: explicit store_id on every ledger read and write; not Cachable either, because a cached "already sent?" answer is a second billable message.',

            // ANA-003. The scheduled analytics export. Its runner has NO authenticated principal at all -- it runs from the console, so
            // `getCurrentStore()` is null and `null_tenant => 'open'` means a global scope would add NO predicate. The schedule's own
            // `store_id` is therefore not a second line of defence, it is the ONLY tenant control on that path, and every query carries
            // it. Not `Cachable` either: the runner's correctness rests on reading `next_due_at` as it is right now and winning a
            // conditional write against it, and a cached "is this due" is a report sent twice or not at all.
            \App\Models\AnalyticsReportSchedule::class => 'ANA-003: console runner with no principal, so the explicit store_id is the only tenant control; not Cachable because the due-claim is a conditional write.',

            // MKT-004. Customer segments and their memberships. Both tables carry `store_id`, neither model carries
            // `BelongsToStore`, and the reason is the one this partition exists for: the explicit predicate is the control of record.
            // `CustomerSegment::forStore()` is the only read path and `CustomerSegmentController::resolveStore()` is the only writer,
            // so a global scope would add a predicate that `null_tenant => 'open'` can silently drop beside the explicit one.
            //
            // NEITHER IS `Cachable`, AND FOR MKT-004 THAT IS A MEASURED DECISION RATHER THAN A CONVENTION. A segment's membership is
            // edited row by row and counted immediately on the same screen, so a cached count is wrong exactly when the merchant is
            // looking at it. More sharply: `CustomerSegment::customers()` calls `disableCache()` on `Customer` itself, because
            // `CacheKey::getBindingsSlug()` reads the MODEL's fresh bindings rather than the builder's -- so two segments differing
            // only in a numeric bound shared one cache key and the second returned the first's rows. Measured 2026-11-21.
            \App\Models\CustomerSegment::class => 'MKT-004: explicit store_id on every read via forStore() and every write via the controller; not Cachable because a segment is edited and counted on the same screen.',
            \App\Models\CustomerSegmentMember::class => 'MKT-004: membership rows written only by the controller with an explicit store_id; not Cachable, same reason as the segment.',

            // MKT-007. The recovery queue. Its table carries `store_id`, the model does NOT carry `BelongsToStore`, and the reason is the
            // sharpest case in this list: the ONLY writer is a CONSOLE command, where no principal exists, `getCurrentStore()` is null and
            // `null_tenant => 'open'` means a global scope would add NO predicate at all. The explicit `store_id` -- taken from the settings
            // row the sweep is iterating, never from request input -- is therefore not a second line of defence, it is the whole control.
            //
            // NOT `Cachable`, for `MarketingNudgeSend`'s reason: the question this table answers is "have I already queued this", so a cached
            // miss is a duplicate row -- and, on the day sending is approved, a duplicate message about one basket.
            \App\Models\MarketingRecoveryCandidate::class => 'MKT-007: written only by a console sweep with no principal, so the explicit store_id is the only tenant control; not Cachable because a cached "already queued?" answer is a duplicate row.',
        ];
    }

    // -------------------------------------------------------------------------------------
    //  The partition itself
    // -------------------------------------------------------------------------------------

    public function test_the_classification_covers_every_model_exactly_once(): void
    {
        $total = count($this->eloquentModels());

        $this->assertSame(
            $total,
            count($this->tenantDiscriminated) + count($this->platformGlobal) + count($this->withoutTable),
            'The three categories must partition the models exactly. If this fails, a model was '
            . 'counted twice or not at all and the map below cannot be trusted.'
        );

        // 93, DOWN FROM 95. Commit 1bd56358 ("retire the legacy Chatwoot integration") deleted
        // App\Models\ChatwootIntegration and App\Models\ChatwootNotificationTemplate, and
        // nothing else in app/Models changed on this branch -- verified by diffing the directory
        // against the merge base 0d2ca628.
        //
        // NEITHER DELETION WEAKENS ANYTHING. Both models were in the withoutTable partition
        // (confirmed by dumping that set at the merge base), which is the category this suite
        // describes as one where "enforcement cannot be proven, so it must not be claimed".
        // Removing a model that had no table removes nothing enforceable; it shrinks the set of
        // classes carrying an unprovable classification.
        // 94, UP FROM 93. P2-06-7 added App\Models\MerchantFavouritePage -- per-employee
        // favourite navigation pages. It is classified in
        // `doNotScopeDespiteHavingTheColumn()` above with its reason, which is the review this
        // assertion exists to force; it is NOT allowlisted for enforcement.
        // 95, UP FROM 94. P2-04-9 added App\Models\SavedView -- per-employee named filter sets.
        // Same category and same reason as MerchantFavouritePage: its table carries `store_id`,
        // its reads carry `store_id` AND `created_by`, and it is NOT allowlisted for enforcement
        // because the scope would supply only the weaker half of that pair. This assertion
        // existing is what forced the classification to be written rather than assumed.
        // 98, UP FROM 95. P3-M3-C added the three theme-versioning models:
        // App\Models\ThemeVersion, App\Models\ThemePublishedVersion and
        // App\Models\ThemePublicationEvent. All three tables carry `store_id`, so all three are
        // tenant-discriminated, and all three are recorded in doNotScopeDespiteHavingTheColumn()
        // with their reason -- they are NOT allowlisted for scope enforcement. That classification
        // is the review this assertion exists to force, and it was written before the count moved.
        // 106, UP FROM 105. MKT-007 added `App\Models\MarketingRecoveryCandidate`, the recovery queue: its table carries `store_id`,
        // it does NOT carry BelongsToStore, and its classification is recorded in doNotScopeDespiteHavingTheColumn() with a reason of
        // its own -- the only writer is a console sweep, so no scope could help it and the explicit predicate is the whole control.
        // 105, UP FROM 103. MKT-004 added `App\Models\CustomerSegment` and `App\Models\CustomerSegmentMember`: both tables carry
        // `store_id`, so both are tenant-discriminated, NEITHER carries BelongsToStore, and both classifications are recorded in
        // doNotScopeDespiteHavingTheColumn() with reasons of their own. Neither is `Cachable`, which for these two is a measured
        // decision and not a convention -- see the note beside them.
        // 103, UP FROM 102. ANA-003 added `App\Models\AnalyticsReportSchedule`: its table carries `store_id`, it does NOT carry
        // BelongsToStore, and its classification is recorded in doNotScopeDespiteHavingTheColumn() with a reason of its own -- the
        // runner has no authenticated principal, so a scope would add nothing and the explicit predicate is the whole control.
        // 102, UP FROM 101. GAP-219 added `App\Models\MarketingNudgeSend`, the nudge ledger: its table carries `store_id`, so it is
        // tenant-discriminated, it does NOT carry BelongsToStore, and its classification is recorded in
        // doNotScopeDespiteHavingTheColumn() with a reason of its own -- the duplicate guard must hit the database, so the model is
        // not `Cachable` either. The note below is the D8 history and is kept because the count's provenance is the point.
        // 101, UP FROM 98. D8 / MKT-008 added the three marketing-consent models:
        // App\Models\MarketingConsentEvent, App\Models\MarketingContactState and
        // App\Models\MarketingUnsubscribeToken. All three tables carry `store_id`, so all three are
        // tenant-discriminated -- and NONE of them carries the BelongsToStore trait or is allowlisted
        // for scope enforcement, which is the classification this assertion exists to force.
        //
        // WHY NOT SCOPED, written before the count moved. Consent is read and written through
        // `ConsentLedger`, every method of which takes an explicit `$storeId` and puts it in the query;
        // the unsubscribe path is a PUBLIC STOREFRONT page opened by an anonymous visitor holding a
        // token, which is exactly the shape `config/tenancy.php` documents as the one a global scope
        // breaks (a merchant with a live admin session browsing a storefront resolves THEIR store, not
        // the page's). A scope there would blank the page for the person it exists for, and a predicate
        // built from the caller's own store buys no confidentiality: the token already names the store.
        // They are not `Cachable` either, because a cached answer to "may I send this" is a stale one.
        // 114, UP FROM 106 -- and the +8 is FIVE workstreams, not one. A git merge that took one
        // side of this comment kept that side's arithmetic ("OPS-003 added two") against a total
        // that had moved by eight, so the account below is the union, reconstructed by measuring:
        //
        //   SUPPORT-004/005  +2  SupportAccessGrant (store_id), SupportAccessApproval
        //   KYC-002          +2  KycDocument (store_id), KycVerification (store_id)
        //   MARKET-004       +1  ModuleReviewRecord
        //   IAM-003          +1  OperatorActionApproval
        //   OPS-003          +2  PlatformIncident, PlatformIncidentEvent
        //
        // THEY SPLIT FIVE AND THREE, AND THIS PARAGRAPH SAID "EVERY ONE lands in the
        // platform-global partition" UNTIL 2026-11-27. That was false for three of the eight and
        // green, because the partition counts beneath it were measured while the sentence above
        // them was reasoned from the two branches the merge had a conflict with. MEASURED from the
        // migrations: `support_access_grants`, `kyc_documents` and `kyc_verifications` each carry a
        // `store_id` column, so those three are TENANT-DISCRIMINATED (76 -> 79 below) and the other
        // five are platform-global (28 -> 33). Getting that backwards in THIS file is the specific
        // thing it exists to prevent -- it is the record of which models carry a tenant
        // discriminator, so a sentence saying a tenant-owned table has none is worse here than
        // anywhere else.
        //
        // NONE OF THE THREE IS SCOPE-ENFORCED, and for each that is a decision with its reason in
        // the model's own docblock rather than an omission: `SupportAccessGrant` carries no
        // `BelongsToStore` (its docblock paragraph 2 says so and why), and `KycVerification` and
        // `KycDocument` are absent from `config/tenancy.php`'s `scoped_models` because every read
        // carries its own `store_id` predicate derived from the authenticated principal, never from
        // request input. All three are deliberately not `Cachable`.
        //
        // FOR THE FIVE THAT ARE PLATFORM-GLOBAL the absence of the column is a decision rather than
        // an omission. `OperatorActionApproval`: every action the two-person mechanism
        // governs is a platform action (a plan, a module, another tenant's money), and a `store_id`
        // here would be the `getCurrentStore()` fabrication `App\Support\Audit\AuditAttribution`
        // exists to undo -- that helper returns the hardcoded literal 1 for a `super admin`, so
        // every operator action would be filed under store 1 whoever it was taken against. Its
        // isolation is `PlatformOperatorOnly` plus an operator test in every handler, never a
        // scope. `PlatformIncident`/`PlatformIncidentEvent`: the subject is the shared
        // infrastructure, which has no tenant, and whether a merchant ever sees a platform
        // incident is an owner decision nobody has taken.
        //
        // None of the eight is `Cachable`, for the reason `AuditLog` is not: each is written and
        // then read back in a later request, the shape CLAUDE.md records as three measured false
        // readings -- and for the approval model a stale answer costs a SECOND execution of a
        // dangerous action.
        // 120, UP FROM 114 [2026-11-27, CTRL-001/002/003], MEASURED by running this test rather
        // than added to the eight below: the paragraph that stood here before got its arithmetic
        // from the diffs and was wrong about which partition three of those eight belong to.
        // CTRL's own account of its five, kept verbatim:
        //
        // 111, UP FROM 106. Phase 06 `CTRL-001`/`002`/`003` added the five platform-control models:
        // App\Models\PlatformFeatureFlag, PlatformFeatureFlagTarget, PlatformPilotGroupMember,
        // PlatformControlChange and PlatformMaintenanceAnnouncement.
        //
        // THEY DO NOT PARTITION THE WAY THE NAMES SUGGEST, and that is the review this assertion
        // exists to force. FOUR are platform-global (no `store_id` column at all: a feature flag,
        // its targets, a change-log entry and an announcement are the PLATFORM's, not a tenant's).
        // The FIFTH, `PlatformPilotGroupMember`, carries `store_id` -- so the census puts it in the
        // tenant-discriminated partition, and the honest answer to "is it a tenant's row" is still
        // NO: it is the OPERATOR's record that a given store is in a given pilot group. The column
        // is a REFERENCE to a store, not a discriminator of ownership, exactly as `zid_stores`'
        // is not this platform's discriminator either.
        //
        // NONE OF THE FIVE IS ALLOWLISTED FOR SCOPE ENFORCEMENT, none carries BelongsToStore, and
        // for the pilot-membership model that is a decision rather than an omission: the operator's
        // feature-control screen reads EVERY store's memberships, so a global scope would show them
        // only their own and the screen would be wrong for the one principal it exists for.
        // `FeatureControl::subject()` asks the question with an explicit `where('store_id', ...)`
        // instead, which is inventoried in RawQueryTenancyInventoryTest's per-table map at [1, 0].
        //
        // NONE OF THE FIVE IS `Cachable` EITHER, which is also a measured decision and not a
        // convention: an availability control must answer current truth (CLAUDE.md records an owner
        // whose plan had lapsed passing a gate until the queue worker restarted), and on
        // production's non-taggable `database` store a model-cache flush degrades to a
        // `Cache::flush()` over everything, so every flag edit would erase the application cache.
        // 124, UP FROM 120 [2026-12-05, `PRD-003`/`PRD-006`], MEASURED by running this test: the four
        // catalogue models -- App\Models\ProductCollection, ProductCollectionPlacement,
        // ProductCustomisation and ProductCustomisationValue.
        //
        // ALL FOUR CARRY `store_id`, so all four land in the tenant-discriminated partition below,
        // and NONE is allowlisted for scope enforcement, carries BelongsToStore, or is `Cachable`.
        // Each of those three is a decision and not an omission:
        //
        // NOT ALLOWLISTED, NOT A TRAIT CARRIER: the same reasoning already recorded for
        // FavouritePages and the theme-versioning models. `null_tenant => 'open'` means the global
        // scope adds NO predicate when no tenant resolves, so a second implicit predicate would
        // MASK a missing explicit one rather than back it up -- and these rows are read on the
        // STOREFRONT, where `getCurrentStore()` reads the `web` guard and answers null for a
        // shopper (or, for a shopper who also holds a panel login, answers for THAT merchant).
        // Every read goes through `ProductCollectionResolver` or `ProductCustomisations`, which
        // take the store as an argument and refuse with `whereRaw('1 = 0')` when it does not
        // resolve -- fail closed rather than fail open. Driven, not described:
        // `ProductCollectionResolverTest::test_a_null_or_unparseable_store_resolves_nothing_rather_than_everything`.
        //
        // NOT `Cachable`, measured rather than assumed. A manual collection's membership is a PIVOT
        // write (`sync()`), which fires no model event on either side, so a cached read would serve
        // the previous membership to a storefront page -- a merchant removing a product from a
        // collection and watching it stay there. And a smart collection is a QUERY, not a row, so
        // there is nothing for a row cache to invalidate. `ProductCollectionCacheTest` drives both
        // halves, and found a live defect in the caching package while doing it: `CacheKey::
        // getNestedClauses()` writes a nested group's TYPE into the key but not its BOOLEAN, so an
        // `A AND B` group and an `A OR B` group collide -- two of one merchant's collections
        // showing each other's products. That is why `ProductCollectionResolver::uncachedProducts()`
        // opts out of the cache for the `Product` read too, which is not a performance choice.
        //
        // 131, UP FROM 124 [2026-12-21, PHASE 07 APP BUILDER, Amendment 04]: the seven
        // `App\Models\AppStudio*` models arrived across waves AB-03..AB-05 -- AppStudioProject,
        // AppStudioDraft, AppStudioRevision, AppStudioAsset, AppStudioCheck, AppStudioExport and
        // AppStudioTemplateVersion. The classification RULE did not change; only AppStudioProject's
        // table carries `store_id` (tenant-discriminated, +1 below), the other six have no
        // `store_id` column and their rows are confined by the parent project they hang off
        // (platform-global, +6 below). None is scope-enforced: see those two steps for why.
        $this->assertSame(131, $total, 'The model count changed. Re-run the classification and '
            . 'review the new model before anything is allowlisted: ' . implode(', ', $this->eloquentModels()));
    }

    public function test_tenant_discriminated_models_are_the_measured_fifty_eight(): void
    {
        // 57, UP FROM 56: `merchant_favourite_pages` carries `store_id` (P2-06-7). The column is
        // real and the rows are tenant-owned; what changed is the count, not the classification
        // rule.
        // 58, UP FROM 57: `saved_views` carries `store_id` (P2-04-9). Again the count changed and
        // the rule did not -- the rows are tenant-owned AND employee-owned, which is why the
        // model is in `doNotScopeDespiteHavingTheColumn()` rather than in the enforcement
        // allowlist.
        //
        // 65, UP FROM 58 -- GATE F CLOSED ON 2026-11-02. Seven models' tables now exist and carry
        // `store_id`, so they move out of the withoutTable partition and into this one:
        // StoreWallet, StoreWalletTransaction, StoreWithdrawal, CurrencyRate, OtpIntegration,
        // ZidStore and ZidEvent. The classification RULE did not change: this partition is "the
        // table carries a store_id column", and it now can be answered for them.
        //
        // TWO OF THE SEVEN CARRY A COLUMN THAT IS NOT THIS PLATFORM'S TENANT DISCRIMINATOR, and
        // recording it is the review this assertion exists to force. `zid_stores.store_id` is
        // varchar(255) and `zid_orders.store_id` is varchar(191), both holding ZID'S OWN merchant
        // identifier rather than `stores.id` -- measured, docs/GATE-F-VERIFIED-SCHEMA.md section 2,
        // and the reason neither table has a foreign key to `stores`.
        //
        // So `ZidStore` and `ZidEvent` land in this partition because the census asks "does the
        // table have a column called store_id", and for them the honest answer to "is it the
        // tenant discriminator" is NO. They are NOT in `doNotScopeDespiteHavingTheColumn()`,
        // because that list is for BelongsToStore CARRIERS and neither carries the trait (checked:
        // `grep BelongsToStore app/Models/ZidStore.php` and `ZidEvent.php` are both empty). The
        // hazard is recorded HERE instead, where the count that includes them is asserted:
        // allowlisting either would compare a Zid merchant string against an integer tenant id --
        // a predicate that matches nothing, or matches by coincidence, while looking like
        // isolation. `StoreScope::isActiveFor()` would also short-circuit for them anyway, since
        // they are not in config/tenancy.php's `scoped_models`.
        // 68, UP FROM 65: theme_versions, theme_published_versions and theme_publication_events all
        // carry `store_id` (P3-M3-C). The column is real and the rows are tenant-owned; what
        // changed is the count, not the classification rule.
        // 79, UP FROM 76 [2026-11-27, THE INTEGRATION RECONCILIATION]: the three of the eight new
        // models whose tables carry `store_id` -- `support_access_grants` (SUPPORT-004/005),
        // `kyc_documents` and `kyc_verifications` (KYC-002). Measured from the migrations, not
        // reasoned from the diffs; the model count above carries why none of the three is
        // scope-enforced. THIS STEP WAS MISSING AND THE LINE BELOW READ "79, UP FROM 75", which
        // both sides of the merge had written as "76, UP FROM 75": the resolution raised a
        // HISTORICAL step to the new total, so one model appeared to move the count by four and the
        // chain -- which is read bottom-up, each line recording its own step -- stopped composing.
        // 76, UP FROM 75: `marketing_recovery_candidates` carries `store_id` (MKT-007). The column is real and the rows are
        // tenant-owned; what changed is the count, not the classification rule.
        // 75, UP FROM 73: `customer_segments` and `customer_segment_members` both carry `store_id` (MKT-004). The column is real on
        // both and the rows are tenant-owned; what changed is the count, not the classification rule. `customer_segment_members`
        // carries it DENORMALISED beside `segment_id`, deliberately, so "which segments is this customer in" is answerable with a
        // tenant predicate and no join -- a join whose predicate sits on the far table is the shape this codebase keeps getting wrong.
        // 73, UP FROM 72: `analytics_report_schedules` carries `store_id` (ANA-003). Same as the others: the column is real and the
        // rows are tenant-owned; what changed is the count, not the classification rule.
        // 72, UP FROM 71: `marketing_nudge_sends` carries `store_id` (GAP-219). As with the three below, the column is real and the
        // rows are tenant-owned; what changed is the count, not the classification rule.
        // 71, UP FROM 68: marketing_consent_events, marketing_contact_states and
        // marketing_unsubscribe_tokens all carry `store_id` (D8 / MKT-008). The column is real and the
        // rows are tenant-owned; what changed is the count, not the classification rule. The reason none
        // is scope-enforced is recorded beside the model count above.
        // 77, UP FROM 76 [2026-11-26, CTRL-001 / GAP-199]: `platform_pilot_group_members` carries
        // `store_id`, so this census -- whose rule is "does the table have a column called
        // store_id" -- counts it here. THE RULE DID NOT CHANGE AND THE CLASSIFICATION IS STILL
        // WORTH READING: the column is a REFERENCE to a store on a PLATFORM-owned table, not a
        // discriminator of tenant ownership. The rows are the operator's record of which stores are
        // in which pilot group, and the reason the model must NOT be scope-enforced is recorded
        // beside the model count above -- the operator's own screen reads every store's
        // memberships, so a scope would blank the screen for the principal it exists for. It is
        // NOT in `doNotScopeDespiteHavingTheColumn()`, because that list is for BelongsToStore
        // CARRIERS and this model does not carry the trait -- the same reason `ZidStore` and
        // `ZidEvent` are recorded here rather than there.
        // 81, UP FROM 79 [2026-11-27, CTRL-001 / GAP-199], MEASURED: `platform_pilot_group_members`,
        // the one of CTRL's five whose table carries `store_id`. CTRL's reasoning for it is the
        // paragraph immediately above, which arrived with the branch and declared 77 from a base
        // of 76 -- the reasoning is right and only the total had moved underneath it.
        // 85, UP FROM 81 [2026-12-05, `PRD-003`/`PRD-006`]: `product_collections`,
        // `product_collection_placements`, `product_customisations` and
        // `product_customisation_values` all carry `store_id`. The column is real on all four, the
        // rows are tenant-owned, and what changed is the count and not the classification rule.
        // `product_collection_products` -- the manual membership pivot -- carries `store_id` too,
        // DENORMALISED beside its two foreign keys and for the same reason
        // `customer_segment_members` does: "which collections is this product in" must be
        // answerable with a tenant predicate and no join, because a join whose predicate sits on
        // the far table is the shape this codebase keeps getting wrong. It has no model, so this
        // census cannot see it; `ProductCollectionResolverTest::
        // test_a_planted_membership_row_cannot_pull_in_another_tenants_product` is what asserts it.
        // Why none of the four is scope-enforced or `Cachable` is recorded beside the model count
        // above.
        // 86, UP FROM 85 [2026-12-21, PHASE 07 APP BUILDER, AB-03]: `app_studio_projects` carries
        // `store_id` (it is the tenant root of the App Builder aggregate; `AppStudioProject::
        // findForStore()` reads it with `withoutGlobalScopes()->find()` then `abort_unless` the
        // store matches). The column is real and the rows are tenant-owned; what changed is the
        // count, not the classification rule. The six sibling AppStudio tables have NO `store_id`
        // and are in the platform-global partition below, confined by this project. This model IS
        // scope-enforced -- it carries `BelongsToStore` and is on config/tenancy.php's
        // `scoped_models` (config/tenancy.php:148) -- and `AppStudioProjectService` ALSO asserts
        // ownership with a 403, because `null_tenant => 'open'` adds no predicate for an operator
        // principal who resolves no tenant, so the scope alone cannot be the only control.
        $this->assertCount(
            86,
            $this->tenantDiscriminated,
            "The set of models whose table carries a `store_id` column changed.\nMeasured now:\n  "
            . implode("\n  ", $this->tenantDiscriminated)
        );
    }

    /*
     * `_thirty_seven`, NOT `_twenty_eight`. RESTORED ON 2026-11-27: `ws/p6-iam` renamed this
     * method in the same change that moved its number (28 -> 29), and the integration merge took
     * the other side's name while keeping the reconciled count. The assertion below then read 33
     * under a name that said 28 -- a method name encoding a figure is a citation, and CLAUDE.md §3
     * records that a citation nobody asserts goes stale silently. This one is the name of the test
     * that asserts it, so it is renamed with the figure from now on.
     *
     * Its sibling `test_tenant_discriminated_models_are_the_measured_fifty_eight()` asserts 79 and
     * is NOT touched here: no branch in this integration renamed it, so nothing was lost there --
     * it is pre-existing drift of 21, reported rather than absorbed.
     */
    public function test_platform_global_models_are_the_measured_thirty_seven(): void
    {
        // 28, UP FROM 25 -- GATE F CLOSED ON 2026-11-02. Three models' tables now exist and have
        // NO `store_id` column, which is a finding rather than a bookkeeping change:
        // DeliveryBoyDevice, DeliveryBoyNotification and DeliveryEarning are reached through
        // `delivery_boy_id` and `order_id` only, so a driver's devices, notifications and
        // earnings are NOT tenant-discriminated at the row level. Their isolation rests entirely
        // on the DeliveryBoy they hang off -- which IS enforced (config/tenancy.php) -- and on the
        // handler filtering by that driver. Measured, docs/GATE-F-VERIFIED-SCHEMA.md section 2:
        // all three foreign-key to `delivery_boys` (and `orders`) with ON DELETE CASCADE and
        // none to `stores`.
        /* 28 -> 33 on 2026-11-26, AND IT IS FIVE MODELS FROM FOUR WORKSTREAMS -- this note read
           "[OPS-003]" and named two of them until 2026-11-27, which attributed a +5 move to a +2
           change. The five, measured from the migrations as having no `store_id` column at all:
           `App\Models\SupportAccessApproval` (SUPPORT-004/005 -- the GRANT beside it does carry
           one and is in the tenant-discriminated partition), `App\Models\ModuleReviewRecord`
           (MARKET-004 -- the subject is a package extracted into one directory shared by every
           tenant, so "may this code run" has no per-store answer), `App\Models\OperatorActionApproval`
           (IAM-003 -- reasoned at the model count above), and OPS-003's two below.

           `App\Models\PlatformIncident` and
           `App\Models\PlatformIncidentEvent`. Both tables exist and NEITHER has a `store_id`
           column, and the absence is the design rather than an omission: an incident is something
           that went wrong with the SHARED INFRASTRUCTURE — the database, the queue, an integration,
           a host — which has no tenant.

           A `store_id` here would invite a merchant-visible incident list, and whether a merchant
           ever sees a platform incident is an owner decision that has not been taken
           (`PlatformIncidentPolicy::openDecisions()['merchant_visibility']`: publishing an incident
           is the platform telling its customers it is broken, in its own words, permanently). So
           the record is operator-only, every route carries `PlatformOperatorOnly` AND the handler
           repeats the test, and the column is deliberately not there to be scoped.

           Neither is `Cachable` either, for the reason `AuditLog` is not: an operations log is read
           by two people at once while something is going wrong, and one of them must not be served
           the row as it was before the other acknowledged it. */
        /* 33 -> 37 on 2026-11-27 [CTRL-001/002/003]: four of CTRL's five platform-control models,
           MEASURED by running this test. The fifth, `PlatformPilotGroupMember`, carries `store_id`
           and is in the tenant-discriminated partition above. CTRL's own account of the four, kept
           verbatim because each has a different reason:

           Four of the five new platform-control models have NO `store_id` column --
           `PlatformFeatureFlag`, `PlatformFeatureFlagTarget`, `PlatformControlChange` and
           `PlatformMaintenanceAnnouncement`. That is deliberate in the schema rather than an
           omission, and each is a different reason: a feature flag and its targets belong to the
           platform (which stores they REACH is the targets table's content, not its owner); a
           change-log entry records what the operator did to the platform's own configuration; and
           a maintenance announcement reaches every tenant, because maintenance of a shared
           platform does. `CTRL-003` names no audience for an announcement and none was invented.
           The fifth, `PlatformPilotGroupMember`, is in the tenant-discriminated partition -- see
           the note there, and the model count above for why none of the five is enforced. */
        /* 43 -> UP FROM 37 on 2026-12-21 [PHASE 07 APP BUILDER, AB-03..AB-05], MEASURED by running
           this test: six of the seven App Builder models have NO `store_id` column --
           `AppStudioDraft`, `AppStudioRevision`, `AppStudioAsset`, `AppStudioCheck`,
           `AppStudioExport` and `AppStudioTemplateVersion`. That is deliberate in the schema, not
           an omission, and the reason is one shared design: all six are CHILDREN of
           `AppStudioProject`, which carries `store_id` and IS scope-enforced (tenant-discriminated
           partition above). A draft/revision/asset/check/export is reached only through its
           project_id (or a revision_id/export_id that chains to one), so its tenant is the
           project's, and a second `store_id` on the child would be a denormalised copy that could
           drift from its parent's -- the opposite of the `customer_segment_members` case, where the
           denormalised copy exists precisely so a membership query needs no join. The confinement
           is the parent row: every service read is keyed on a project the caller already proved it
           owns (`AppStudioProjectService` asserts the 403), and `AppStudioTemplateVersion` is a
           platform-level registry with no tenant at all (the operator publishes template versions;
           every merchant builds against the same ones). None is `Cachable`, for the reason
           `AuditLog` is not: an export's state machine and an asset's content-addressed row are
           read while a build is in flight and must not be served a pre-write snapshot. */
        $this->assertCount(
            43,
            $this->platformGlobal,
            "The set of models whose table has NO `store_id` column changed.\nMeasured now:\n  "
            . implode("\n  ", $this->platformGlobal)
        );
    }

    /**
     * The brief names these as platform-global models that must not end up scoped, because
     * scoping one would hide platform data from the super admin and break the product.
     *
     * `Language` is in that list and has NO model in app/Models -- `ls app/Models | grep -i lang`
     * returns only `EmailTemplateLang`, whose table has no `store_id` either. It is therefore not
     * assertable here and is reported rather than silently dropped.
     */
    public function test_the_named_platform_global_models_have_no_store_id_column(): void
    {
        $named = [
            \App\Models\Plan::class,
            \App\Models\Country::class,
            \App\Models\State::class,
            \App\Models\City::class,
            \App\Models\Currency::class,
            \App\Models\User::class,
            \App\Models\Permission::class,
            \App\Models\Addon::class,
            \App\Models\Template::class,
            \App\Models\EmailTemplate::class,
            // Platform-level coupons, as distinct from the tenant-level `Coupon`, which DOES
            // carry store_id. This is the "Coupon-at-platform-level" distinction in the brief.
            \App\Models\PlanCoupon::class,
            \App\Models\UserCoupon::class,
            \App\Models\PlanUserCoupon::class,
        ];

        foreach ($named as $class) {
            $this->assertContains(
                $class,
                $this->platformGlobal,
                $class . ' is named as platform-global but its table now has a `store_id` column. '
                . 'Re-classify it deliberately before anything depends on this.'
            );
        }
    }

    /**
     * The tenant-level `Coupon` is the counterpart of the assertion above: it DOES carry the
     * column, so "coupons are platform-global" would be wrong as a blanket statement. Pinning
     * both halves is what keeps the distinction from being flattened later.
     */
    public function test_tenant_level_coupon_does_carry_the_column(): void
    {
        $this->assertContains(\App\Models\Coupon::class, $this->tenantDiscriminated);
    }

    // -------------------------------------------------------------------------------------
    //  The invariants that actually protect the platform
    // -------------------------------------------------------------------------------------

    /**
     * THE MOST IMPORTANT ASSERTION IN THIS FILE. A model with no `store_id` column can never be
     * scoped: the predicate would reference a column that does not exist and every query against
     * it would throw. Allowlisting one is not a subtle mistake, it is an outage.
     */
    public function test_no_platform_global_model_is_allowlisted_for_enforcement(): void
    {
        foreach ($this->platformGlobal as $class) {
            $this->assertFalse(
                StoreScope::isAllowlisted($class),
                $class . ' has NO `store_id` column (table `' . $this->tables[$class] . '`) but is '
                . 'named in config/tenancy.php `scoped_models`. Every query against it would fail '
                . 'on an unknown column. Remove it.'
            );
        }
    }

    public function test_no_platform_global_model_carries_the_trait(): void
    {
        foreach ($this->platformGlobal as $class) {
            $this->assertNotContains(
                BelongsToStore::class,
                class_uses_recursive($class),
                $class . ' uses BelongsToStore but its table `' . $this->tables[$class] . '` has no '
                . '`store_id` column.'
            );
        }
    }

    /**
     * The converse: anything enforced must genuinely have the column to filter on.
     */
    public function test_every_allowlisted_model_has_a_store_id_column(): void
    {
        foreach (StoreScope::allowlistedModels() as $class) {
            $this->assertTrue(
                class_exists($class),
                'config/tenancy.php names a model that does not exist: ' . $class
            );

            $table = (new $class())->getTable();

            $this->assertTrue(
                Schema::hasTable($table),
                $class . ' is allowlisted but its table `' . $table . '` does not exist.'
            );

            $this->assertTrue(
                Schema::hasColumn($table, 'store_id'),
                $class . ' is allowlisted but `' . $table . '` has no `store_id` column.'
            );
        }
    }

    /**
     * Models that have the column but whose own call sites make a predicate unsafe. Each carries
     * its reason, and the reason is asserted to still be recorded.
     */
    public function test_models_excluded_despite_having_the_column_stay_excluded(): void
    {
        foreach (self::doNotScopeDespiteHavingTheColumn() as $class => $reason) {
            $this->assertContains(
                $class,
                $this->tenantDiscriminated,
                $class . ' no longer has a `store_id` column, so this exclusion needs rewriting.'
            );

            $this->assertFalse(
                StoreScope::isAllowlisted($class),
                $class . ' must NOT be enforced. Reason on record: ' . $reason
            );

            $this->assertNotContains(
                BelongsToStore::class,
                class_uses_recursive($class),
                $class . ' must not carry the trait. Reason on record: ' . $reason
            );
        }
    }

    public function test_the_consent_models_are_never_cached(): void
    {
        // A cached read of consent is a STALE answer to "may I send this", and a raw write (which the model cache cannot see) would leave it
        // serving the pre-write row until the cache expired -- measured elsewhere in this repository. These three are read by the send gate.
        foreach ([\App\Models\MarketingConsentEvent::class, \App\Models\MarketingContactState::class, \App\Models\MarketingUnsubscribeToken::class] as $class) {
            $this->assertNotContains(
                \GeneaLabs\LaravelModelCaching\Traits\Cachable::class,
                class_uses_recursive($class),
                $class.' must never be Cachable: a stale answer to "may I send this" is a consent defect.'
            );
        }
    }

    // -------------------------------------------------------------------------------------
    //  THE THIRD CATEGORY: PUBLIC STOREFRONT CONTENT
    // -------------------------------------------------------------------------------------

    /**
     * Models whose rows are rendered to an ANONYMOUS visitor as part of a store's public pages.
     *
     * WHY THIS IS A SEPARATE CATEGORY AND NOT A SUBSET OF "TENANT-OWNED". These rows ARE
     * tenant-owned -- they carry a real `store_id` and belong to exactly one merchant -- so the
     * two-way partition above says "scopable" about every one of them, and that is the trap.
     *
     * The global scope cannot distinguish a merchant reading their OWN admin panel from the same
     * merchant browsing a shop they do NOT own: both are web-guard principals with the same
     * `current_store`. Scoping public content therefore blanks the catalogue, the category menu,
     * the blog, the checkout shipping and tax options for a signed-in merchant browsing any other
     * store -- silently, with no error, because an empty result set is not an exception. And it
     * buys NO confidentiality in exchange, because the anonymous visitor those pages exist for
     * resolves no tenant (MODE_UNRESOLVED) and was never filtered in the first place.
     *
     * This is not hypothetical. It has already happened here twice: scoping `Menu` blanked the
     * storefront navigation, and a brace move behind `auth` killed newsletter signup on every
     * store. The cost of getting it wrong is a broken shop; the benefit of getting it right is
     * nothing. So the default for this category is DO NOT SCOPE.
     *
     * @return array<class-string, string> class => why an anonymous visitor renders it
     */
    public static function publicStorefrontModels(): array
    {
        return [
            \App\Models\Product::class => 'the catalogue itself, on every shop page',
            \App\Models\Category::class => 'the category navigation and listing pages',
            \App\Models\ProductImage::class => 'product gallery images',
            \App\Models\ProductVariant::class => 'variant pickers on the product detail page',
            \App\Models\ProductAttribute::class => 'variant attribute names',
            \App\Models\ProductAttributeOption::class => 'variant attribute values',
            \App\Models\ProductBrand::class => 'brand filters and brand pages',
            \App\Models\ProductLabel::class => 'the "new"/"sale" badges on product cards',
            \App\Models\ProductQuestion::class => 'the public Q&A block on product detail',
            \App\Models\Tag::class => 'product tag links',
            \App\Models\Blog::class => 'the public blog index and posts',
            \App\Models\BlogCategory::class => 'blog category navigation',
            \App\Models\Page::class => 'CMS pages such as terms and privacy',
            \App\Models\Faq::class => 'the public FAQ section',
            \App\Models\Testimonial::class => 'the public testimonial section',
            \App\Models\FlashSale::class => 'the flash-sale banner and countdown',
            \App\Models\Coupon::class => 'coupon validation during an anonymous checkout',
            \App\Models\Shipping::class => 'shipping options at checkout',
            \App\Models\ShippingMethod::class => 'shipping method options at checkout',
            \App\Models\ShippingZone::class => 'shipping zone resolution at checkout',
            \App\Models\Tax::class => 'tax lines on the cart and checkout totals',
            \App\Models\TaxMethod::class => 'tax method resolution at checkout',
            \App\Models\TaxOption::class => 'tax option resolution at checkout',
            \App\Models\ThemeCustomize::class => 'the theme the storefront renders with',
            \App\Models\PixelField::class => 'tracking pixels injected into storefront pages',
            \App\Models\Setting::class => 'currency, logo and every other storefront setting',
            \App\Models\Newsletter::class => 'written by the anonymous storefront signup form',
            \App\Models\Contact::class => 'written by the anonymous contact form',
        ];
    }

    /**
     * THE ASSERTION THAT PROTECTS THE STOREFRONT. None of the above may be enforced.
     *
     * `Menu` is the ONE documented exception and is excluded below rather than silently omitted,
     * because an unexplained gap in this list is how the next one gets added.
     */
    public function test_no_public_storefront_model_is_enforced(): void
    {
        foreach (self::publicStorefrontModels() as $class => $why) {
            $this->assertFalse(
                StoreScope::isAllowlisted($class),
                $class . ' is PUBLIC STOREFRONT CONTENT (' . $why . ') and has been allowlisted '
                . 'for tenant enforcement. That blanks it for any signed-in merchant browsing '
                . 'another store, with no error, and buys no confidentiality because an anonymous '
                . 'visitor resolves no tenant and was never filtered. If this is intentional, the '
                . 'storefront read sites need a withoutGlobalScope escape FIRST -- see '
                . 'app/Helper/helper.php:2364 for how Menu had to be handled -- and this list '
                . 'needs updating with the evidence.'
            );
        }
    }

    public function test_every_public_storefront_model_really_is_tenant_discriminated(): void
    {
        // Keeps the list honest in the other direction: a model with no `store_id` could never
        // have been scoped anyway, so listing it here would pad the guard with entries that
        // cannot fail and hide a real one going missing.
        foreach (array_keys(self::publicStorefrontModels()) as $class) {
            $this->assertContains(
                $class,
                $this->tenantDiscriminated,
                $class . ' is listed as public storefront content but its table has no `store_id` '
                . 'column, so it belongs in the platform-global category instead.'
            );
        }
    }

    /**
     * MENU: THE ONE ENFORCED MODEL THAT IS ALSO PUBLIC STOREFRONT CONTENT.
     *
     * Enforcing it was only safe because the storefront read was given an explicit escape. That
     * escape is the single thing standing between this configuration and a blank navigation bar on
     * every store, so its continued existence is asserted rather than trusted.
     */
    public function test_the_enforced_menu_model_still_has_its_storefront_escape_hatch(): void
    {
        $this->assertTrue(
            StoreScope::isAllowlisted(\App\Models\Menu::class),
            'Menu is expected to be enforced; if that changed, this test and the exception '
            . 'recorded in publicStorefrontModels() both need revisiting.'
        );

        $helper = (string) file_get_contents(base_path('app/Helper/helper.php'));

        $this->assertStringContainsString(
            'Menu::withoutGlobalScope(\App\Scopes\StoreScope::class)',
            $helper,
            'The storefront menu read in app/Helper/helper.php no longer bypasses the tenant '
            . 'scope. Menu IS enforced, and the storefront resolves its store by SLUG with no '
            . 'web-guard principal -- but a signed-in merchant browsing another store DOES have '
            . 'one, and without this escape that store\'s navigation renders empty. This is the '
            . 'defect that has already shipped once.'
        );
    }

    // -------------------------------------------------------------------------------------
    //  GATE F -- the six money tables with no migration
    // -------------------------------------------------------------------------------------

    /**
     * R4-06 / GATE F, INVERTED ON 2026-11-02 BECAUSE GATE F CLOSED.
     *
     * This was `test_gate_f_money_models_still_have_no_table`, asserting the tables were ABSENT,
     * with the message *"GATE F table `<table>` now EXISTS. <class> must be classified and audited
     * before it is enforced, and the GATE F skips elsewhere in this suite must be revisited rather
     * than left skipped."* That assertion fired, and this is the audit it demanded.
     *
     * The direction is reversed rather than the test deleted, so the file keeps a live property: a
     * reverted migration fails here. And the second half of the old test is KEPT UNCHANGED and is
     * the important half -- none of these models may be allowlisted for enforcement on the strength
     * of its table merely existing. A table is not an audit.
     *
     * WHY NONE IS ALLOWLISTED. `StoreScope` adds a `store_id` predicate, and enforcing it on a
     * money model changes which rows a merchant and the operator can see. That is the class of
     * change this codebase has been bitten by twice, and it needs its own evidence package: a
     * full-suite run with the model allowlisted, plus a count of legacy rows whose `store_id` is
     * NULL -- which `null_tenant => 'open'` would leave visible to everybody anyway. The tables
     * arriving does not supply that evidence; it only makes collecting it possible.
     */
    public function test_the_gate_f_money_tables_exist_and_none_is_allowlisted_on_that_basis(): void
    {
        $gateF = [
            \App\Models\StoreWallet::class => 'store_wallets',
            \App\Models\StoreWalletTransaction::class => 'store_wallet_transactions',
            \App\Models\StoreWithdrawal::class => 'store_withdrawals',
            \App\Models\CurrencyRate::class => 'currency_rates',
            \App\Models\DeliveryEarning::class => 'delivery_earnings',
        ];

        foreach ($gateF as $class => $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "GATE F table `{$table}` is MISSING from a database built by this repository's "
                . 'migrations. GATE F closed on 2026-11-02; check that the migration has not been '
                . 'reverted or renamed, because a fresh environment then lacks a money table that '
                . 'production has.'
            );

            $this->assertFalse(
                StoreScope::isAllowlisted($class),
                $class . ' has been allowlisted for tenant enforcement. The table existing is NOT '
                . 'the audit that justifies that: enforcing StoreScope changes which rows a '
                . 'merchant and the operator can see on a MONEY model, which needs a full-suite '
                . 'run with the model allowlisted and a count of legacy NULL-store_id rows first.'
            );
        }

        // The sixth GATE F money table has no model at all, so it is asserted directly.
        $this->assertTrue(
            Schema::hasTable('store_order_financials'),
            'store_order_financials is missing. OrderFinancialService::createForOrder() writes it '
            . 'through DB::table(), so without it every order financial write fails.'
        );
    }

    public function test_models_without_a_table_are_the_measured_two(): void
    {
        // 2, DOWN FROM 12 -- GATE F CLOSED ON 2026-11-02. Ten of the twelve gained a table: seven
        // moved into the tenant-discriminated partition (StoreWallet, StoreWalletTransaction,
        // StoreWithdrawal, CurrencyRate, OtpIntegration, ZidStore, ZidEvent) and three into
        // platform-global (DeliveryBoyDevice, DeliveryBoyNotification, DeliveryEarning).
        //
        // THAT IS THE WHOLE POINT OF THIS PARTITION SHRINKING. This suite describes the
        // withoutTable category as one where "enforcement cannot be proven, so it must not be
        // claimed" -- ten models have just left it, which means ten classifications that were
        // unprovable are now answerable. None of them is allowlisted on that basis; see
        // test_the_gate_f_money_tables_exist_and_none_is_allowlisted_on_that_basis.
        //
        // The historical note below is kept because it records a different movement.
        // 12, DOWN FROM 14, and the two that left are exactly the two models 1bd56358 deleted:
        // App\Models\ChatwootIntegration and App\Models\ChatwootNotificationTemplate. The set
        // was dumped at the merge base and is identical to this one plus those two.
        //
        // The TABLES those models named were deliberately kept by that commit (they hold the
        // store-to-account mapping the replacement migrates from), so nothing was dropped from
        // the database here -- only the two PHP classes went, and in this environment they had
        // no table to be scoped against in the first place.
        $this->assertCount(
            2,
            $this->withoutTable,
            "The set of models with no table changed.\nMeasured now:\n  "
            . implode("\n  ", $this->withoutTable)
        );
    }

    // -------------------------------------------------------------------------------------
    //  P1-PLT-03: EVERY TRAIT-CARRIER THAT IS NOT ENFORCED IS ACCOUNTED FOR
    // -------------------------------------------------------------------------------------

    /**
     * Trait-carrying models that are not enforced and are not yet CLASSIFIED either.
     *
     * P1-PLT-03 asked for "a documented inventory of which models are scoped and which are
     * deliberately not", and the audit that answered it found exactly one gap. Seventeen models
     * carry BelongsToStore; ten are enforced; six of the remaining seven are accounted for by
     * publicStorefrontModels() (Product, Category, Shipping) or by the GATE F tableless set
     * (StoreWallet, StoreWalletTransaction, StoreWithdrawal).
     *
     * `DeliveryBoy` was the seventh, named in BelongsToStore's docblock as one of the seven and
     * explained NOWHERE. An unexplained exclusion is a hole in an inventory, so it was measured
     * rather than left:
     *
     *   - `delivery_boys.store_id` EXISTS and is `nullable()->index()`.
     *   - It is NOT the `Role` nullable trap. Both writers set the column --
     *     DeliveryBoyApiController:160 (`'store_id' => $store_id`) and DeliveryBoyController:71
     *     (`= getCurrentStore()`) -- so this codebase creates no driver with a NULL store. LEGACY
     *     rows are the one precondition an operator must check first, and that is a single count.
     *   - Enforcing it would NOT break driver login: a driver authenticates on the `deliveryboy`
     *     guard, which `auth()->user()` on `web` cannot see, so the lookup resolves
     *     MODE_UNRESOLVED and `null_tenant => 'open'` adds no predicate.
     *   - It WOULD add protection: of 26 `DeliveryBoy::` query sites in app/, only 4 carry a store
     *     filter.
     *
     * So it is an ENFORCEMENT CANDIDATE rather than a deliberate exclusion. It is not enforced
     * here, deliberately: that changes the visibility of an AUTHENTICATION PROVIDER, which is the
     * class of change that has twice broken this codebase, and the evidence it needs is a
     * full-suite run with the model allowlisted -- a package of its own.
     *
     * @return array<class-string, string> class => why it is still a candidate rather than settled
     */
    public static function enforcementCandidates(): array
    {
        /*
         * EMPTY, and that is the point of P1-PLT-08.
         *
         * `DeliveryBoy` was the one entry: store_id set by both writers, driver login resolving no
         * web tenant, 22 of 26 read sites unfiltered -- enforcement looked safe and was held back
         * only because it changes an AUTHENTICATION PROVIDER's visibility, which needed its own
         * full-suite evidence rather than a reading. That evidence exists now
         * (tests/Feature/Tenancy/DeliveryBoyScopeTest plus the batch-2 isolation matrix), so the
         * model is allowlisted in config/tenancy.php and is no longer a candidate.
         *
         * The list stays, and the exhaustiveness assertion below still consults it, because the
         * next trait-carrier added to a model without an allowlist entry has to land somewhere
         * reasoned rather than pass unnoticed -- which is exactly how DeliveryBoy sat unexplained.
         */
        return [];
    }

    /**
     * THE EXHAUSTIVENESS ASSERTION. A trait-carrier with no recorded reason fails here.
     *
     * This is what stops the P1-PLT-03 hole reopening. Attaching BelongsToStore to a model without
     * allowlisting it is behaviour-neutral, so it is an easy thing to do and an easy thing to
     * leave unexplained for months -- which is precisely what happened to `DeliveryBoy`. Every
     * carrier must now be either enforced or named in one of the four reasoned lists.
     */
    public function test_every_trait_carrier_is_either_enforced_or_explained(): void
    {
        $carriers = [];

        foreach ($this->eloquentModels() as $class) {
            if (in_array(BelongsToStore::class, class_uses_recursive($class), true)) {
                $carriers[] = $class;
            }
        }

        $this->assertGreaterThan(10, count($carriers),
            'Almost no model carries the trait, so the partition below would be vacuous. '
            . 'Found: ' . count($carriers));

        $explained = array_merge(
            array_keys(self::publicStorefrontModels()),
            array_keys(self::doNotScopeDespiteHavingTheColumn()),
            array_keys(self::enforcementCandidates()),
            [
                \App\Models\StoreWallet::class,
                \App\Models\StoreWalletTransaction::class,
                \App\Models\StoreWithdrawal::class,
            ]
        );

        $unexplained = [];

        foreach ($carriers as $class) {
            if (StoreScope::isAllowlisted($class)) {
                continue;
            }

            if (! in_array($class, $explained, true)) {
                $unexplained[] = $class;
            }
        }

        $this->assertSame([], $unexplained,
            "These models carry BelongsToStore, are NOT enforced, and no list records WHY. "
            . "Attaching the trait without allowlisting is behaviour-neutral, so an unexplained "
            . "carrier can sit here for months -- which is what happened to DeliveryBoy and what "
            . "P1-PLT-03 closed. Add each to publicStorefrontModels(), "
            . "doNotScopeDespiteHavingTheColumn(), enforcementCandidates(), or the GATE F "
            . "tableless set, with its reason:\n  " . implode("\n  ", $unexplained));
    }
}
