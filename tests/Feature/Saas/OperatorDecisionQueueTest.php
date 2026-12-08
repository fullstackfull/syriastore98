<?php

namespace Tests\Feature\Saas;

use App\Http\Controllers\OperatorDecisionQueueController;
use App\Models\Customer;
use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Models\ModuleReviewRecord;
use App\Models\OperatorActionApproval;
use App\Models\Plan;
use App\Models\PlanRequest;
use App\Models\Store;
use App\Models\User;
use App\Support\Operator\OperatorDecisionQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * ADM-001 / `J35` — THE OPERATOR'S DECISION QUEUE.
 * =================================================================================================
 *
 * `J35` ("must the platform dashboard carry operator decision queues?") was open for nine days and
 * is decided 2026-12-06; the ruling is
 * `docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md`.
 *
 * THE TWO EXCLUSIONS ARE THE LOAD-BEARING HALF OF THE RULING, so they are asserted as hard
 * negatives rather than described. A pending plan payment may be waiting for the PAYER (`J35`'s own
 * measurement of that vocabulary) and a withdrawal is reviewed inside the merchant's own store by a
 * principal holding that store's finance permissions — `routes/web.php` says at that guard that
 * *"finance names 403 for every user including the platform operator"*. A queue that lists rows the
 * operator cannot act on is worse than no queue, so `test_the_two_excluded_populations_stay_out`
 * seeds one of each and asserts they do not appear while a real item does.
 *
 * AND THE SCREEN'S READ-AND-ROUTE CONSTRAINT IS ASSERTED AGAINST THE BOOTED ROUTE TABLE, not
 * against prose: no state-changing route may exist under `platform/decisions`. That is what keeps
 * the queue from becoming a second way to perform the underlying action, and it is the kind of
 * claim that decays silently — a POST added later would otherwise break nothing.
 *
 * THE GATE IS DRIVEN BY CALLING THE HANDLER DIRECTLY as well as over HTTP. CLAUDE.md records why:
 * `PlatformOperatorOnly` aborts before the handler runs, so a handler-level check is invisible to
 * an HTTP test and `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a
 * green suite (`GAP-307`).
 */
final class OperatorDecisionQueueTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->operator = $this->makePlatformAdmin(['language' => 'en']);
        $this->makeStore($this->operator);

        (new User)->flushCache();
        Cache::forget('admin_details');
    }

    private function screen(?string $language = null): string
    {
        if ($language !== null) {
            $this->operator->language = $language;
            $this->operator->save();
            (new User)->flushCache();
        }

        $request = $this->actingAs(User::find($this->operator->id));

        if ($language !== null) {
            $request = $request->withSession(['LANGUAGE' => $language]);
        }

        $response = $request->get('platform/decisions');
        $response->assertOk();

        return (string) $response->getContent();
    }

    // ------------------------------------------------------------------------------ the sources

    private function pendingOperatorAction(?int $storeId = null): OperatorActionApproval
    {
        return OperatorActionApproval::create([
            'action' => 'plan.delete',
            'payload' => $storeId === null ? ['plan_id' => 7] : ['plan_id' => 7, 'store_id' => $storeId],
            'fingerprint' => 'fp-' . $this->uniqueFixtureRef(),
            'state' => OperatorActionApproval::STATE_PENDING,
            'requested_by' => $this->operator->id,
        ]);
    }

    /**
     * `create()` CANNOT BUILD ONE OF THESE, and the reason is worth carrying: `store_id`,
     * `authority` and `subject_type` are all absent from `KycVerification::$fillable` (a
     * deliberate narrowing — a fillable `store_id` is a request-named tenant), so a mass
     * assignment drops them silently and the model's own `saving` guard then refuses the row with
     * *"a KYC verification must name a known authority, not null"*. The authority must also be one
     * of `KycAuthority::ALL` — `store_syria`, `payment_provider`, `government_licence` — and the
     * subject type one of `KycVerification::SUBJECT_TYPES`.
     */
    private function pendingKycRecord(Store $store, User $merchant): KycVerification
    {
        $record = new KycVerification();
        $record->store_id = $store->id;
        $record->authority = KycAuthority::STORE_SYRIA;
        $record->subject_type = KycVerification::COMPANY;
        $record->status = KycVerification::SUBMITTED;
        $record->submitted_at = now()->subDays(4);
        $record->created_by = $merchant->id;
        $record->save();

        return $record;
    }

    #[Test]
    public function test_a_pending_operator_action_is_listed_with_what_is_asked(): void
    {
        $this->pendingOperatorAction();

        $body = $this->screen();

        $this->assertStringContainsString('Permission to run plan.delete', $body);
        $this->assertStringContainsString('Dangerous operator action', $body);
        /* THE CONSEQUENCE OF EACH OUTCOME, which is the half that makes it a decision queue rather
           than a list: approving this one IS performing it. */
        $this->assertStringContainsString('Approving IS performing it', $body);
        $this->assertStringContainsString('The platform itself', $body);
    }

    #[Test]
    public function test_a_decided_operator_action_is_not_listed(): void
    {
        $approval = $this->pendingOperatorAction();
        $approval->state = OperatorActionApproval::STATE_REJECTED;
        $approval->save();

        $body = $this->screen();

        $this->assertStringNotContainsString('Permission to run plan.delete', $body);
        $this->assertStringContainsString('Nothing is waiting for a decision', $body);
    }

    #[Test]
    public function test_a_submitted_verification_is_listed_against_the_store_it_concerns(): void
    {
        [$merchant, $store] = $this->makeTenant();

        /* THE NAMES ARE PINNED TO VALUES CARRYING HTML METACHARACTERS, deliberately. The view prints
           both through `{{ }}`, which is `e()` — so a merchant named `O'Kon` renders as `O&#039;Kon`
           and a store named with `&` as `&amp;`. `makeTenant()` hands back Faker names, and Faker
           lands on an apostrophe name (`Miss Velva O'Kon DVM`) often enough that asserting the RAW
           string here failed only on the seeds that produced one — green in isolation, red under a
           full-suite ordering that advanced the global sequence differently. The sibling
           `test_a_plan_request...` already records this escape and dodged it by keying on an
           apostrophe-free fragment; here the subject IS the name, so the needle is escaped instead
           and the input is pinned so the escaping path runs on every seed, making this a permanent
           positive control for it rather than a latent seed-dependent flake. */
        $merchant->name = "Velva O'Kon DVM";
        $merchant->save();
        $store->name = "O'Kon & Daughters";
        $store->save();
        (new User)->flushCache();

        $this->pendingKycRecord($store, $merchant);

        $body = $this->screen();

        $this->assertStringContainsString('Verification of this merchant for store_syria', $body);
        /* ON BEHALF OF WHICH STORE — named, and linked to the operator's own 360 screen for it.
           The needle is `e()`'d because the view escapes it; a raw needle is the flake above. */
        $this->assertStringContainsString(e($store->name), $body);
        $this->assertStringContainsString('platform/stores/' . $store->id, $body);
        $this->assertStringContainsString(e($merchant->name), $body);
    }

    #[Test]
    public function test_a_pending_verification_document_is_its_own_item(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $record = $this->pendingKycRecord($store, $merchant);

        /* THE DOCUMENT'S OWN GUARD requires a store and authority IDENTICAL to its record's, and
           `kyc_verification_id`, `store_id`, `authority`, `disk` and `storage_name` are all
           non-fillable — so this is built attribute by attribute too. No file is written: this
           case is about the QUEUE, and `KycPrivateStorageTest` owns the storage behaviour. */
        $document = new KycDocument();
        $document->kyc_verification_id = $record->id;
        $document->store_id = $store->id;
        $document->authority = KycAuthority::STORE_SYRIA;
        $document->document_kind = 'commercial_register';
        $document->disk = 'local';
        $document->storage_name = 'kyc/' . $this->uniqueFixtureRef() . '.png';
        $document->original_name = 'register.png';
        $document->mime = 'image/png';
        $document->size_bytes = 1024;
        $document->sha256 = str_repeat('a', 64);
        $document->status = KycDocument::PENDING;
        $document->uploaded_by = $merchant->id;
        $document->save();

        $body = $this->screen();

        /* TWO ITEMS, NOT ONE: the platform has a separate door for a document
           (`kyc.documents.decide`) and a record can wait on one document while the rest are done. */
        $this->assertStringContainsString('A commercial_register document to check', $body);
        $this->assertStringContainsString('Verification of this merchant', $body);
        $this->assertSame(1, OperatorDecisionQueue::counts()[OperatorDecisionQueue::KYC_DOCUMENT]);
        $this->assertSame(1, OperatorDecisionQueue::counts()[OperatorDecisionQueue::KYC_RECORD]);
    }

    #[Test]
    public function test_a_plan_request_is_listed_against_the_merchants_whole_account(): void
    {
        [$merchant] = $this->makeTenant();

        $plan = Plan::create([
            'name' => 'Growth ' . $this->uniqueFixtureRef(),
            'price' => 49,
            'duration' => 'Month',
            'max_stores' => 2,
            'max_products' => 10,
            'max_users' => '3',
            'storage_limit' => 500,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
            'modules' => 'Pos',
        ]);

        PlanRequest::create([
            'user_id' => $merchant->id,
            'plan_id' => $plan->id,
            'duration' => 'Month',
        ]);

        $body = $this->screen();

        $this->assertStringContainsString('billed Month', $body);
        /* A PLAN COVERS EVERY STORE THE MERCHANT OWNS, so "on behalf of" is the account and not a
           store — the same fact the merchant's own subscription screen states. */
        /* BLADE ESCAPES THE APOSTROPHE (`&#039;`), so the assertion is keyed on a fragment that
           has none rather than on the key as written in the view — measured here, red first. */
        $this->assertStringContainsString('whole account', $body);
        $this->assertStringContainsString('no payment on acceptance', $body);
    }

    #[Test]
    public function test_a_pending_module_review_is_listed_with_the_absence_of_a_standard_stated(): void
    {
        ModuleReviewRecord::create([
            'subject_type' => ModuleReviewRecord::TYPE_MODULE,
            'subject' => 'AcmeShipping',
            'provenance' => ModuleReviewRecord::PROVENANCE_UPLOADED,
            'review_state' => ModuleReviewRecord::STATE_PENDING,
            'declared_version' => '1.2',
            'uploaded_by' => $this->operator->id,
        ]);

        $body = $this->screen();

        $this->assertStringContainsString('Review of AcmeShipping', $body);
        /* `J34` IS STILL OPEN: there is no approved review standard, and the queue says so rather
           than implying the platform checked something. */
        $this->assertStringContainsString('No approved review standard exists yet', $body);
    }

    #[Test]
    public function test_the_list_is_oldest_first_across_sources(): void
    {
        /* THE ORDER IS THE WHOLE POINT OF ONE LIST. Six populations each sorted inside themselves
           is six queues on one page; what an operator needs is "what has been waiting longest",
           which only a merged sort over `requested_at` can answer. Two sources, deliberately
           inserted youngest-first so an unsorted merge reads the wrong way round. */
        [$merchant, $store] = $this->makeTenant();

        $recent = $this->pendingKycRecord($store, $merchant);
        $recent->submitted_at = now()->subDay();
        $recent->created_at = now()->subDay();
        $recent->save();

        ModuleReviewRecord::create([
            'subject_type' => ModuleReviewRecord::TYPE_MODULE,
            'subject' => 'OldReview',
            'provenance' => ModuleReviewRecord::PROVENANCE_UPLOADED,
            'review_state' => ModuleReviewRecord::STATE_PENDING,
            'declared_version' => '1.0',
            'uploaded_by' => $this->operator->id,
        ])->forceFill(['created_at' => now()->subDays(30)])->save();

        $items = OperatorDecisionQueue::items();

        $this->assertCount(2, $items);
        $this->assertSame(OperatorDecisionQueue::MODULE_REVIEW, $items[0]['source'],
            'the thirty-day-old item is not first, so the merged list is not oldest-first');
        $this->assertSame(OperatorDecisionQueue::KYC_RECORD, $items[1]['source']);

        /* AND THE SCREEN PRINTS THEM IN THAT ORDER, not merely the producer. */
        $body = $this->screen();
        $this->assertLessThan(
            strpos($body, 'Verification of this merchant'),
            strpos($body, 'Review of OldReview'),
            'the table re-ordered what the producer sorted'
        );
    }

    // ------------------------------------------------------------------------- the EXCLUSIONS

    #[Test]
    public function test_the_two_excluded_populations_stay_out(): void
    {
        [$merchant, $store] = $this->makeTenant();

        /* (1) A PENDING PLAN PAYMENT. `J35`'s own measurement: this vocabulary classifies
           `pending` as "awaiting the payer OR the operator". */
        DB::table('plan_orders')->insert([
            'order_id' => 'EXCLUDED-' . $this->uniqueFixtureRef(),
            'plan_name' => 'Growth',
            'plan_id' => 1,
            'price' => 49,
            'price_currency' => 'USD',
            'txn_id' => 'TXN-' . $this->uniqueFixtureRef(),
            'payment_type' => 'Bank Transfer',
            'payment_status' => 'pending',
            'user_id' => $merchant->id,
            'store_id' => $store->id,
            'created_at' => now()->subDays(9),
            'updated_at' => now()->subDays(9),
        ]);

        /* (2) A WITHDRAWAL AWAITING REVIEW — a merchant-side finance decision. */
        $walletId = DB::table('store_wallets')->insertGetId([
            'store_id' => $store->id,
            'currency_code' => 'USD',
            'available_balance' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('store_withdrawals')->insert([
            'store_id' => $store->id,
            'wallet_id' => $walletId,
            'amount' => 25,
            'status' => 'pending',
            'payment_method' => 'bank',
            'requested_by' => $merchant->id,
            'requested_at' => now()->subDays(8),
            'created_at' => now()->subDays(8),
            'updated_at' => now()->subDays(8),
        ]);

        /* A REAL ITEM, so the negative cannot pass because the queue is simply empty. */
        $this->pendingKycRecord($store, $merchant);

        $items = OperatorDecisionQueue::items();

        $this->assertCount(1, $items);
        $this->assertSame(OperatorDecisionQueue::KYC_RECORD, $items[0]['source']);

        $body = $this->screen();

        $this->assertStringContainsString('Verification of this merchant', $body);
        $this->assertStringNotContainsString('EXCLUDED-', $body);
        /* AND THE SCREEN SAYS WHAT IT LEAVES OUT, because an operator who believes the list is
           everything stops looking at the populations it excludes. */
        $this->assertStringContainsString('What this list does not include', $body);
        $this->assertStringContainsString('waiting for the payer rather than for you', $body);
        $this->assertStringContainsString('own store by someone holding', $body);
    }

    // ------------------------------------------------------------------ read-and-route, asserted

    #[Test]
    public function test_the_queue_declares_no_state_changing_route_of_its_own(): void
    {
        $offenders = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->uri(), 'platform/decisions')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (! in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
                    $offenders[] = strtoupper($method) . ' ' . $route->uri();
                }
            }
        }

        $this->assertSame([], $offenders,
            "THE DECISION QUEUE HAS ACQUIRED A WRITER, which is the one thing `J35`'s ruling "
            . "forbids: the queue routes to the screen that already owns each decision, so that the "
            . "existing door's gate, validation and recorded actor/timestamp/reason are the ones "
            . "that run. A decide door here duplicates that validation and can drift from it.\n"
            . implode("\n", $offenders));

        /* ANTI-VACUITY: the scan has to be finding this screen at all. */
        $this->assertTrue(
            collect(Route::getRoutes())->contains(fn ($r) => (string) $r->uri() === 'platform/decisions'),
            'the route this case is about is not registered, so its negative proves nothing'
        );
    }

    #[Test]
    public function test_every_item_routes_to_a_registered_existing_surface(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->pendingOperatorAction($store->id);
        $this->pendingKycRecord($store, $merchant);

        $items = OperatorDecisionQueue::items();
        $this->assertNotEmpty($items);

        foreach ($items as $item) {
            $this->assertTrue(
                Route::has($item['surface_route']),
                $item['source'] . ' routes to `' . $item['surface_route'] . '`, which is not a registered route'
            );
        }
    }

    // --------------------------------------------------------------------------- authorization

    #[Test]
    public function test_the_handler_itself_refuses_a_merchant(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs(User::find($merchant->id));

        /* CALLED DIRECTLY. Behind `PlatformOperatorOnly` the route answers 403 whether or not the
           handler checks anything, which is `GAP-307` exactly. */
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        (new OperatorDecisionQueueController())->index(request());
    }

    #[Test]
    public function test_the_handler_itself_refuses_a_customer_typed_super_admin(): void
    {
        $customer = Customer::create([
            'name' => 'Shopper ' . $this->uniqueFixtureRef(),
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-' . $this->uniqueFixtureRef()),
            'type' => 'super admin',
            'store_id' => Store::query()->first()->id,
        ]);

        /* `'type'` IS IN `Customer::$fillable`, so a shopper can carry the operator's string —
           which is why the handler's `instanceof User` comes before the type comparison. */
        $this->actingAs($customer);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        (new OperatorDecisionQueueController())->index(request());
    }

    #[Test]
    public function test_a_merchant_is_refused_over_http_too(): void
    {
        [$merchant] = $this->makeTenant();

        $this->actingAs(User::find($merchant->id))
            ->get('platform/decisions')
            ->assertForbidden();
    }

    // ------------------------------------------------------------------- the dashboard and words

    #[Test]
    public function test_the_dashboard_carries_the_queue_when_something_is_waiting(): void
    {
        $this->satisfyUpdaterGate();
        $this->pendingOperatorAction();

        (new User)->flushCache();
        Cache::forget('admin_details');

        $response = $this->actingAs(User::find($this->operator->id))->get('/dashboard');
        $response->assertOk();
        $body = (string) $response->getContent();

        /* `J35`'s own words: "every one of the six dashboard cards is a count or a name linking to
           a list; nothing says what needs the operator's decision today." This is that sentence. */
        $this->assertStringContainsString('waiting for your decision', $body);
        $this->assertStringContainsString('Dangerous operator action', $body);
        $this->assertStringContainsString('platform/decisions', $body);
    }

    #[Test]
    public function test_the_dashboard_carries_nothing_when_the_queue_is_empty(): void
    {
        $this->satisfyUpdaterGate();

        (new User)->flushCache();
        Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($this->operator->id))->get('/dashboard')->getContent();

        /* A PERMANENT "0 ITEMS NEED ATTENTION" PANEL teaches the operator to stop looking at that
           part of the screen — `x-ss.attention`'s own docblock makes that the caller's job. */
        $this->assertStringNotContainsString('waiting for your decision', $body);
    }

    #[Test]
    public function test_every_declared_source_has_words_and_consequences_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);

            foreach (OperatorDecisionQueue::SOURCES as $source) {
                $label = OperatorDecisionQueue::sourceLabel($source);

                $this->assertNotSame($source, $label, "source `{$source}` has no label in {$locale}");

                $outcomes = OperatorDecisionQueue::outcomes($source);

                $this->assertGreaterThanOrEqual(2, count($outcomes),
                    "source `{$source}` states fewer than two outcomes, so it does not say what deciding does");

                foreach ($outcomes as $outcome) {
                    $this->assertNotSame('', trim($outcome['outcome']));
                    $this->assertNotSame('', trim($outcome['consequence']));

                    if ($locale === 'ar') {
                        /* THE ARABIC MUST REALLY BE ARABIC. `__()` returns its key, so an
                           undeclared sentence renders in English on the Arabic page and a
                           non-empty assertion passes. */
                        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $outcome['consequence'],
                            "source `{$source}`'s consequence is not translated into Arabic");
                    }
                }
            }
        }

        app()->setLocale('en');
    }

    #[Test]
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->pendingKycRecord($store, $merchant);

        $body = $this->screen('ar');

        $this->assertStringContainsString('القرارات التي تنتظرك', $body);
        $this->assertStringContainsString('توثيق التاجر', $body);
        $this->assertStringNotContainsString('What is being asked', $body);
    }
}
