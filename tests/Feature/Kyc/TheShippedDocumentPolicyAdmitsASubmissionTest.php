<?php

namespace Tests\Feature\Kyc;

use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Models\Store;
use App\Models\User;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `KYC-001` / `KYC-002` / `J31` — THE JOURNEY ON THE **SHIPPED** DOCUMENT POLICY, NOT ON A FIXTURE.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS, AND IT IS NOT A SECOND COPY OF `KycDoorsTest`. That file drives every door
 * of this feature and is thorough about each one — and its `setUp()` opens with
 *
 *     $this->configureKycKinds(COMPANY, STORE_SYRIA, ['commercial_register']);
 *
 * so **every HTTP case in the suite runs against a one-element fixture policy and none of them has
 * ever touched `config/kyc.php`'s own list.** `MakesKycFixtures::configureKycKinds()` is used the
 * same way by the unit suites. The consequence is exact: the whole KYC suite would pass
 * byte-identically if the shipped cells were empty, misspelled, or named kinds
 * `KycDocumentStore::refusalFor()` refuses — and the fixture's own `commercial_register` is in fact
 * **not** one of the nine kinds the owner's answer names (`commercial_registration` is), which is
 * how close the two spellings sit.
 *
 * `J31` was answered on 2026-11-30 — *"Store Syria cells only, for now"* — and naming a document
 * kind is what switches this feature on. So from that date the shipped list is a product surface a
 * merchant meets, and nothing drove it. This file does, with **no configuration override of any
 * kind**, which its first case asserts about its own source: a single `config([...])` here would
 * quietly turn it back into a test of a fixture.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND IT MEASURES ONE CONTRADICTION RATHER THAN RESOLVING IT
 * -------------------------------------------------------------------------------------------------
 *
 * `config/kyc.php` said, until 2026-12-13:
 *
 *     THE LIST IS AN ALLOWLIST OF WHAT MAY BE COLLECTED, NOT A CHECKLIST OF WHAT IS REQUIRED. […]
 *     the mechanism has no required/optional axis — "every merchant must supply X" is not
 *     expressible here […] So a kind below is PERMITTED, not thereby mandatory.
 *
 * `KycReview::decideVerification()` calls `missingKinds()` before an approval and refuses while any
 * configured kind lacks a current approved document, so **every kind in the cell is mandatory for an
 * approval**. Both sentences cannot be true, and the practical edge is sharp: the `individual` cell
 * is `national_id, passport, selfie_with_id, proof_of_address`, and the same config file explains
 * the order as *"`national_id` before `passport` because the passport is the alternative for a
 * non-national"* — an either/or. Under `missingKinds()` it is an **and**, so a national without a
 * passport can never be approved for Store Syria verification.
 *
 * THIS FILE PINS THE BEHAVIOUR AND DOES NOT CHANGE IT. Which documents are mandatory, and whether
 * two of them are alternatives, is `J31`'s own question — the one the owner answered with a list —
 * and inventing an either/or set here would be inventing policy, while reading the list as merely
 * permitted would let a record be approved with no documents at all, which is strictly worse. The
 * stale half of the contradiction is the CONFIG COMMENT, which is corrected in the same change; the
 * question goes to the owner as a `J31` follow-up. If the owner rules the other way, the last case
 * here changes with the code — its message says so.
 */
