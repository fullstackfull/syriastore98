<?php

namespace Tests\Feature\Kyc;

use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycDocumentStore;
use App\Services\Kyc\KycRefusal;
use App\Services\Kyc\KycReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `KYC-003` — ONE STORE, THREE AUTHORITIES, THREE ANSWERS THAT STAY APART.
 * =================================================================================================
 *
 *   `KYC-003`  فصل توثيق Store Syria عن توثيق مزودي الدفع والتراخيص الحكومية.
 *              Separate Store Syria's verification from payment-provider and government-licence
 *              verification.
 *
 * THIS IS THE EVIDENCE `KYC-003`'s TRACEABILITY ROW NAMED AS ITS OWN NEXT ACTION, in its words:
 * *"Once `J31` names a document kind, drive one verification per authority on the same store and
 * assert the three answers stay apart."* It was unbuildable until 2026-11-30, because with
 * `config('kyc.document_kinds')` empty for every cell no document could be stored at all and there
 * was no second answer to keep apart from the first.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `J31`'s ANSWER MAKES THE EVIDENCE STRONGER THAN THE ROW IMAGINED, AND NOT WEAKER
 * -------------------------------------------------------------------------------------------------
 *
 * The row imagined the symmetric case: three authorities each collecting documents, each approved
 * independently. The owner's answer — **"Store Syria cells only, for now."** — gives the
 * ASYMMETRIC case instead, and that is a stronger test of the same separation:
 *
 *   `store_syria`        collects four or five kinds, and a document can be stored and approved.
 *   `payment_provider`   collects NOTHING, so every upload is refused with `no_kinds`.
 *   `government_licence` collects NOTHING, likewise.
 *
 * So the question "does one authority's answer leak into another's" is asked across a REAL
 * difference rather than across three identically-configured cells. A single `is_verified` flag —
 * the easy implementation `KYC-003` forbids — would make the approved Store Syria verification
 * read as a payment-provider verification, which is precisely the conflation the sentence names,
 * and here it would read as one for an authority that has not even been configured to collect a
 * document. Nothing could be further from separated.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS ASSERTED, AND WHY EACH ASSERTION IS NOT THE OTHERS
 * -------------------------------------------------------------------------------------------------
 *
 *  1. THE RECORDS ARE THREE ROWS, read from the TABLE. Approving one leaves the other two in the
 *     state they were in. (`KycAuthoritySeparationTest` asserts the six ordered pairs of this on
 *     synthetic records; here it is driven end to end through the real doors on one store.)
 *  2. THE DOCUMENT IS FILED UNDER ONE AUTHORITY AND CANNOT BE COUNTED FOR ANOTHER. A stored,
 *     approved `store_syria` document is invisible to a `payment_provider` read, and the model's
 *     `saving` guard REFUSES to move it.
 *  3. THE EMPTY CELLS REFUSE, WITH A NAMED REASON. The refusal is keyed on `KycRefusal::$reason`
 *     being `no_kinds` and not on "an exception was thrown": `refusalFor()` has a second refusal
 *     (`unknown_kind`) and a third (`file`), and a test that accepted any of them would pass if the
 *     owner's list were deleted — which is the opposite fact.
 *  4. A POSITIVE CONTROL FOR EVERY REFUSAL. The same file, the same kind, the same store, the
 *     `store_syria` profile — accepted. Without it, assertion 3 would also pass against a
 *     mechanism that refuses everything, including the owner's own list.
 *  5. `isCurrent()` ANSWERS PER AUTHORITY. There is no call anywhere that answers "is this store
 *     verified" without naming one, and the three answers are read separately here.
 *
 * ROWS ARE READ WITH `DB::table()` AND `withoutGlobalScopes()`. Neither KYC model is `Cachable`
 * and neither is in `scoped_models`, so this is belt rather than braces — but CLAUDE.md records
 * three measured false readings where an Eloquent read served the pre-write row, and "approved" /
 * "not approved" is exactly the assertion that photographs a cache instead of a table.
 */
