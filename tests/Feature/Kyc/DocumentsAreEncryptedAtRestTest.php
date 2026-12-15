<?php

namespace Tests\Feature\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAccessLog;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycDocumentCipher;
use App\Services\Kyc\KycDocumentStore;
use App\Services\Kyc\KycRefusal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `J32`'s REMAINING LIMB — THE BYTES ON THE DISK ARE NOT THE DOCUMENT.
 * =================================================================================================
 *
 * `J32` is DECIDED, its deny rules are armed, and its own closing sentence named what was left:
 *
 * > *"Related and separate: encryption at rest under a key **separate from the published
 * > `APP_KEY`** — `APP_KEY` is in git history and unrotated, so it is an encoding, not a control."*
 *
 * WHY THE SEPARATE KEY IS THE WHOLE REQUIREMENT, AND WHY A TEST HAS TO ASSERT THE REFUSAL. Writing
 * `Crypt::encrypt()` would have compiled, passed a round-trip test, and protected nothing from
 * anybody holding this repository's history — and it would have earned every screen the sentence
 * *"encrypted at rest"*, which is worse than no sentence because it stops people looking.
 * `test_a_key_equal_to_the_application_key_is_refused_rather_than_accepted` is that case, and it is
 * the one this file exists for.
 *
 * WHAT THIS BUYS, stated so nobody over-reads it. It defeats a reader who obtains the FILES — a
 * stolen backup, a mounted volume, incident #120's shape, or a direct fetch past a document root
 * that serves `storage/app` (P1-SEC-40 measured `GET /storage/logs/laravel.log` answering 200 with
 * 3,421,645 bytes). It does not defeat code running with the key in its environment, and it is not
 * an access control.
 *
 * THE PREMISE CASE IS LOAD-BEARING. Every "the plaintext is not on the disk" assertion below is
 * worthless unless the plaintext WOULD be on the disk otherwise, so the first case drives the
 * unkeyed posture and finds the upload's own bytes in the file. Without it a bug that wrote an
 * empty file would read as perfect encryption.
 *
 * AND THE FAILURE DIRECTIONS ARE DRIVEN, not described: a sealed file with no key, with the WRONG
 * key, and after a single byte is changed. All three must refuse and none may return bytes — a door
 * that handed back ciphertext would put an unreadable file in front of a reviewer as a document,
 * labelled `image/png` by the download door.
 */
