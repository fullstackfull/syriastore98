#!/usr/bin/env python3
"""
`J32`'s REMAINING LIMB — WOULD THE SUITE NOTICE IF THE DOCUMENTS STOPPED BEING ENCRYPTED, OR
STARTED BEING "ENCRYPTED" UNDER A PUBLISHED KEY?

Both directions matter here and the second is the dangerous one. A cipher keyed on `APP_KEY`
compiles, round-trips, and earns every screen the sentence "encrypted at rest" while protecting
nothing from anybody holding this repository's git history. Half this roster therefore attacks the
CLAIM rather than the mechanism.

  E1  the seal goes entirely -- the upload is written as it arrives, which is the state `J32`'s
      closing sentence describes.
  E2  `APP_KEY` becomes an acceptable key, i.e. `Crypt::encrypt()` by another name: the mechanism
      works, every test of the round trip passes, and the control is an encoding.
  E3  the length check goes -- a 16-byte key is accepted and `Encrypter` is handed something
      `aes-256-cbc` cannot use.
  E4  the upload door stops refusing while encryption is REQUIRED and unavailable, so a production
      host that forgot the variable stores passports in plaintext and says nothing.
      E4 SURVIVED ON ITS FIRST RUN and the repair is the point of keeping this note: the door's
      clause and `KycDocumentCipher::seal()` refuse for the same cause, and because `seal()` is
      evaluated as an argument to `Storage::put()` it ALSO keeps the bytes off the disk -- so
      deleting the door changed nothing any assertion could see. Two guards that make each other
      untestable are not twice as safe. Neither was deleted (the "refuse before any write"
      ordering is worth keeping); each limb is now asserted where it lives, the door through
      `refusalFor()` called directly and the sealer in its own case (E13).
  E13 the sealer returns plaintext instead of refusing -- the same policy at the other limb, for a
      caller that never asked the door.
  E5  the open goes -- the reviewer is handed the ciphertext, which the download door then labels
      with the document's stored MIME type.
  E6  a sealed file with no key is reported as MISSING instead of as a key problem, which sends a
      reviewer to ask a merchant to send their passport a second time.
  E7  the HMAC failure returns what it found instead of refusing -- the shape where a tampered file
      becomes "the document".
  E8  the plaintext branch is removed from `open()`, so every file written before the key existed
      becomes unreadable. The direction nobody tests, because it needs a mixed store.
  E9  the hash is taken over the SEALED bytes, so the integrity record stops describing the
      document and cannot survive a key rotation.
  E10 the screens claim `sealed` unconditionally -- the one sentence a merchant must never read on
      an installation that is not encrypting.
  E11 `trim()` is put back in front of the raw-key branch, the measured defect: a binary key with a
      NUL, tab, newline or space at either end is silently refused as unreadable.
  E12 the degenerate-key refusal goes, so 32 identical bytes read as a key.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

CIPHER = 'app/Services/Kyc/KycDocumentCipher.php'
STORE = 'app/Services/Kyc/KycDocumentStore.php'
MERCHANT_VIEW = 'resources/views/kyc/index.blade.php'

TEST = 'tests/Feature/Kyc/DocumentsAreEncryptedAtRestTest.php'

MUTATIONS = [
    Mutation(
        name='E1 the seal goes entirely',
        path=CIPHER,
        old="            return self::MARKER . self::encrypter()->encryptString($plaintext);",
        new="            return $plaintext;",
        test_file=TEST,
        filter='test_with_a_separate_key_the_plaintext_is_not_on_the_disk',
    ),
    Mutation(
        name='E2 the application key becomes acceptable',
        path=CIPHER,
        old="            if ($decodedAppKey !== null && hash_equals($decodedAppKey, $key)) {",
        new="            if (false) {",
        test_file=TEST,
        filter='test_a_key_equal_to_the_application_key_is_refused_rather_than_accepted',
    ),
    Mutation(
        name='E3 the key length stops mattering',
        path=CIPHER,
        old="        if (strlen($key) !== 32) {\n            return 'wrong_length';\n        }",
        new="        if (false) {\n            return 'wrong_length';\n        }",
        test_file=TEST,
        filter='test_every_unusable_key_is_refused_with_its_own_reason',
    ),
    Mutation(
        name='E4 the upload door stops refusing a closed posture',
        path=STORE,
        old="        if (KycDocumentCipher::sealingIsRequired() && ! KycDocumentCipher::sealingIsPossible()) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_the_upload_door_refuses_while_encryption_is_required_and_unavailable',
    ),
    Mutation(
        name='E13 the sealer returns plaintext instead of refusing',
        path=CIPHER,
        old="        if (self::sealingIsRequired()) {\n            throw new KycRefusal(",
        new="        if (false) {\n            throw new KycRefusal(",
        test_file=TEST,
        filter='test_the_sealer_refuses_on_its_own_when_sealing_is_required',
    ),
    Mutation(
        name='E5 the read hands back whatever is on the disk',
        path=STORE,
        old="            $bytes = KycDocumentCipher::open($bytes);",
        new="            $bytes = $bytes;",
        test_file=TEST,
        filter='test_the_document_comes_back_exactly_and_the_columns_describe_the_plaintext',
    ),
    Mutation(
        name='E6 a sealed file with no key reads as missing',
        path=CIPHER,
        old="                'encryption_key_unavailable',",
        new="                'missing',",
        test_file=TEST,
        filter='test_a_sealed_document_is_refused_rather_than_handed_over_when_the_key_is_gone',
    ),
    Mutation(
        name='E7 an HMAC failure returns what it found',
        path=CIPHER,
        old="            throw new KycRefusal(\n                'undecryptable',\n                (string) __('This document cannot be opened.')\n            );",
        new="            return $stored;",
        test_file=TEST,
        filter='test_the_wrong_key_and_a_tampered_file_both_refuse',
    ),
    Mutation(
        name='E8 the plaintext branch leaves open()',
        path=CIPHER,
        old="        if (! self::isSealed($stored)) {\n            return $stored;\n        }",
        new="        if (false) {\n            return $stored;\n        }",
        test_file=TEST,
        filter='test_a_store_holding_both_kinds_of_file_is_readable_either_way',
    ),
    Mutation(
        name='E9 the hash is taken over the sealed bytes',
        path=STORE,
        old="        $sha256 = (string) hash_file('sha256', $file->getRealPath());",
        new="        $sha256 = (string) hash('sha256', KycDocumentCipher::seal((string) file_get_contents((string) $file->getRealPath())));",
        test_file=TEST,
        filter='test_the_document_comes_back_exactly_and_the_columns_describe_the_plaintext',
    ),
    Mutation(
        name='E10 the screens claim sealed unconditionally',
        path=CIPHER,
        old="    public static function storageState(): string\n    {\n        if (self::sealingIsPossible()) {",
        new="    public static function storageState(): string\n    {\n        if (true) {",
        test_file=TEST,
        filter='test_both_screens_state_the_posture_and_the_merchant_is_never_told_a_claim',
    ),
    Mutation(
        name='E11 trim is put back in front of the raw-key branch',
        path=CIPHER,
        old="        if (strlen($value) === 32) {\n            return $value;\n        }\n\n        $value = trim($value);",
        new="        $value = trim($value);",
        test_file=TEST,
        filter='test_a_key_equal_to_the_application_key_is_refused_rather_than_accepted',
    ),
    Mutation(
        name='E12 the degenerate-key refusal goes',
        path=CIPHER,
        old="        if (strspn($key, $key[0]) === 32) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_every_unusable_key_is_refused_with_its_own_reason',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