class KycAuthorityAnswersStayApartTest extends SecurityTestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    /**
     * THE CENTRAL TEST. One store, one subject type, three authorities, driven through the doors.
     */
    public function test_approving_store_syria_leaves_the_other_two_authorities_unanswered(): void
    {
        Storage::fake('kyc');

        $operator = $this->kycOperator();
        [$merchant, $store] = $this->kycMerchantWithStore();

        /** @var array<string, KycVerification> $records */
        $records = [];

        foreach (KycAuthority::ALL as $authority) {
            $records[$authority] = KycReview::recordFor(
                (int) $store->id,
                $authority,
                KycVerification::COMPANY,
                $merchant
            );
        }

        $this->assertCount(3, $records, 'one store, three independent records');

        /*
         * STORE SYRIA: every kind the owner named, stored and approved. All five, because
         * `KycReview::decideVerification()` refuses to approve a record with any configured kind
         * outstanding — so approving the RECORD is itself evidence that the owner's list is the
         * list the mechanism enforces.
         */
        $kinds = KycAuthority::documentKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA);

        $this->assertNotSame([], $kinds, 'the premise: J31 filled the company store_syria cell');

        foreach ($kinds as $kind) {
            $document = KycDocumentStore::store(
                $records[KycAuthority::STORE_SYRIA],
                $this->kycPngUpload($kind . '.png'),
                $kind,
                $merchant
            );

            KycReview::decideDocument($document, $operator, KycReview::APPROVE);
        }

        KycReview::submit($records[KycAuthority::STORE_SYRIA]->fresh(), $merchant);
        KycReview::decideVerification(
            $records[KycAuthority::STORE_SYRIA]->fresh(),
            $operator,
            KycReview::APPROVE
        );

        // ---- assertion 1: three rows, and only one of them moved. Read from the table. ----
        $statuses = DB::table('kyc_verifications')
            ->where('store_id', (int) $store->id)
            ->pluck('status', 'authority')
            ->all();

        $this->assertSame(
            KycVerification::APPROVED,
            $statuses[KycAuthority::STORE_SYRIA],
            'the authority that was actually reviewed must read approved'
        );

        $this->assertSame(
            KycVerification::UNSUBMITTED,
            $statuses[KycAuthority::PAYMENT_PROVIDER],
            'KYC-003: Store Syria\'s approval is not a payment provider\'s approval'
        );

        $this->assertSame(
            KycVerification::UNSUBMITTED,
            $statuses[KycAuthority::GOVERNMENT_LICENCE],
            'KYC-003: Store Syria\'s approval is not a government licence'
        );

        // ---- assertion 5: isCurrent() answers per authority, never once for the store. ----
        foreach (KycAuthority::ALL as $authority) {
            $row = KycVerification::withoutGlobalScopes()
                ->where('store_id', (int) $store->id)
                ->where('authority', $authority)
                ->first();

            $this->assertSame(
                $authority === KycAuthority::STORE_SYRIA,
                $row->isCurrent(),
                'isCurrent() must answer for ' . $authority . ' alone'
            );
        }

        // ---- assertion 2: the documents are filed under one authority only. ----
        $filed = DB::table('kyc_documents')
            ->where('store_id', (int) $store->id)
            ->pluck('authority')
            ->unique()
            ->values()
            ->all();

        $this->assertSame(
            [KycAuthority::STORE_SYRIA],
            $filed,
            'every stored document belongs to the authority it was filed for'
        );

        foreach ([KycAuthority::PAYMENT_PROVIDER, KycAuthority::GOVERNMENT_LICENCE] as $authority) {
            $this->assertSame(
                0,
                KycDocument::withoutGlobalScopes()
                    ->where('store_id', (int) $store->id)
                    ->where('authority', $authority)
                    ->where('status', KycDocument::APPROVED)
                    ->count(),
                'an approved Store Syria document must be invisible to a ' . $authority . ' read'
            );
        }
    }

    /**
     * THE ASYMMETRY ITSELF: a `store_syria` kind does NOT satisfy `payment_provider`.
     *
     * Two refusals and a positive control, for both subject types. `payment_provider`'s list is
     * empty, so it refuses EVERYTHING — including the very kinds the owner named for Store Syria,
     * which is the strongest available statement that one list cannot stand in for another.
     *
     * A STORE PER SUBJECT TYPE, AND THE POSITIVE CONTROL IS WHAT TAUGHT ME THAT. `KycReview::recordFor()`
     * is idempotent on `(store_id, authority)` — the unique key — so a loop over both subject types
     * on ONE store gets back the record created in the FIRST iteration, carrying the FIRST subject
     * type. The company run then asked for `commercial_registration` against an `individual`
     * profile and was refused `unknown_kind`, which the control caught as a failure. Measured, not
     * reasoned: without the control the test would have reported the company cell as refusing its
     * own kinds, or — with the assertions one line apart — as proving a separation it never drove.
     * A store is a person OR a company, which is what the unique key encodes.
     */
    public function test_a_store_syria_kind_is_refused_for_the_two_empty_authorities(): void
    {
        Storage::fake('kyc');

        foreach (KycVerification::SUBJECT_TYPES as $subjectType) {
            [$merchant, $store] = $this->kycMerchantWithStore();

            $kinds = KycAuthority::documentKinds($subjectType, KycAuthority::STORE_SYRIA);
            $kind = $kinds[0] ?? null;

            $this->assertNotNull($kind, 'the premise: J31 filled the ' . $subjectType . ' store_syria cell');

            foreach ([KycAuthority::PAYMENT_PROVIDER, KycAuthority::GOVERNMENT_LICENCE] as $authority) {
                $profile = KycReview::recordFor((int) $store->id, $authority, $subjectType, $merchant);

                $refusal = KycDocumentStore::refusalFor(
                    $this->kycPngUpload($kind . '.png'),
                    $profile,
                    $kind
                );

                $this->assertInstanceOf(
                    KycRefusal::class,
                    $refusal,
                    $authority . ' collects nothing, so it must refuse ' . $kind
                );

                /*
                 * THE REASON, NOT THE EXCEPTION. `no_kinds` means "this authority collects nothing"
                 * and `unknown_kind` means "it collects something, but not this" — opposite facts
                 * about the owner's decision, and the same class of object.
                 */
                $this->assertSame(
                    'no_kinds',
                    $refusal->reason,
                    'the refusal must be the EMPTY-CELL refusal. `unknown_kind` here would mean the '
                    . 'cell had been filled with something else, which J31 did not authorise.'
                );
            }

            // ---- the positive control: the same kind, the same file, the Store Syria profile. ----
            $ownProfile = KycReview::recordFor(
                (int) $store->id,
                KycAuthority::STORE_SYRIA,
                $subjectType,
                $merchant
            );

            $this->assertNull(
                KycDocumentStore::refusalFor($this->kycPngUpload($kind . '.png'), $ownProfile, $kind),
                'without this control the refusals above would also pass against a mechanism that '
                . 'refuses the owner\'s own list'
            );

            // And it really stores, so "accepted" is not merely "not refused by the predicate".
            $stored = KycDocumentStore::store(
                $ownProfile,
                $this->kycPngUpload($kind . '.png'),
                $kind,
                $merchant
            );

            $this->assertSame(KycAuthority::STORE_SYRIA, (string) $stored->authority);
            $this->assertSame($kind, (string) $stored->document_kind);
        }
    }

    /**
     * A STORED DOCUMENT CANNOT BE MOVED TO ANOTHER AUTHORITY.
     *
     * Assertion 2 above says a `payment_provider` read does not SEE the Store Syria document.
     * This says the row cannot be made to agree with such a read either: `KycDocument`'s `saving`
     * guard refuses a row whose authority disagrees with its verification profile. Without it,
     * "separate" would hold only for as long as nobody wrote an `update()`.
     */
    public function test_an_approved_document_cannot_be_refiled_under_an_empty_authority(): void
    {
        Storage::fake('kyc');

        $operator = $this->kycOperator();
        [$merchant, $store] = $this->kycMerchantWithStore();

        $kind = KycAuthority::documentKinds(KycVerification::INDIVIDUAL, KycAuthority::STORE_SYRIA)[0];

        $profile = KycReview::recordFor(
            (int) $store->id,
            KycAuthority::STORE_SYRIA,
            KycVerification::INDIVIDUAL,
            $merchant
        );

        $document = KycDocumentStore::store($profile, $this->kycPngUpload(), $kind, $merchant);
        KycReview::decideDocument($document, $operator, KycReview::APPROVE);

        $document = KycDocument::withoutGlobalScopes()->findOrFail($document->getKey());
        $document->authority = KycAuthority::PAYMENT_PROVIDER;

        try {
            $document->save();
            $this->fail('a document must not be refilable under an authority its profile does not name');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('same store and authority', $e->getMessage());
        }

        // And the TABLE still says what it said. The refusal is not merely an exception in flight.
        $this->assertSame(
            KycAuthority::STORE_SYRIA,
            DB::table('kyc_documents')->where('id', $document->getKey())->value('authority')
        );
    }

    /**
     * THE READING OF AN EMPTY CELL THAT IS EASY TO GET WRONG, PINNED AS A MEASUREMENT.
     *
     * `KycReview::missingKinds()` returns `[]` when the authority collects nothing, so a
     * `payment_provider` record CAN be approved by the operator with no documents on it. That is
     * not a hole in the empty-cell decision and it is not a licence either — it is what
     * `KycAuthority::PAYMENT_PROVIDER`'s own docblock describes: *"a payment provider's KYC, which
     * Store Syria records and does not perform."* The platform is recording somebody else's
     * verification, and `J31` says it collects no paper for it.
     *
     * IT IS PINNED HERE RATHER THAN LEFT TO BE DISCOVERED because the two readings are one line
     * apart in the same method and a future author "tightening" it would break the recording path,
     * while one loosening the opposite way would let a Store Syria record be approved with no
     * documents at all. The second half of this test is that opposite direction, and it must stay
     * refused.
     */
    public function test_an_empty_authority_records_without_documents_while_store_syria_cannot(): void
    {
        Storage::fake('kyc');

        $operator = $this->kycOperator();
        [$merchant, $store] = $this->kycMerchantWithStore();

        $payment = KycReview::recordFor(
            (int) $store->id,
            KycAuthority::PAYMENT_PROVIDER,
            KycVerification::COMPANY,
            $merchant
        );

        $this->assertSame([], KycReview::missingKinds($payment), 'an empty cell requires no paper');

        KycReview::decideVerification($payment, $operator, KycReview::APPROVE);

        $this->assertSame(
            KycVerification::APPROVED,
            DB::table('kyc_verifications')->where('id', $payment->getKey())->value('status'),
            'Store Syria RECORDS a payment provider\'s own KYC and collects no document for it'
        );

        // ---- the opposite direction: Store Syria cannot be approved on nothing. ----
        $own = KycReview::recordFor(
            (int) $store->id,
            KycAuthority::STORE_SYRIA,
            KycVerification::COMPANY,
            $merchant
        );

        $this->assertNotSame([], KycReview::missingKinds($own));

        try {
            KycReview::decideVerification($own, $operator, KycReview::APPROVE);
            $this->fail('a Store Syria record must not be approvable with its documents outstanding');
        } catch (KycRefusal $refusal) {
            $this->assertSame('missing_documents', $refusal->reason);
        }

        $this->assertSame(
            KycVerification::UNSUBMITTED,
            DB::table('kyc_verifications')->where('id', $own->getKey())->value('status'),
            'and the approved payment-provider record next to it changed nothing here'
        );
    }
}
