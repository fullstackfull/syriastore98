<?php

namespace App\Services\Kyc;

use Illuminate\Encryption\Encrypter;

/**
 * `J32`'s REMAINING LIMB — ENCRYPTION AT REST FOR IDENTITY DOCUMENTS, UNDER A KEY THAT IS NOT
 * `APP_KEY`.
 * =================================================================================================
 *
 * `J32` is DECIDED and its deny rules are armed. Its own closing sentence names what was left:
 *
 * > *"Related and separate: encryption at rest under a key **separate from the published
 * > `APP_KEY`** — `APP_KEY` is in git history and unrotated, so it is an encoding, not a control."*
 *
 * That is this class, and the separate key is the whole point. `Crypt::encrypt()` would compile and
 * read like protection while protecting nothing from anybody holding the repository's history, so
 * **this class refuses a key equal to `APP_KEY`** rather than accepting it: a key that is published
 * is not a key, and accepting it would turn a control into a claim.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT DOES AND DOES NOT BUY, stated because an over-read of "encrypted at rest" is worse than
 * knowing the limit.
 *
 * It defeats somebody who obtains the FILES — a stolen backup, a mounted volume, the database dump
 * of incident #120's shape, or a direct fetch past a document root that serves `storage/app`
 * (P1-SEC-40's measured `GET /storage/logs/laravel.log` answering 200). Those are exactly the
 * exposures this project has actually had.
 *
 * It does NOT defeat somebody who runs application code with the key in the environment, and it is
 * not an access control: `KycAccess` and the download door decide WHO may read, this decides what
 * the bytes on the disk are worth to a reader who bypassed them.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENVELOPE IS SELF-DESCRIBING, AND NOT A COLUMN.
 *
 * A sealed file begins with `SSKYC1:`. `open()` branches on the bytes themselves, so a store
 * holding files written before this class and after it is readable either way, and nothing has to
 * be backfilled — a backfill over identity documents is precisely the destructive live operation
 * this lane may not perform.
 *
 * **A COLUMN WOULD HAVE BEEN THE WRONG INSTRUMENT, not merely a heavier one.** A row saying
 * "encrypted" while the bytes are plaintext (or the reverse) is a disagreement nothing can resolve,
 * and this project's own history says which way that goes: a stated fact that has stopped being
 * true is read as fact. The bytes cannot lie about themselves.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW IT FAILS, which is the half that matters on a surface holding passports.
 *
 *   no key, `required` true    `sealingIsPossible()` is false and the UPLOAD DOOR REFUSES, naming
 *                              the reason. Shipping plaintext passports because a deployment
 *                              forgot a variable is not a failure mode this feature may have.
 *   no key, `required` false   the file is stored as it arrives, and **every screen that touches
 *                              documents says so in words**. This is the development and test
 *                              posture; `config/kyc.php` makes `required` true for production by
 *                              default, so an environment reaches it only by saying so.
 *   key present, read fails    `open()` THROWS. It never returns the ciphertext and never returns
 *                              part of it: handing a caller bytes it could not decrypt would put
 *                              an unreadable file in front of a reviewer as though it were a
 *                              document, and the download door would label it `image/png`.
 *
 * NOTHING HERE GENERATES OR ROTATES A KEY. The key is read from the environment and nowhere else;
 * `docs/security/KYC-DOCUMENT-ENCRYPTION.md` says how an operator sets one. Rotation needs the
 * owner's authorisation and a re-seal pass that does not exist yet, which that document states
 * rather than implies.
 */
class KycDocumentCipher
{
    /**
     * The envelope marker. Versioned, because the day the cipher changes a reader must be able to
     * tell which scheme produced a file rather than guess from its length.
     */
    public const MARKER = 'SSKYC1:';

    /** AES-256-CBC with an HMAC, which is what Laravel's own `Encrypter` does for a 32-byte key. */
    public const CIPHER = 'aes-256-cbc';

    /**
     * Is a usable, SEPARATE key configured?
     *
     * Every refusal below is a reason this returns false, and `reasonSealingIsNotPossible()` names
     * which one — a boolean alone would send a deployment hunting.
     */
    public static function sealingIsPossible(): bool
    {
        return self::reasonSealingIsNotPossible() === null;
    }