class TheShippedDocumentPolicyAdmitsASubmissionTest extends SecurityTestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    private const SELF = 'tests/Feature/Kyc/TheShippedDocumentPolicyAdmitsASubmissionTest.php';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('kyc');
    }

    /**
     * A verified, active tenant root with a store, so the dashboard group's `verified` middleware
     * admits them. `MakesKycFixtures::kycMerchantWithStore()` builds rows with no
     * `email_verified_at`, which is right for a unit suite and wrong for an HTTP one.
     *
     * @return array{0: User, 1: Store}
     */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'Shipped Policy Merchant ' . bin2hex(random_bytes(4)),
            'email' => 'shipped-policy-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'Shipped Policy Store ' . bin2hex(random_bytes(3)),
            'email' => 'shipped-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'shipped-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function operator(): User
    {
        return $this->makePlatformAdmin([
            'name' => 'Shipped Policy Operator ' . bin2hex(random_bytes(4)),
            'email' => 'shipped-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    /** The real list, read from the application's own configuration and never from a fixture. */
    private function shippedKinds(string $subjectType): array
    {
        return KycAuthority::documentKinds($subjectType, KycAuthority::STORE_SYRIA);
    }

    private function upload(User $merchant, string $subjectType, string $kind): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($merchant)->post('/verification/documents', [
            'authority' => KycAuthority::STORE_SYRIA,
            'subject_type' => $subjectType,
            'document_kind' => $kind,
            'document' => $this->kycPngUpload($kind . '.png'),
        ]);
    }

    public static function subjectTypes(): array
    {
        return [
            'individual' => [KycVerification::INDIVIDUAL],
            'company' => [KycVerification::COMPANY],
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // the premise that makes every case below a statement about the shipped policy
    // ---------------------------------------------------------------------------------------------

    /**
     * THIS FILE NEVER OVERRIDES THE POLICY IT MEASURES.
     *
     * One `config(['kyc.document_kinds...' => ...])` or one `configureKycKinds()` call anywhere here
     * turns the whole file back into a test of a fixture, which is the exact state of every other
     * KYC HTTP case. Comments are stripped first, because the docblock above names both spellings.
     */
    public function test_premise_this_file_never_overrides_the_shipped_document_kinds(): void
    {
        $source = (string) file_get_contents(base_path(self::SELF));

        $stripped = (string) preg_replace('#/\*.*?\*/#s', '', $source);
        $stripped = (string) preg_replace('#//[^\n]*#', '', $stripped);

        /*
         * THE NEEDLES ARE ASSEMBLED FROM PARTS, AND THIS IS NOT A STYLE CHOICE — THE FIRST DRAFT OF
         * THIS CASE FAILED AGAINST A CLEAN FILE.
         *
         * Stripping comments is not enough when the census runs over its OWN source: a needle
         * written as a literal is still a literal in the scanned text, so `['configureKycKinds(']`
         * matched itself and the case reported an override that does not exist. CLAUDE.md records
         * eight occasions on which a census was satisfied or broken by prose about the thing it
         * measures; this is the same hazard one step in, where the prose is the census's own
         * argument list. Concatenation keeps the needle out of the haystack.
         */
        $needles = [
            'configureKycKinds' . '(',
            'config(' . "['kyc",
            'config(' . '["kyc',
        ];

        foreach ($needles as $spelling) {
            $this->assertStringNotContainsString(
                $spelling,
                $stripped,
                self::SELF . ' overrides the document policy with ' . $spelling . ', so it no longer '
                . 'measures what a merchant actually meets. That is what every other KYC HTTP case '
                . 'does, and it is the reason this file exists.'
            );
        }

        foreach ([KycVerification::INDIVIDUAL, KycVerification::COMPANY] as $subjectType) {
            $this->assertNotEmpty(
                $this->shippedKinds($subjectType),
                "PREMISE FAILED: the shipped {$subjectType}/store_syria cell is empty, so every case "
                . 'below would pass vacuously. That is the state J31 released on 2026-11-30; if the '
                . 'cell has been emptied again, this feature is inert for that subject type and the '
                . 'merchant entry point in the header should be reconsidered with it.'
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // a merchant can really upload what the policy names
    // ---------------------------------------------------------------------------------------------

    /**
     * EVERY KIND THE SHIPPED POLICY NAMES IS ACCEPTED BY THE DOOR THAT READS IT.
     *
     * This is the case a misspelled cell fails and no fixture-driven case can: `KycDocumentStore`
     * validates the submitted kind against the same cell the merchant's form offers, so a kind the
     * owner named and the store refuses would show up here as a stored-document count short of the
     * list, with the merchant meeting a refusal on a document the screen asked them for.
     */
    #[DataProvider('subjectTypes')]
    public function test_a_merchant_can_upload_every_kind_the_shipped_policy_names(string $subjectType): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $kinds = $this->shippedKinds($subjectType);

        foreach ($kinds as $kind) {
            $response = $this->upload($merchant, $subjectType, $kind);

            $response->assertRedirect(route('kyc.index'));
            $response->assertSessionHas('success');
            $response->assertSessionMissing('error');
        }

        $stored = DB::table('kyc_documents')
            ->where('store_id', $store->id)
            ->pluck('document_kind')
            ->sort()
            ->values()
            ->all();

        $expected = collect($kinds)->sort()->values()->all();

        $this->assertSame(
            $expected,
            $stored,
            'A kind the shipped policy names was not stored. The form offers the configured list and '
            . 'KycDocumentStore validates against the same list, so the two can only disagree if a '
            . 'cell names something the store refuses — which is invisible to every other test in '
            . 'this feature, all of which replace the policy with a fixture.'
        );

        $this->assertCount(
            count($kinds),
            $this->kycStoredFiles(),
            'Every accepted document must reach the private disk exactly once.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // and the record really travels from upload to an operator decision
    // ---------------------------------------------------------------------------------------------

    /**
     * THE WHOLE JOURNEY, ON THE SHIPPED POLICY: upload each kind, submit, the operator approves each
     * document and then the record, and the result is a verification the GATE reads as current.
     *
     * `isCurrent()` is asserted rather than the stored status, because that is the question every
     * caller of this feature actually asks — `KycWithdrawalRestriction`, the operator's roster and
     * the renewal sweep all read it, and `config/kyc.php` records that an approval with a blank
     * expiry used to read as PERMANENT.
     */
    public function test_the_shipped_policy_carries_a_record_from_upload_to_an_operator_approval(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->operator();

        $subjectType = KycVerification::COMPANY;
        $kinds = $this->shippedKinds($subjectType);

        foreach ($kinds as $kind) {
            $this->upload($merchant, $subjectType, $kind)->assertSessionMissing('error');
        }

        $record = KycVerification::query()
            ->where('store_id', $store->id)
            ->where('authority', KycAuthority::STORE_SYRIA)
            ->firstOrFail();

        $this->actingAs($merchant)
            ->post('/verification/' . $record->getKey() . '/submit')
            ->assertSessionMissing('error');

        $this->assertSame(
            KycVerification::SUBMITTED,
            (string) $record->fresh()->status,
            'The merchant half of the journey ends with the record waiting for a reviewer.'
        );

        $documents = KycDocument::query()
            ->where('store_id', $store->id)
            ->where('kyc_verification_id', $record->getKey())
            ->get();

        $this->assertCount(count($kinds), $documents, 'PREMISE: every upload is on the record.');

        foreach ($documents as $document) {
            $this->actingAs($operator)
                ->post('/platform/verification/documents/' . $document->getKey() . '/decide', [
                    'decision' => KycReview::APPROVE,
                ])
                ->assertSessionMissing('error');
        }

        $this->assertSame(
            [],
            KycReview::missingKinds($record->fresh()),
            'PREMISE: with every configured kind approved, nothing is outstanding.'
        );

        $this->actingAs($operator)
            ->post('/platform/verification/' . $record->getKey() . '/decide', [
                'decision' => KycReview::APPROVE,
            ])
            ->assertSessionMissing('error');

        $decided = $record->fresh();

        $this->assertSame(KycVerification::APPROVED, (string) $decided->status);
        $this->assertTrue(
            $decided->isCurrent(),
            'An approved record must read as current to the gate, which is the question every caller '
            . 'of this feature asks. A blank expiry used to make that permanent; J31 answered the '
            . 'validity period for this authority, so the approval must carry one.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the contradiction, pinned rather than resolved
    // ---------------------------------------------------------------------------------------------

    /**
     * AN APPROVAL REQUIRES **EVERY** KIND IN THE CELL, WHICH THE CONFIG'S OWN PROSE DENIED.
     *
     * Measured, not argued: a merchant who supplies the first kind the `individual` cell names and
     * submits cannot be approved, and the outstanding list contains `passport` — which the same
     * config file describes as *"the alternative for a non-national"*. So the shipped policy makes
     * a national id AND a passport both mandatory for a person.
     *
     * **THIS CASE PINS THE CURRENT BEHAVIOUR AND TAKES NO VIEW ON WHETHER IT IS RIGHT.** Which
     * documents are mandatory, and whether two of them are alternatives, is `J31`'s own question.
     * If the owner rules that the list is an allowlist, or that the passport is an alternative, then
     * `KycReview::missingKinds()` changes and this case must change with it — do not relax the
     * assertion to make a code change pass, because the two express the same policy and a test that
     * agrees with any behaviour measures none.
     */
    public function test_an_approval_requires_every_kind_the_individual_cell_names(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->operator();

        $kinds = $this->shippedKinds(KycVerification::INDIVIDUAL);

        $this->assertGreaterThan(
            1,
            count($kinds),
            'PREMISE FAILED: the individual cell names fewer than two kinds, so "every kind is '
            . 'mandatory" and "one kind is enough" are the same statement here and this case '
            . 'measures nothing.'
        );

        $first = $kinds[0];

        $this->upload($merchant, KycVerification::INDIVIDUAL, $first)->assertSessionMissing('error');

        $record = KycVerification::query()
            ->where('store_id', $store->id)
            ->where('authority', KycAuthority::STORE_SYRIA)
            ->firstOrFail();

        $this->actingAs($merchant)
            ->post('/verification/' . $record->getKey() . '/submit')
            ->assertSessionMissing('error');

        $document = KycDocument::query()
            ->where('kyc_verification_id', $record->getKey())
            ->firstOrFail();

        $this->actingAs($operator)
            ->post('/platform/verification/documents/' . $document->getKey() . '/decide', [
                'decision' => KycReview::APPROVE,
            ])
            ->assertSessionMissing('error');

        $outstanding = KycReview::missingKinds($record->fresh());

        $this->assertSame(
            array_values(array_slice($kinds, 1)),
            $outstanding,
            'Every configured kind but the supplied one is outstanding, which is what makes the '
            . 'cell a checklist rather than the allowlist config/kyc.php described until 2026-12-13.'
        );

        $this->actingAs($operator)
            ->post('/platform/verification/' . $record->getKey() . '/decide', [
                'decision' => KycReview::APPROVE,
            ])
            ->assertSessionHas('error');

        $this->assertSame(
            KycVerification::SUBMITTED,
            (string) $record->fresh()->status,
            'The refusal must leave the record where it was, not half-decided.'
        );
    }
}
