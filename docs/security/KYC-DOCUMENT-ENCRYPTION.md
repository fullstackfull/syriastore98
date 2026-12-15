# Encryption at rest for identity documents — `J32`'s remaining limb

**Status: implemented in the repository. Nothing here has been deployed, no key exists on any
server, and no key is committed.** Setting one on a real host is a deployment action and needs the
owner's authorisation, like every other configuration change in `J32`.

`J32` was decided and its deny rules are armed. Its own closing sentence named what was left:

> Related and separate: encryption at rest under a key **separate from the published `APP_KEY`** —
> `APP_KEY` is in git history and unrotated, so it is an encoding, not a control.

---

## 1. What this protects against, and what it does not

**It protects against a reader who obtains the FILES.** A copied backup, a mounted volume, the
database-and-files exposure of incident #120's shape, or a direct fetch past a document root that
serves `storage/app` — P1-SEC-40 measured `GET /storage/logs/laravel.log` answering **200** with
3,421,645 bytes on the deployed host, which is why `J32` exists at all. Against that reader the
files are now AES-256-CBC ciphertext with an HMAC, and the key is not in the repository.

**It does not protect against code running with the key in its environment**, and it is not an
access control. `KycAccess`, the download door and `J31`'s approver set decide *who* may read a
document; this decides what the bytes are worth to somebody who never asked them.

**It is not a substitute for moving the document root**, which `J32` deliberately did not do.

---

## 2. The two settings

Both are read from the environment. `config/kyc.php` ships **no default for the key**, because a
default would be a committed key — the exact thing the decision is about.

| Variable | Meaning |
|---|---|
| `KYC_DOCUMENT_KEY` | 32 bytes, `base64:`-prefixed or raw. **Must not be `APP_KEY`.** |
| `KYC_DOCUMENT_ENCRYPTION_REQUIRED` | Whether the upload door refuses while no usable key is configured. Defaults to true when `APP_ENV=production`, false elsewhere. |

To generate a key — on the host, into that host's own environment file, never into the repository:

```bash
php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
```

`App\Services\Kyc\KycDocumentCipher::reasonSealingIsNotPossible()` is the single reading of whether
a key is usable, and it names the cause rather than answering a bare boolean:

| Reason | Cause |
|---|---|
| `no_key` | `KYC_DOCUMENT_KEY` is unset, empty, or whitespace. |
| `unreadable_key` | Not base64 and not 32 raw bytes. |
| `wrong_length` | Decodes to something other than 32 bytes. |
| `same_as_app_key` | **The refusal this class exists for.** `APP_KEY` is published, so a document sealed with it is encoded, not protected. Compared as decoded bytes, so `base64:…` and the raw form cannot read as two keys. |
| `degenerate_key` | 32 identical bytes — a placeholder. Checked *after* `same_as_app_key`, so an environment that copied the committed test key is told the real problem. |

---

## 3. The three postures, and what each one says out loud

`KycDocumentCipher::storageState()` is the one reading; both screens render their own words for it,
in Arabic and English.

| State | When | Upload door | What the screens say |
|---|---|---|---|
| `sealed` | a usable separate key | accepts, seals | merchant: their documents are encrypted under a key the platform holds separately. Reviewer: the store is encrypted at rest, so a document that will not open is a key problem rather than a missing file. |
| `closed` | no usable key, `required` true | **refuses**, naming the cause | both: no document can be uploaded until the operator configures the key; records already submitted can still be reviewed. |
| `plaintext` | no usable key, `required` false | accepts as-is | merchant: documents on this installation are stored **without** encryption, do not upload a real identity document. Reviewer: the same fact, plus that merchants are told it too. |

**`plaintext` is never silent.** It is the development and test posture, and the one sentence a
merchant must never read is a claim of encryption on an installation that is not encrypting —
`DocumentsAreEncryptedAtRestTest::test_both_screens_state_the_posture_and_the_merchant_is_never_told_a_claim`
drives all three states and asserts the absence of the sealed sentence in the other two.

---

## 4. How a file describes itself

A sealed file begins `SSKYC1:`. **The envelope is in the bytes and not in a column, and that is a
decision rather than an economy.**

- **No backfill.** A column would have required every existing document to be rewritten the day a
  key arrived — a destructive pass over identity documents, which this work may not perform. A store
  holding files from before and after the key is readable either way.
- **A column can lie.** A row saying "encrypted" over plaintext bytes (or the reverse) is a
  disagreement nothing can resolve, and this project's history says which way that goes: a stated
  fact that has stopped being true gets read as fact. The bytes cannot lie about themselves.

**The `sha256` and `size_bytes` columns describe the PLAINTEXT**, deliberately. The hash is an
integrity record of the document: it must survive a key rotation and must be comparable with what a
reviewer holds, so a hash of the envelope would be a hash of the wrong thing. The size the merchant
reads is their own file's. The access log records the plaintext length for the same reason — a log
that recorded envelope lengths would disagree with the column for every sealed document and with
nothing for a plain one.

---

## 5. How it fails

Every failure refuses and **no failure returns bytes**. Handing a caller content it could not
decrypt would put an unreadable file in front of a reviewer as though it were a document, and the
download door would label it `image/png`.

| Situation | Answer |
|---|---|
| sealed file, key gone | `encryption_key_unavailable`, logged as a refusal in that document's access log. The message names the key, because *"no longer available"* would send a reviewer to ask a merchant to send their passport a second time. |
| sealed file, wrong key | `undecryptable`. |
| sealed file, one byte changed | `undecryptable` — Laravel's `Encrypter` verifies an HMAC before decrypting, so a modified file refuses rather than returning rubbish. A changed byte and a wrong key are deliberately the same answer at this door. |
| upload while `closed` | `encryption_unavailable`, and **nothing reaches the disk**: the refusal is in `KycDocumentStore::refusalFor()`, which runs before any write. |

---

## 6. Rotation is not implemented, and that is stated rather than implied

There is **no re-seal pass**. Changing `KYC_DOCUMENT_KEY` makes every document sealed under the old
key unreadable, and the door will say so (`encryption_key_unavailable`) rather than pretend the
files are missing. A rotation needs the owner's authorisation, a migration pass that decrypts under
the old key and re-seals under the new one, and a decision about what happens to a document that
fails mid-pass. None of that is in this change.

**Incident #120 remains a separate unresolved obligation that this does not address.**

---

## 7. Evidence

- `tests/Feature/Kyc/DocumentsAreEncryptedAtRestTest` — 12 cases. The premise case drives the
  **unkeyed** posture and finds the upload's own bytes in the file, without which every "the
  plaintext is not on the disk" assertion would be satisfied by a bug that wrote an empty file.
- `tests/Support/bin/mutate-j32-document-encryption.py` — the mutation roster.
- `tests/Feature/Kyc/KycPrivateStorageTest`, `KycDoorsTest` — the pre-existing private-storage and
  door censuses, unchanged by this work and still passing.