    /**
     * Why sealing is not possible, or null when it is.
     *
     * NOT A TRANSLATED STRING. These go in a log and in an operator-facing notice that renders the
     * translated sentence for the code; a reason code is compared in tests and read in logs, and a
     * localised one would be neither.
     */
    public static function reasonSealingIsNotPossible(): ?string
    {
        $configured = config('kyc.encryption.key');

        if (! is_string($configured) || $configured === '') {
            return 'no_key';
        }

        /*
         * WHITESPACE-ONLY IS NO KEY, BUT A 32-BYTE BINARY VALUE IS NEVER JUDGED BY `trim()` —
         * the same fixed defect `decode()`'s docblock records, in the one other place that asked
         * the question. `trim()` strips NUL, and this repository's committed test `APP_KEY`
         * decodes to 32 NUL bytes, so the raw form of the very key this class must refuse was
         * being reported as *"no key is configured"* instead of *"that is the application key"*.
         */
        if (strlen($configured) !== 32 && trim($configured) === '') {
            return 'no_key';
        }

        $key = self::decode($configured);

        if ($key === null) {
            return 'unreadable_key';
        }

        if (strlen($key) !== 32) {
            return 'wrong_length';
        }

        /*
         * THE REFUSAL THIS CLASS EXISTS FOR. `APP_KEY` is in this repository's git history and
         * unrotated, so a document sealed with it is encoded and not protected. Accepting it would
         * make every screen below say "encrypted at rest" truthfully about a cipher whose key is
         * public — the most expensive kind of wrong, because it stops anybody looking.
         *
         * Compared as BYTES, after decoding both, so `base64:...` and the raw form of one key
         * cannot read as two different keys.
         */
        $appKey = config('app.key');

        if (is_string($appKey) && $appKey !== '') {
            $decodedAppKey = self::decode($appKey);

            if ($decodedAppKey !== null && hash_equals($decodedAppKey, $key)) {
                return 'same_as_app_key';
            }
        }

        /*
         * A KEY OF 32 IDENTICAL BYTES IS A PLACEHOLDER, NOT A KEY, and it is refused AFTER the
         * comparison above so that the commonest instance of it reads as what it really is: this
         * repository's committed test `APP_KEY` is `base64:AAAA...=`, which decodes to 32 NUL
         * bytes, so an environment that copied it gets `same_as_app_key` and is told the actual
         * problem rather than a generic complaint about entropy.
         */
        if (strspn($key, $key[0]) === 32) {
            return 'degenerate_key';
        }

        return null;
    }

    /** Must a document be sealed before it is stored? */
    public static function sealingIsRequired(): bool
    {
        return (bool) config('kyc.encryption.required', true);
    }

    /**
     * Seal these bytes, or return them unchanged when sealing is not possible and not required.
     *
     * THE CALLER DOES NOT DECIDE. `store()` asks `refusalFor()` whether an upload may proceed at
     * all; by the time it reaches here the policy question is settled, and this method's job is to
     * apply it. Two decision points about the same policy is the shape that makes neither
     * testable.
     *
     * @throws KycRefusal when sealing is required and not possible
     */
    public static function seal(string $plaintext): string
    {
        $reason = self::reasonSealingIsNotPossible();

        if ($reason === null) {
            return self::MARKER . self::encrypter()->encryptString($plaintext);
        }

        if (self::sealingIsRequired()) {
            throw new KycRefusal(
                'encryption_unavailable',
                (string) __('Documents cannot be accepted until the platform operator configures the document key.')
            );
        }

        return $plaintext;
    }

