<?php

namespace Tests\Unit\Saas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `SAAS-006` / `SAAS-003` / `EX-011` — WHO ELSE COULD PRUNE CONTENT ON A DOWNGRADE?
 * =================================================================================================
 *
 * THE GAP THIS CLOSES, QUOTED FROM `SAAS-006`'s OWN ROW: *"«محتوى» (content) is broader than
 * stores, staff and products: the guard proves that `assignPlan()` removes no rows at all, which
 * covers every content type by construction, **but only for that method** — a content type pruned
 * by some other actor on downgrade would not be caught, and **no such actor was enumerated**."*
 *
 * `SubscriptionLifecycleDestroysNothingTest` is the existing guard and is excellent at what it
 * does: it enumerates the SAFE SET of removal statements inside `User::assignPlan()`, so an
 * unthought-of removal verb in that method is caught by default. What it cannot see is anything
 * OUTSIDE that method. It covers three further files by NAME (the two auth handlers and
 * `SetLocate`) and the schedule by a list of six dangerous WORDS — and a list of dangerous
 * spellings is always short by the one nobody thought of, which is the rule that file's own
 * docblock states and that its schedule case does not follow.
 *
 * So this file asks the question the other one cannot: **is there any actor other than
 * `assignPlan()` that could remove content because a plan changed?** Three mechanisms can be such
 * an actor, and each is enumerated from the application rather than from a list typed here.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WAS MEASURED, AND THE ANSWER IS "ONE, AND IT IS BENIGN"
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A CONSEQUENCE ACTOR.** `assignPlan()` saves the `User` and writes `stores` and `users` rows.
 *    If anything observed those writes it would run on every plan change and the existing guard,
 *    which reads only `assignPlan()`'s own source, would never see it. MEASURED: **`User` has no
 *    observer and no model-event hook at all** — no `User::observe()` anywhere, and no `booted()`,
 *    `static::updated`, `static::saved`, `static::deleting`, `static::deleted` or
 *    `static::creating` in `app/Models/User.php`. So `assignPlan()`'s own body really is the whole
 *    story for a plan change, which is the premise the existing guard rests on and never asserted.
 *
 * 2. **A SCHEDULED ACTOR.** Four commands are scheduled and none is a subscription sweep. Each is
 *    declared below with what it is, and each one's class is read for a removal.
 *
 * 3. **A LIMIT-READING ACTOR.** The columns `max_products`, `max_stores`, `max_users` and
 *    `storage_limit` are what a pruner would have to consult to know what now exceeds the plan. So
 *    every method in `app/` that reads one is found, and the ones that ALSO remove a row are
 *    declared. **There are exactly two**, and both remove only `user_active_modules` rows:
 *    `User::assignPlan()` (the removal the existing guard already permits) and
 *    **`PlanController::update()`, which the existing guard never looked at.** That is the
 *    "other actor" `SAAS-006` said was unenumerated: when an operator edits a plan's module list,
 *    this recomputes every subscriber's module entitlements, outside `assignPlan()`. It is benign —
 *    the same table, for the same reason, and module entitlement is the plan, not content — but
 *    "`assignPlan()` is the only place" was not true, and now something says so.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE INSTRUMENT IS PHP'S OWN TOKENISER, AND THE FIRST INSTRUMENT WAS WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * Method bodies are cut with `token_get_all()` by matching braces, and comments are dropped **by
 * token type** (`T_COMMENT`, `T_DOC_COMMENT`) rather than by regex — so a docblock that mentions a
 * limit or a removal cannot be counted, which is CLAUDE.md §3's census-reads-its-own-prose trap and
 * is a live hazard here because this very file discusses both.
 *
 * THE FIRST VERSION SPLIT METHODS WITH A REGEX ON `\n    public function ` AND REPORTED **FOUR**
 * SITES WHERE THERE ARE TWO. `Api\DashboardController` has methods the pattern did not match, so
 * two windows over-spanned and swallowed unrelated removals — `CreateProduct` and `createStoreApi`
 * were reported as limit-readers that delete, and the real methods (`AddProduct`, `createStoreApi`)
 * are clean. The over-report is the harmless direction; the same mis-windowing would equally have
 * MISSED a real site by cutting it in half, and a census whose windows are wrong is wrong in both
 * directions at once. Recorded because the wrong instrument looked exactly as convincing as this
 * one.
 *
 * A plain `TestCase`: this reads source files and boots nothing.
 */