class DocumentsAreEncryptedAtRestTest extends SecurityTestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('kyc');

        /* The unkeyed, not-required posture is the shipped test default; each case sets what it
           needs. Stated here so no case inherits another's key. */
        config(['kyc.encryption.key' => null, 'kyc.encryption.required' => false]);
    }

    private function aKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /** @return array{0: \App\Models\KycDocument, 1: string} the document and the bytes uploaded */
    private function upload(string $authority = KycAuthority::STORE_SYRIA): array
    {
        $this->configureKycKinds(KycVerification::COMPANY, $authority, ['commercial_registration']);

        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, $authority);

        $file = $this->kycPngUpload('register.png');
        $plaintext = (string) file_get_contents((string) $file->getRealPath());

        $document = KycDocumentStore::store($record, $file, 'commercial_registration', $merchant);

        return [$document, $plaintext];
    }

    private function storedBytes(\App\Models\KycDocument $document): string
    {
        return (string) Storage::disk('kyc')->get((string) $document->storage_name);
    }

    #[Test]
    public function test_premise_without_a_key_the_uploads_own_bytes_are_on_the_disk(): void
    {
        $this->assertSame('plaintext', KycDocumentCipher::storageState());

        [$document, $plaintext] = $this->upload();

        /*
         * COMPARED AS HASHES, NOT AS BYTES, AND NOT FOR TIDINESS. PHPUnit prints the values it
         * compared when an assertion fails, so a failing comparison of two PNGs puts raw bytes on
         * stdout — and `tests/Support/bin/mutate.py` decoded that as UTF-8 and died with a Python
         * traceback instead of reporting CAUGHT. Measured by this file's own roster. The harness is
         * fixed too, and these assertions are readable either way: "the file is not the document"
         * is the claim, and a hash states it without printing a passport.
         */
        $this->assertSame(hash('sha256', $plaintext), hash('sha256', $this->storedBytes($document)),
            'premise: unsealed, the file on disk IS the upload — which is what makes every '
            . 'assertion below about the sealed case mean something');
        $this->assertFalse(KycDocumentCipher::isSealed($this->storedBytes($document)));
    }

    #[Test]
    public function test_with_a_separate_key_the_plaintext_is_not_on_the_disk(): void
    {
        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        $this->assertSame('sealed', KycDocumentCipher::storageState());

        [$document, $plaintext] = $this->upload();
        $stored = $this->storedBytes($document);

        $this->assertTrue(KycDocumentCipher::isSealed($stored));
        $this->assertNotSame(hash('sha256', $plaintext), hash('sha256', $stored));

        /* NOT MERELY "DIFFERENT". A file that merely differed could still contain the document —
           the PNG header alone identifies the format and the first bytes of a scan can identify a
           template. Nothing of the plaintext may appear anywhere in the stored bytes. */
        $this->assertFalse(str_contains($stored, $plaintext),
            'the whole document is still present inside the stored file');
        $this->assertFalse(str_contains($stored, substr($plaintext, 0, 16)),
            'the PNG signature is still recognisable in the stored file');
    }

    #[Test]
    public function test_the_document_comes_back_exactly_and_the_columns_describe_the_plaintext(): void
    {
        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        [$document, $plaintext] = $this->upload();

        $read = KycDocumentStore::readForActor($document, $this->kycOperator());

        $this->assertSame(hash('sha256', $plaintext), hash('sha256', $read),
            'a sealed document must come back byte for byte, or the reviewer is looking at '
            . 'something other than what the merchant sent');
        $this->assertSame(strlen($plaintext), strlen($read));

        /*
         * THE HASH AND THE SIZE ARE THE PLAINTEXT'S, DELIBERATELY. `sha256` is an integrity record
         * OF THE DOCUMENT: it has to survive a key rotation and has to be comparable with what a
         * reviewer holds, so a hash of the envelope would be a hash of the wrong thing. And the
         * size the merchant reads is their own file's.
         */
        $this->assertSame(hash('sha256', $plaintext), (string) $document->sha256);
        $this->assertSame(strlen($plaintext), (int) $document->size_bytes);
        $this->assertNotSame(strlen($this->storedBytes($document)), (int) $document->size_bytes,
            'premise for the two above: the envelope really is a different length');
    }

    /**
     * THE CASE THIS FILE EXISTS FOR.
     *
     * `APP_KEY` is in this repository's git history and unrotated. A cipher keyed on it is an
     * encoding, and the requirement is explicit that the key must be SEPARATE — so the right
     * behaviour is a refusal that names the cause, not quiet acceptance.
     */
    #[Test]
    public function test_a_key_equal_to_the_application_key_is_refused_rather_than_accepted(): void
    {
        $appKey = (string) config('app.key');

        $this->assertNotSame('', $appKey, 'premise: there is an application key to collide with');

        config(['kyc.encryption.key' => $appKey, 'kyc.encryption.required' => true]);

        $this->assertSame('same_as_app_key', KycDocumentCipher::reasonSealingIsNotPossible());
        $this->assertFalse(KycDocumentCipher::sealingIsPossible());
        $this->assertSame('closed', KycDocumentCipher::storageState());

        /* AND THE SAME BYTES UNDER A DIFFERENT ENCODING ARE STILL THE SAME KEY. Both forms are
           decoded before they are compared, so `base64:...` and the raw value cannot read as two
           keys and slip past the refusal. */
        $raw = str_starts_with($appKey, 'base64:')
            ? (string) base64_decode(substr($appKey, 7), true)
            : $appKey;

        if (strlen($raw) === 32) {
            config(['kyc.encryption.key' => $raw]);
            $this->assertSame('same_as_app_key', KycDocumentCipher::reasonSealingIsNotPossible(),
                'the application key in its raw form must be refused too');
        }
    }

    #[Test]
    public function test_the_upload_door_refuses_while_encryption_is_required_and_unavailable(): void
    {
        config(['kyc.encryption.key' => null, 'kyc.encryption.required' => true]);

        $this->assertSame('closed', KycDocumentCipher::storageState());

        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_registration']);
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);

        /*
         * THE DOOR'S OWN CLAUSE, ASKED DIRECTLY, AND THIS LINE IS A FIXED SURVIVOR RATHER THAN
         * THOROUGHNESS. `refusalFor()` is the documented decision point; `KycDocumentCipher::seal()`
         * throws for the same cause, and because `seal()` is evaluated as an argument to
         * `Storage::put()` it ALSO keeps the bytes off the disk. So with only the `store()` call
         * below, mutation `E4` deleted the door's clause entirely and the case still passed —
         * measured. Two guards that make each other untestable are not twice as safe, and the fix
         * is not to delete one: the ordering `store()`'s docblock states ("refuse first, so a
         * rejected file never exists on disk even briefly") is worth keeping, so each limb is now
         * asserted where it lives.
         */
        $this->assertSame(
            'encryption_unavailable',
            KycDocumentStore::refusalFor($this->kycPngUpload(), $record, 'commercial_registration')?->reason,
            'the upload door must refuse before the file is looked at, let alone written'
        );

        try {
            KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_registration', $merchant);
            $this->fail('a document was accepted with no key while encryption was required');
        } catch (KycRefusal $refusal) {
            $this->assertSame('encryption_unavailable', $refusal->reason);
        }

        /* NOTHING ON THE DISK, which is the half a status-shaped assertion would miss: a refusal
           that happened AFTER the write would have left a plaintext passport behind it. */
        $this->assertSame([], $this->kycStoredFiles());
        $this->assertSame(0, \App\Models\KycDocument::query()->count());
    }

    /**
     * AND THE SEALER REFUSES ON ITS OWN, for a caller that never asked the door.
     *
     * Its own case rather than a tail on the one above, so neither refusal can be read off the
     * other's green: this is the class staying honest for a future caller, and the door above is
     * what keeps the bytes off the disk today.
     */
    #[Test]
    public function test_the_sealer_refuses_on_its_own_when_sealing_is_required(): void
    {
        config(['kyc.encryption.key' => null, 'kyc.encryption.required' => true]);

        try {
            KycDocumentCipher::seal('some bytes');
            $this->fail('the sealer returned plaintext while sealing was required');
        } catch (KycRefusal $refusal) {
            $this->assertSame('encryption_unavailable', $refusal->reason);
        }

        /* AND IT PASSES THE BYTES THROUGH WHEN SEALING IS NOT REQUIRED, which is what makes the
           refusal above a policy rather than a blanket failure. */
        config(['kyc.encryption.required' => false]);
        $this->assertSame('some bytes', KycDocumentCipher::seal('some bytes'));
    }

    #[Test]
    public function test_a_sealed_document_is_refused_rather_than_handed_over_when_the_key_is_gone(): void
    {
        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        [$document, $plaintext] = $this->upload();

        config(['kyc.encryption.key' => null, 'kyc.encryption.required' => false]);

        $before = DB::table('audit_logs')->where('action', KycAccessLog::REFUSED)->count();

        try {
            KycDocumentStore::readForActor($document, $this->kycOperator());
            $this->fail('a sealed document was read with no key');
        } catch (KycRefusal $refusal) {
            $this->assertSame('encryption_key_unavailable', $refusal->reason);

            /* THE WORDING IS THE POINT, not just the status. "No longer available" would send a
               reviewer to ask the merchant to send their passport again, which would not help. */
            $this->assertStringContainsString('document key', $refusal->getMessage());
        }

        $this->assertSame(
            $before + 1,
            DB::table('audit_logs')->where('action', KycAccessLog::REFUSED)->count(),
            '"nobody could open this" must be distinguishable in the access log from "nobody was allowed to"'
        );

        /* AND THE FILE IS STILL THERE AND STILL SEALED: a failed read must not destroy evidence. */
        $this->assertTrue(KycDocumentCipher::isSealed($this->storedBytes($document)));
        $this->assertFalse(str_contains($this->storedBytes($document), $plaintext));
    }

    #[Test]
    public function test_the_wrong_key_and_a_tampered_file_both_refuse(): void
    {
        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        [$document] = $this->upload();
        $sealed = $this->storedBytes($document);

        /* WRONG KEY. */
        config(['kyc.encryption.key' => $this->aKey()]);

        try {
            KycDocumentStore::readForActor($document, $this->kycOperator());
            $this->fail('a document opened under a different key');
        } catch (KycRefusal $refusal) {
            $this->assertSame('undecryptable', $refusal->reason);
        }

        /* TAMPERED FILE, under the RIGHT key. Laravel's `Encrypter` verifies an HMAC before it
           decrypts, so a modified file refuses instead of returning rubbish — which is why a
           changed byte and a wrong key are the same answer here. */
        $key = $this->aKey();
        config(['kyc.encryption.key' => $key]);

        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_registration']);
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $second = KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_registration', $merchant);

        $good = $this->storedBytes($second);
        $cut = (int) (strlen($good) / 2);
        Storage::disk('kyc')->put(
            (string) $second->storage_name,
            substr($good, 0, $cut) . ($good[$cut] === 'A' ? 'B' : 'A') . substr($good, $cut + 1)
        );

        try {
            KycDocumentStore::readForActor($second, $this->kycOperator());
            $this->fail('a tampered document was opened');
        } catch (KycRefusal $refusal) {
            $this->assertSame('undecryptable', $refusal->reason);
        }

        $this->assertNotSame('', $sealed, 'premise: the first document really was sealed');
    }

    /**
     * NO BACKFILL, AND THAT IS WHY THE ENVELOPE IS IN THE BYTES.
     *
     * A column saying "encrypted" would have needed every existing document rewritten the day the
     * key arrived — a destructive pass over identity documents, which is exactly what this work may
     * not do. `open()` branches on the bytes, so a store holding both kinds is readable.
     */
    #[Test]
    public function test_a_store_holding_both_kinds_of_file_is_readable_either_way(): void
    {
        [$plain, $plainBytes] = $this->upload();

        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        [$sealed, $sealedBytes] = $this->upload(KycAuthority::STORE_SYRIA);

        $operator = $this->kycOperator();

        $this->assertSame(
            hash('sha256', $plainBytes),
            hash('sha256', KycDocumentStore::readForActor($plain, $operator)),
            'a document written before the key existed must still open after it is configured'
        );
        $this->assertSame(
            hash('sha256', $sealedBytes),
            hash('sha256', KycDocumentStore::readForActor($sealed, $operator))
        );

        $this->assertFalse(KycDocumentCipher::isSealed($this->storedBytes($plain)));
        $this->assertTrue(KycDocumentCipher::isSealed($this->storedBytes($sealed)));
    }

    #[Test]
    public function test_every_unusable_key_is_refused_with_its_own_reason(): void
    {
        $cases = [
            'no_key' => null,
            'unreadable_key' => 'base64:not+valid+base64!!!',
            'wrong_length' => 'base64:' . base64_encode(random_bytes(16)),
        ];

        foreach ($cases as $expected => $value) {
            config(['kyc.encryption.key' => $value]);

            $this->assertSame($expected, KycDocumentCipher::reasonSealingIsNotPossible(), (string) $expected);
        }

        /* AND A KEY OF 32 IDENTICAL BYTES IS A PLACEHOLDER RATHER THAN A KEY. Its commonest
           instance is this repository's own committed test `APP_KEY`, which decodes to 32 NULs —
           refused above as `same_as_app_key`, because an environment that copied it should be told
           the real problem. */
        config(['kyc.encryption.key' => str_repeat('k', 32)]);
        $this->assertSame('degenerate_key', KycDocumentCipher::reasonSealingIsNotPossible());

        /* A RAW 32-BYTE KEY IS USABLE, which is the direction that makes the four above a
           classification rather than a blanket refusal. */
        config(['kyc.encryption.key' => str_repeat('abcd', 8)]);
        $this->assertNull(KycDocumentCipher::reasonSealingIsNotPossible());
    }

    /**
     * BOTH AUDIENCES ARE TOLD, IN THEIR OWN WORDS, AND NEITHER IS TOLD THE OTHER'S.
     *
     * The one sentence a merchant must never read is a claim of encryption on an installation that
     * is not encrypting, so the unkeyed posture is asserted as carefully as the keyed one — and the
     * state attribute is asserted too, because a screen that said the right thing while the service
     * answered something else would be two facts rather than one.
     */
    #[Test]
    public function test_both_screens_state_the_posture_and_the_merchant_is_never_told_a_claim(): void
    {
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_registration']);
        [$merchant] = $this->kycMerchantWithStore();
        $operator = $this->kycOperator();

        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        $merchantSealed = $this->actingAs($merchant)->get('/verification')->assertOk();
        $merchantSealed->assertSee('data-ss-kyc-storage="sealed"', false);
        $merchantSealed->assertSee('encrypted while they are stored');

        $operatorSealed = $this->actingAs($operator)->get('/platform/verification')->assertOk();
        $operatorSealed->assertSee('data-ss-kyc-storage="sealed"', false);
        $operatorSealed->assertSee('encrypted at rest under a key separate from the application key');

        config(['kyc.encryption.key' => null, 'kyc.encryption.required' => false]);

        $merchantPlain = $this->actingAs($merchant)->get('/verification')->assertOk();
        $merchantPlain->assertSee('data-ss-kyc-storage="plaintext"', false);
        $merchantPlain->assertSee('WITHOUT encryption');
        $merchantPlain->assertDontSee('encrypted while they are stored');

        $operatorPlain = $this->actingAs($operator)->get('/platform/verification')->assertOk();
        $operatorPlain->assertSee('data-ss-kyc-storage="plaintext"', false);
        $operatorPlain->assertSee('NOT encrypted at rest');

        config(['kyc.encryption.required' => true]);

        $merchantClosed = $this->actingAs($merchant)->get('/verification')->assertOk();
        $merchantClosed->assertSee('data-ss-kyc-storage="closed"', false);
        $merchantClosed->assertSee('cannot be accepted at the moment');
        $merchantClosed->assertDontSee('encrypted while they are stored');
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    /**
     * THE ARABIC HALF, WHICH FAILS SILENTLY. `__()` returns the KEY when `ar.json` has no entry,
     * and the key here is an English sentence — so a missing translation renders English prose on an
     * Arabic page at HTTP 200, and a census of raw translation keys cannot see it either because
     * the key IS readable English.
     *
     * @dataProvider locales
     */
    public function test_the_posture_is_stated_in_both_languages(string $locale): void
    {
        config(['kyc.encryption.key' => $this->aKey(), 'kyc.encryption.required' => true]);

        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $expected = $locale === 'ar'
            ? 'المستندات المخزَّنة مشفَّرة في حالة السكون'
            : 'Stored documents are encrypted at rest';

        $this->actingAs($operator)
            ->get('/platform/verification')
            ->assertOk()
            ->assertSee($expected, false);
    }
}