    /**
     * Open these bytes: decrypt a sealed file, pass a plain one through.
     *
     * @throws KycRefusal when a sealed file cannot be opened
     */
    public static function open(string $stored): string
    {
        if (! self::isSealed($stored)) {
            return $stored;
        }

        if (! self::sealingIsPossible()) {
            /*
             * A SEALED FILE AND NO KEY. The honest answer is that this installation cannot open it,
             * and the refusal must not be the generic "no longer available": a document that exists
             * and cannot be decrypted is a key problem, and telling a reviewer it is missing would
             * send them to ask the merchant to upload it again — which would not help and would ask
             * somebody to send their passport twice.
             */
            throw new KycRefusal(
                'encryption_key_unavailable',
                (string) __('This document cannot be opened on this installation. The platform operator has to restore the document key.')
            );
        }

        try {
            return self::encrypter()->decryptString(substr($stored, strlen(self::MARKER)));
        } catch (\Throwable $e) {
            /*
             * WRONG KEY, OR A TAMPERED FILE, AND THEY ARE THE SAME ANSWER. Laravel's `Encrypter`
             * verifies an HMAC before decrypting, so a modified file fails here rather than
             * returning rubbish — and the caller gets a refusal, never partial bytes. The
             * distinction between the two causes is not ours to publish at this door.
             */
            throw new KycRefusal(
                'undecryptable',
                (string) __('This document cannot be opened.')
            );
        }
    }

    /**
     * One of `sealed`, `plaintext` or `closed` — what this installation does with a document today.
     *
     * A STATE AND NOT A SENTENCE, because the two audiences need different words for the same fact:
     * a merchant is told what happens to THEIR papers, a reviewer what happens to the platform's
     * store of everybody's. Returning copy from here would put one of those sentences in front of
     * the wrong reader, and translating in a service is how a string ends up outside the
     * catalogues. The views pick their own `__()` for the state.
     *
     *   sealed     a usable separate key is configured; stored documents are encrypted.
     *   plaintext  no usable key AND `required` is false: documents are stored as they arrive, and
     *              both screens say so. The development and test posture.
     *   closed     no usable key AND `required` is true: the upload door refuses.
     */
    public static function storageState(): string
    {
        if (self::sealingIsPossible()) {
            return 'sealed';
        }

        return self::sealingIsRequired() ? 'closed' : 'plaintext';
    }

    /** Does this stored content carry the envelope? */
    public static function isSealed(string $stored): bool
    {
        return str_starts_with($stored, self::MARKER);
    }

    /**
     * Base64 (`base64:` prefixed or bare) or raw bytes, or null when it is neither.
     *
     * `base64_decode($value, true)` IS STRICT and returns false on a string that is not base64 —
     * but a 32-byte RAW key can also be valid base64 by accident, so the prefix is honoured first
     * and a bare value is only decoded when the decode round-trips. Without that, a raw key
     * containing base64 characters would be silently decoded to something shorter and the length
     * check below would reject a perfectly good key with the wrong reason.
     */
    private static function decode(string $value): ?string
    {
        /*
         * THE RAW CASE IS TESTED BEFORE ANYTHING IS TRIMMED, AND THAT ORDER IS A FIXED DEFECT
         * RATHER THAN A STYLE. This method began with `$value = trim($value)` — and `trim()` strips
         * NUL, tab, newline, carriage return, vertical tab and space. A raw 32-byte key is BINARY,
         * so roughly one key in ten has such a byte at one end: it would have been trimmed to 31
         * bytes, failed the base64 round-trip, and been reported as `unreadable_key` — a correct
         * key refused, with the wrong reason, intermittently. Found by this class's own
         * `same_as_app_key` case, which drives the raw form of a key whose every byte is NUL.
         */
        if (strlen($value) === 32) {
            return $value;
        }

        $value = trim($value);

        if (str_starts_with($value, 'base64:')) {
            $decoded = base64_decode(substr($value, 7), true);

            return $decoded === false ? null : $decoded;
        }

        if (strlen($value) === 32) {
            return $value;
        }

        $decoded = base64_decode($value, true);

        if ($decoded !== false && base64_encode($decoded) === $value) {
            return $decoded;
        }

        return null;
    }

    /**
     * A fresh `Encrypter` per call, deliberately.
     *
     * Memoising it would hold the key for the life of the process AND would ignore a configuration
     * change — and the second half is not hypothetical here: every test that drives the unkeyed
     * posture sets `config(['kyc.encryption.key' => null])` between cases, and a memo would make
     * the second case read the first one's key. The cost is one object construction per document.
     */
    private static function encrypter(): Encrypter
    {
        return new Encrypter((string) self::decode((string) config('kyc.encryption.key')), self::CIPHER);
    }
}