final class DowngradeActorCensusTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * Every way SQL deletion is reachable from Eloquent and the query builder.
     *
     * DELIBERATELY THE SAME LIST AS `SubscriptionLifecycleDestroysNothingTest::REMOVAL_VERBS`, and
     * `test_the_removal_verb_list_has_not_drifted_from_the_existing_guard` asserts the two are
     * identical. Two copies of a security-relevant vocabulary drift, and the drift is silent: the
     * file with the shorter list keeps passing.
     *
     * @var list<string>
     */
    private const REMOVAL_VERBS = [
        'delete', 'forceDelete', 'forceDeleteQuietly', 'deleteQuietly',
        'truncate', 'destroy', 'detach', 'dissociate',
    ];

    /**
     * The four plan-limit columns. A pruner must read one of these to know what now exceeds the
     * plan, which is why they are the census key rather than the word "downgrade".
     *
     * @var list<string>
     */
    private const LIMIT_COLUMNS = ['max_products', 'max_stores', 'max_users', 'storage_limit'];

    /**
     * The only two methods in `app/` that read a plan limit AND remove a row.
     *
     * Declared as `Class::method => what it removes and why that is not content`. Asserted in both
     * directions, so a new one reddens this file and a removed one does too.
     *
     * @var array<string, string>
     */
    private const DECLARED_LIMIT_READING_REMOVERS = [
        'User::assignPlan' =>
            'the entitlement removal the existing guard already permits: '
            . "userActiveModule::where('user_id', ...)->where('module', ...)->delete(). "
            . 'Module entitlement IS the plan, so recomputing it on a plan change is the plan '
            . 'change. No row a merchant created is touched.',
        'PlanController::update' =>
            'THE OTHER ACTOR SAAS-006 SAID WAS UNENUMERATED. When an operator edits a plan, this '
            . "recomputes its subscribers' module entitlements with "
            . "userActiveModule::whereIn('user_id', \$user_ids)->delete() and re-attaches. Outside "
            . 'assignPlan(), which the existing guard does not read -- so "assignPlan() is the only '
            . 'place" was not true. Benign: the same table, for the same reason.',
    ];

    /**
     * The only table either declared remover may delete from.
     *
     * The guard's own words: module entitlement is the plan, not content.
     */
    private const ENTITLEMENT_TABLE_TOKEN = 'userActiveModule::';

    /**
     * The scheduled commands, each with what it is.
     *
     * ENUMERATED FROM `routes/console.php` AND MATCHED AGAINST THIS MAP IN BOTH DIRECTIONS, which
     * is the safe set rather than a list of dangerous words. `routes/console.php` is the whole
     * schedule -- Laravel 11 has no `app/Console/Kernel.php` -- so a recurring deletion nobody
     * drives in a test would have to be declared here first.
     *
     * @var array<string, string> command name => class basename, and what it does
     */
    private const DECLARED_SCHEDULED_COMMANDS = [
        'zid:process-events' => 'ZidProcessEvents: drains the Zid integration event queue',
        'analytics:send-scheduled-reports' => 'SendScheduledAnalyticsReports: emails saved reports',
        'analytics:check-metric-thresholds' => 'CheckMetricThresholds: evaluates metric alerts',
        'marketing:detect-recovery-candidates' => 'DetectRecoveryCandidates: writes recovery candidate rows',
        /*
         * ADDED 2026-12-02 BY `J85`, and checked against `EX-011` and `SAAS-006` first as this
         * case's own failure message instructs.
         *
         * IT REMOVES NO ROW AND TOUCHES NO SUBSCRIPTION STATE. `KycRenewal::sweep()` moves an
         * `approved` document or verification whose `expires_on` has passed into `expired` and
         * writes one audit row per transition — a status TRANSITION and an INSERT, with no delete,
         * truncate or detach anywhere, which the removal check below reads off the command's own
         * class file rather than taking on trust here. Nothing in it reads a plan, a limit or an
         * entitlement, and `KycVerification::isCurrent()` reads the stored DATE, so the sweep
         * cannot grant or withdraw anything — asserted in both directions by
         * `KycExpirySweepCadenceTest::test_the_sweep_changes_no_entitlement_answer`.
         *
         * THE CADENCE IS THE OWNER'S, not engineering's: `J85` authorised *daily* processing in
         * development and test, and `KycExpirySweepCadenceTest` pins the cron expression so a
         * different rate reddens rather than passing.
         */
        'kyc:expire' => 'ExpireKycVerifications: transitions lapsed KYC documents and records, removing nothing',
        /*
         * ADDED 2026-12-06 AT INTEGRATION, both read against `EX-011` and `SAAS-006` before being
         * declared, as this case's failure message requires -- and read in the SERVICE as well as
         * the command, because a command that deletes nothing itself can drive something that does.
         * Measured: `(->|::)delete(`, `forceDelete`, `truncate(` and `(->|::)destroy(` occur ZERO
         * times in `ReleaseRecoveryNudges`, `SendDueMarketingCampaigns`,
         * `App\Services\Marketing\RecoveryNudgeReleaser` and
         * `App\Services\Marketing\CampaignSender`. Neither sweep removes a row of any kind, so
         * neither can prune merchant content by subscription state, which is what those two
         * decisions forbid. Both only SEND, and both are gated on the merchant's own switch: the
         * release sweep runs only for stores whose merchant enabled automation, and the campaign
         * sweep only claims campaigns the merchant scheduled.
         *
         * THEY ARRIVED ON A DIFFERENT BRANCH FROM THIS FILE, which is why they were undeclared: the
         * marketing lane added two `Schedule::command` lines to `routes/console.php` and this
         * census lives in `tests/Unit/Saas`, in no part of that lane's per-slice set. The ratchet
         * did its job -- it reddened at integration with both names in the failure message -- and
         * the cost of that working is that the declaration is written by whoever merges rather than
         * by whoever knows the command best, so both entries were written from the source.
         */
        'marketing:send-due-campaigns' => 'SendDueMarketingCampaigns: sends campaigns the merchant scheduled, removing nothing',
        'marketing:release-recovery-nudges' => 'ReleaseRecoveryNudges: sends queued recovery nudges for stores whose merchant enabled automation, removing nothing',
        /*
         * ADDED 2026-12-21 (Phase 07 App Builder, AB-05), read against EX-011 and SAAS-006 before
         * declaring, as this case's failure message instructs. NEITHER COMMAND CLASS REMOVES A ROW —
         * measured below: `delete`, `forceDelete`, `truncate`, `destroy`, `detach`, `dissociate` occur
         * ZERO times in `RunAppStudioExports` and `PruneAppStudioExports` (both delegate to
         * `AppStudioBuildService`). `run-exports` drains the App Builder export-generation queue and
         * removes nothing. `prune-exports` DOES cause a removal, in the SERVICE not the command:
         * `AppStudioBuildService::pruneExpiredExports()` deletes export ARTEFACT rows past their
         * retention window (design §6.2), keeping the latest two per project. That removal is keyed on
         * RETENTION AGE and the export's own lifecycle — it reads no plan, limit, entitlement or
         * subscription state, and touches only `app_studio_exports`/`app_studio_export_events`, never
         * merchant content (products, stores, orders, users). So it cannot be a downgrade actor: a plan
         * change neither triggers it nor changes what it prunes. This census reads the COMMAND class
         * (clean); the service's own removal is bounded by `AppStudioExport`'s write-once identity
         * guard (I-3/I-4) and covered by the AB-05 retention tests.
         */
        'app-studio:run-exports' => 'RunAppStudioExports: drains the App Builder export-generation queue, removing nothing',
        'app-studio:prune-exports' => 'PruneAppStudioExports: prunes expired export artefacts by retention age (§6.2) via AppStudioBuildService, unrelated to subscription state',
    ];

    /** @var array<string, string> command name => class file */
    private const SCHEDULED_COMMAND_FILES = [
        'zid:process-events' => 'app/Console/Commands/ZidProcessEvents.php',
        'analytics:send-scheduled-reports' => 'app/Console/Commands/SendScheduledAnalyticsReports.php',
        'analytics:check-metric-thresholds' => 'app/Console/Commands/CheckMetricThresholds.php',
        'marketing:detect-recovery-candidates' => 'app/Console/Commands/DetectRecoveryCandidates.php',
        'kyc:expire' => 'app/Console/Commands/ExpireKycVerifications.php',
        'marketing:send-due-campaigns' => 'app/Console/Commands/SendDueMarketingCampaigns.php',
        'marketing:release-recovery-nudges' => 'app/Console/Commands/ReleaseRecoveryNudges.php',
        'app-studio:run-exports' => 'app/Console/Commands/RunAppStudioExports.php',
        'app-studio:prune-exports' => 'app/Console/Commands/PruneAppStudioExports.php',
    ];

    /**
     * Every method in `app/` that reads a plan limit, as `Class::method => body`.
     *
     * @return array<string, string>
     */
    private function limitReadingMethods(): array
    {
        $found = $this->methodsNaming(self::LIMIT_COLUMNS);

        return $found;
    }

    /** @return list<string> the removal verbs present in a body */
    private function removalsIn(string $body): array
    {
        $verbs = [];

        foreach (self::REMOVAL_VERBS as $verb) {
            if (str_contains($body, '->' . $verb . '(')) {
                $verbs[] = $verb;
            }
        }

        return $verbs;
    }

    /**
     * PREMISE: the tokeniser really read the application.
     *
     * Without this every assertion below is vacuously green on an empty set — the failure mode
     * CLAUDE.md names first. Two independent readings, because a scan that found files but cut no
     * method bodies would satisfy a file count alone.
     */
    #[Test]
    public function test_premise_the_scan_reads_the_application_and_cuts_real_methods(): void
    {
        $files = $this->applicationFiles();

        $this->assertGreaterThan(300, count($files),
            'the census found almost no application files, so every assertion here is vacuous. '
            . 'Found ' . count($files) . '.');

        $methods = 0;

        foreach ($files as $relative) {
            $methods += count($this->methodsIn($relative));
        }

        $this->assertGreaterThan(3000, $methods,
            'the tokeniser cut almost no method bodies, so the limit scan below cannot be '
            . 'measuring anything. Cut ' . $methods . '.');

        $readers = $this->limitReadingMethods();

        $this->assertGreaterThan(10, count($readers),
            'almost nothing reads a plan limit, which cannot be true: the limits are enforced at '
            . 'the store, product and user creation doors. Found ' . count($readers) . '.');

        /* And the one method whose body the whole requirement turns on is really in the set, by
           name, so a rename cannot make this file pass vacuously. */
        $this->assertArrayHasKey('User::assignPlan', $readers,
            'User::assignPlan() no longer reads a plan limit. If it moved, this census needs '
            . 're-deriving before it means anything.');
    }

    /**
     * THE CENSUS: every method that reads a plan limit AND removes a row is one of the declared two.
     *
     * Both directions. A new one reddens this file until somebody says what it removes and why that
     * is not content; a declared one that stops removing reddens it too, because then the
     * declaration is describing code that no longer exists.
     */
    #[Test]
    public function test_every_limit_reading_remover_is_declared(): void
    {
        $measured = [];

        foreach ($this->limitReadingMethods() as $identity => $body) {
            if ($this->removalsIn($body) !== []) {
                $measured[] = $identity;
            }
        }

        sort($measured);
        $declared = array_keys(self::DECLARED_LIMIT_READING_REMOVERS);
        sort($declared);

        $this->assertSame($declared, $measured,
            "A method that reads a plan limit and removes a row is the exact shape SAAS-006 and\n"
            . "EX-011 forbid: content pruned because it exceeds a downgraded plan.\n\n"
            . "Declared: " . implode(', ', $declared) . "\n"
            . "Measured: " . implode(', ', $measured) . "\n\n"
            . "If a new one appeared, read it. If it removes only user_active_modules rows it is\n"
            . "an entitlement recompute and belongs in DECLARED_LIMIT_READING_REMOVERS with that\n"
            . "stated. If it removes anything a merchant created, it is a defect, not a declaration."
        );
    }

    /**
     * AND BOTH DECLARED REMOVALS TOUCH ONLY THE ENTITLEMENT TABLE.
     *
     * The declaration above is prose; this is the assertion behind it. Without it, declaring a
     * method would be enough to excuse whatever it deletes — "an exemption so broad it excuses
     * every case", which is one of the ways this project records a test passing for the wrong
     * reason.
     */
    #[Test]
    public function test_both_declared_removals_touch_only_the_entitlement_table(): void
    {
        $readers = $this->limitReadingMethods();

        foreach (array_keys(self::DECLARED_LIMIT_READING_REMOVERS) as $identity) {
            $this->assertArrayHasKey($identity, $readers,
                $identity . ' is declared as a limit-reading remover and is not one any more.');

            $body = $readers[$identity];
            $lines = preg_split('/\R/', $body) ?: [];
            $removalLines = [];

            foreach ($lines as $line) {
                foreach (self::REMOVAL_VERBS as $verb) {
                    if (str_contains($line, '->' . $verb . '(')) {
                        $removalLines[] = trim($line);
                        break;
                    }
                }
            }

            $this->assertNotEmpty($removalLines,
                $identity . ' is declared as removing something and no removal line was found, so '
                . 'this assertion is vacuous for it.');

            foreach ($removalLines as $line) {
                $this->assertStringContainsString(self::ENTITLEMENT_TABLE_TOKEN, $line,
                    $identity . " removes from something other than the module entitlement table:\n  "
                    . $line . "\n\nEX-011 and SAAS-006 permit recomputing module entitlement on a "
                    . 'plan change, because module entitlement IS the plan. They forbid removing '
                    . 'anything a merchant created.');
            }
        }
    }

    /**
     * NOTHING RUNS AS A CONSEQUENCE OF A PLAN CHANGE, which is the premise the existing guard rests
     * on and never asserted.
     *
     * `assignPlan()` saves the `User` and writes `stores` and `users` rows. An observer or a model
     * event on `User` would run on every plan change, and a guard that reads only `assignPlan()`'s
     * own source could never see it prune anything. MEASURED: there is no such actor, and the
     * registrations that DO exist are named so that adding one for `User` reddens this.
     */
    #[Test]
    public function test_nothing_observes_the_user_model(): void
    {
        $provider = $this->sourceWithoutComments('app/Providers/AppServiceProvider.php');

        $this->assertStringNotContainsString('User::observe(', $provider,
            'Something now observes the User model. Read it: an observer on User runs on every '
            . 'plan change, and SubscriptionLifecycleDestroysNothingTest reads only '
            . "assignPlan()'s own source, so it cannot see an observer prune anything.");

        /* THE REGISTRATIONS THAT DO EXIST, by name and in both directions, so this case is a
           statement about the real set rather than about one absent spelling. `Product` appears
           twice: two observers are registered on it.

           `OrderRefund` JOINED ON 2026-12-02 and was READ before this list was moved, which is what
           this assertion is for. `App\Observers\OrderRefundObserver` fires on the `refund_status`
           transition into `Refunded` and reverses a referral commission (`MKT-006`): the refund
           chain writes `order_refunds.refund_status` and assigns `orders.delivered_status` NOWHERE,
           so the order observer could never see a refund that was paid out. It is NOT an actor on a
           plan change -- `assignPlan()` writes `users` and `stores` rows and touches no
           `order_refunds` row, so it cannot run as a consequence of one, which is the property this
           case exists to protect. */
        preg_match_all('/(\w+)::observe\(/', $provider, $matches);
        $observed = array_values(array_unique($matches[1]));
        sort($observed);

        /* FOUR JOINED ON 2026-12-13 AND EACH WAS READ BEFORE THIS LIST MOVED, which is the whole
           point of asserting the set rather than one absent spelling. `Blog`, `Category`,
           `ProductBrand` and `Testimonial` are all registered to the SAME observer,
           `App\Observers\StorefrontImageVariantObserver`, which generates responsive image variants
           on `saved` for the five storefront image columns that previously had no generation point
           at all. NONE IS AN ACTOR ON A PLAN CHANGE, which is the property this case protects:
           `assignPlan()` writes `users` and `stores` rows and touches no `blogs`, `categories`,
           `product_brands` or `testimonials` row, so none of the four can run as a consequence of
           one. `Product` still appears twice -- now three times -- because several observers are
           registered on it. */
        $this->assertSame(
            ['Blog', 'Category', 'Customer', 'Order', 'OrderRefund', 'Product', 'ProductBrand',
                'ProductImage', 'Testimonial'],
            $observed,
            'the set of observed models changed. None of these is `User`, which is what this case '
            . 'is about -- but a new one is worth a look, because an observer on a model '
            . "assignPlan() writes would run on every plan change. Measured: "
            . implode(', ', $observed));

        /* AND NO MODEL-EVENT HOOK INSIDE THE MODEL ITSELF, which is the other way the same actor
           can exist and does not need the provider at all. */
        $user = $this->sourceWithoutComments('app/Models/User.php');

        foreach ([
            'protected static function booted',
            'static::updated(',
            'static::saved(',
            'static::saving(',
            'static::updating(',
            'static::deleting(',
            'static::deleted(',
            'static::creating(',
        ] as $hook) {
            $this->assertStringNotContainsString($hook, $user,
                'app/Models/User.php now registers a model-event hook (' . $hook . '). It will run '
                . 'on every plan change, because assignPlan() saves the User. Read it against '
                . 'EX-011 before removing this assertion.');
        }
    }

    /**
     * EVERY OBSERVER AND LISTENER REMOVES NO ROW.
     *
     * Computed from the directories, not from a typed list, so a new observer or listener joins the
     * census by itself. Event discovery is ON in this application — `Application::configure()`
     * calls `withEvents()` unconditionally and the framework's own `EventServiceProvider` discovers
     * `app/Listeners` — so every class there with a typed `handle()` is live whether or not
     * anything registers it, which is why the whole directory is the subject rather than the
     * registered set.
     *
     * None of these is registered on `User` today. They are in scope anyway, because `assignPlan()`
     * also writes `stores` and `users` rows and `Product` IS observed: an observer that pruned on a
     * write assignPlan makes would be exactly the unenumerated actor.
     */
    #[Test]
    public function test_no_observer_or_listener_removes_a_row(): void
    {
        $subjects = [];

        foreach (['app/Observers', 'app/Listeners'] as $directory) {
            $full = $this->repositoryRoot() . '/' . $directory;

            $this->assertDirectoryExists($full);

            foreach ((array) glob($full . '/*.php') as $path) {
                $subjects[] = $directory . '/' . basename((string) $path);
            }
        }

        /* PREMISE: the glob found them. An empty set would make the loop below vacuous, and the
           two known names are asserted so a directory rename cannot hide it. */
        $this->assertGreaterThanOrEqual(8, count($subjects),
            'the glob found almost no observers or listeners, so this case is vacuous. Found '
            . count($subjects) . '.');
        $this->assertContains('app/Observers/OrderObserver.php', $subjects);
        $this->assertContains('app/Listeners/SuperAdminMenuListener.php', $subjects);

        foreach ($subjects as $relative) {
            $source = $this->sourceWithoutComments($relative);
            $verbs = $this->removalsIn($source);

            $this->assertSame([], $verbs,
                $relative . " removes rows (" . implode(', ', $verbs) . ").\n\n"
                . "An observer or listener runs as a CONSEQUENCE of a write, so one that removes\n"
                . "rows could prune content on a plan change without appearing anywhere in\n"
                . "assignPlan() -- the actor SAAS-006 says was never enumerated. Read it against\n"
                . 'EX-011. If the removal has nothing to do with subscription state, say so here '
                . 'with its evidence rather than deleting the assertion.');
        }
    }

    /**
     * EVERY SCHEDULED COMMAND IS DECLARED, AND NONE OF THEM REMOVES A ROW.
     *
     * THE SAFE SET, NOT A LIST OF DANGEROUS WORDS. `SubscriptionLifecycleDestroysNothingTest`'s
     * schedule case greps `routes/console.php` for `prune`, `cleanup`, `clean-up`, `purge`, `wipe`
     * and `expire` — which is the shape CLAUDE.md says is *always short by the one nobody thought
     * of*, and is the shape that file's own docblock rejects for `assignPlan()`. A command called
     * `subscription:tidy` would pass it. Here the commands are enumerated from the schedule and
     * each must be declared, so an undeclared one reddens this whatever it is called. That case is
     * not removed — it is a cheap second reading and nothing is gained by deleting it.
     */
    #[Test]
    public function test_every_scheduled_command_is_declared_and_removes_no_row(): void
    {
        $schedule = $this->sourceWithoutComments('routes/console.php');

        preg_match_all("/Schedule::command\(\s*'([^']+)'/", $schedule, $matches);

        $measured = $matches[1];
        sort($measured);

        $declared = array_keys(self::DECLARED_SCHEDULED_COMMANDS);
        sort($declared);

        /* PREMISE: the schedule was really read. Zero commands would make the comparison below
           pass against an empty declaration if somebody ever emptied the map too. */
        $this->assertNotEmpty($measured,
            'no scheduled command was found in routes/console.php. Either the schedule moved or '
            . 'the pattern stopped matching, and either makes this case vacuous.');

        $this->assertSame($declared, $measured,
            "The scheduled command set changed.\n\nDeclared: " . implode(', ', $declared)
            . "\nMeasured: " . implode(', ', $measured) . "\n\n"
            . "routes/console.php is the whole schedule -- Laravel 11 has no Console/Kernel.php --\n"
            . "so a recurring deletion nobody drives in a test would have to arrive here. Declare\n"
            . 'the new command with what it does, and check it against EX-011 and SAAS-006 first.');

        foreach ($measured as $command) {
            $this->assertArrayHasKey($command, self::SCHEDULED_COMMAND_FILES,
                $command . ' is declared but its class file is not mapped, so the removal check '
                . 'below would skip it.');

            $source = $this->sourceWithoutComments(self::SCHEDULED_COMMAND_FILES[$command]);
            $verbs = $this->removalsIn($source);

            $this->assertSame([], $verbs,
                $command . ' (' . self::SCHEDULED_COMMAND_FILES[$command] . ') removes rows ('
                . implode(', ', $verbs) . "). A scheduled remover runs with nobody watching, which\n"
                . "is why EX-011 and SAAS-006 are read against the schedule at all. If the removal\n"
                . 'is unrelated to subscription state, say so here with its evidence.');
        }
    }

    /**
     * THE REMOVAL VOCABULARY HAS NOT DRIFTED FROM THE EXISTING GUARD.
     *
     * Two copies of a security-relevant list drift, and the drift is silent: whichever file has the
     * shorter list keeps passing while a new verb goes unexamined in it. Read by reflection rather
     * than duplicated a third time in the assertion.
     */
    #[Test]
    public function test_the_removal_verb_list_has_not_drifted_from_the_existing_guard(): void
    {
        $reflection = new \ReflectionClass(SubscriptionLifecycleDestroysNothingTest::class);
        $constants = $reflection->getConstants();

        $this->assertArrayHasKey('REMOVAL_VERBS', $constants,
            'SubscriptionLifecycleDestroysNothingTest::REMOVAL_VERBS is gone or renamed. It is the '
            . 'other half of this vocabulary; re-point this assertion rather than deleting it.');

        $this->assertSame($constants['REMOVAL_VERBS'], self::REMOVAL_VERBS,
            "The two removal-verb lists have drifted.\n\n"
            . 'Theirs: ' . implode(', ', $constants['REMOVAL_VERBS']) . "\n"
            . 'Ours:   ' . implode(', ', self::REMOVAL_VERBS) . "\n\n"
            . 'Whichever is shorter is now letting a removal verb through unexamined. Make them '
            . 'the same.');
    }
}
