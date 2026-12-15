<?php

namespace App\Services\Marketing;

use App\Models\MarketingConsentEvent;
use App\Models\MarketingContactState;
use App\Support\Marketing\Channel;
use App\Support\Marketing\ConsentEvent;
use App\Support\Marketing\ConsentState;
use App\Support\Marketing\ContactAddress;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONLY WRITER OF MARKETING CONSENT. D8 / GAP-200 / MKT-008.
 *
 * Every method takes an explicit `$storeId`. The tenant scope is deliberately NOT relied on, for the
 * reason `config/tenancy.php` gives at length and the CLAUDE.md "tenancy" notes repeat: with
 * `null_tenant => open` the scope adds no predicate for a principal that resolves no tenant, and a
 * predicate built from a caller-supplied value only compares the caller's own two values. A consent
 * decision for store B must never be answerable from a request that belongs to store A, so the store
 * is an argument, never an ambient.
 *
 * WHAT THIS NEVER DOES: infer. Nothing here is called from an order, a registration, a customer
 * import or an address book, and `ConsentLedgerCensusTest` fails if a call to a granting method
 * appears outside the explicit opt-in surfaces it lists. Having bought something, or having been
 * added by a merchant, is not permission to be marketed to.
 *
 * ONE EVENT + ONE PROJECTION UPDATE, IN ONE TRANSACTION, **LOCK FIRST**. The projection is
 * `marketing_contact_states`. The event row is evidence and is never edited; the projection is a convenience
 * that {@see self::rebuildState()} recomputes from the events and {@see self::divergences()} compares.
 *
 * THE ORDER OF THE TWO WRITES IS THE WHOLE CORRECTNESS ARGUMENT, and the first version had it backwards. An event
 * gets its id when it is INSERTed, and a replay folds the log in id order. If the projection row were locked AFTER
 * the INSERT, two overlapping requests for one contact would be folded into the projection in LOCK order, which is
 * not id order: a withdrawal with the higher id could be folded first and then overwritten by an earlier grant,
 * leaving the log saying `withdrawn` and the row the send gate reads saying `granted`. Measured on MariaDB 10.11 with
 * two real processes (`verify-consent-ledger-concurrency-on-mysql.php`): log `1:granted 2:granted 3:withdrawn`,
 * projection `granted`, replay `withdrawn`. So the row is locked FIRST, the event is inserted while the lock is held,
 * and the fold happens before the lock is released: id order, lock order and fold order are then the same thing.
 *
 * A FIRST-EVER EVENT FOR A CONTACT HAS NO ROW TO LOCK, so the row is created first (`lockProjection()` says how, and why the
 * obvious read-then-insert deadlocks even for two DIFFERENT contacts). The transaction is also retried on a deadlock as a seatbelt:
 * inside a caller's transaction Laravel raises a `DeadlockException` instead of retrying, so a seam must call this OUTSIDE any
 * transaction that can fail afterwards (a withdrawal recorded inside a checkout that then rolls back is a withdrawal not recorded).
 */
final class ConsentLedger
{
    public const PURPOSE_MARKETING = 'marketing';

    /** An explicit opt-in. `$source` says where the person said yes; `$evidence` is the proof. */
    public function grant(
        int $storeId,
        Channel $channel,
        string $address,
        string $source,
        array $evidence = [],
        ?int $customerId = null,
        ?string $actorType = null,
        ?int $actorId = null,
        string $purpose = self::PURPOSE_MARKETING,
    ): MarketingConsentEvent {
        return $this->recordForAddress(ConsentEvent::Granted, $storeId, $channel, $address, $source, $evidence, $customerId, $actorType, $actorId, $purpose);
    }

    /** The person (or a merchant on their behalf, with `$actorType = 'merchant'`) withdrew. */
    public function withdraw(
        int $storeId,
        Channel $channel,
        string $address,
        string $source,
        array $evidence = [],
        ?int $customerId = null,
        ?string $actorType = null,
        ?int $actorId = null,
        string $purpose = self::PURPOSE_MARKETING,
    ): MarketingConsentEvent {
        return $this->recordForAddress(ConsentEvent::Withdrawn, $storeId, $channel, $address, $source, $evidence, $customerId, $actorType, $actorId, $purpose);
    }

    /** A HARD block (complaint, legal request, bounce). Outranks a later opt-in until explicitly lifted. */
    public function suppress(
        int $storeId,
        Channel $channel,
        string $address,
        string $source,
        array $evidence = [],
        ?int $customerId = null,
        ?string $actorType = null,
        ?int $actorId = null,
        string $purpose = self::PURPOSE_MARKETING,
    ): MarketingConsentEvent {
        return $this->recordForAddress(ConsentEvent::Suppressed, $storeId, $channel, $address, $source, $evidence, $customerId, $actorType, $actorId, $purpose);
    }

    /** Lifts a suppression. It does NOT grant: the person returns to `withdrawn` and must opt in afresh. */
    public function liftSuppression(
        int $storeId,
        Channel $channel,
        string $address,
        string $source,
        array $evidence = [],
        ?int $customerId = null,
        ?string $actorType = null,
        ?int $actorId = null,
        string $purpose = self::PURPOSE_MARKETING,
    ): MarketingConsentEvent {
        return $this->recordForAddress(ConsentEvent::SuppressionLifted, $storeId, $channel, $address, $source, $evidence, $customerId, $actorType, $actorId, $purpose);
    }

    /**
     * Withdrawal from a HASH -- the unsubscribe path, where the token names the contact but the address
     * is deliberately not stored. Withdrawal only: nothing that starts from a hash may grant.
     */
    public function withdrawByHash(
        int $storeId,
        Channel $channel,
        string $addressHash,
        ?string $addressHint,
        string $source,
        array $evidence = [],
        ?int $customerId = null,
        string $purpose = self::PURPOSE_MARKETING,
    ): MarketingConsentEvent {
        return $this->record(ConsentEvent::Withdrawn, $storeId, $channel, $addressHash, $addressHint, $source, $evidence, $customerId, 'customer', null, $purpose);
    }

    /** The current state of one contact. A missing row, or an address that cannot be one, is `None` -- which is NOT consent. */
    public function stateOf(int $storeId, Channel $channel, ?string $address, string $purpose = self::PURPOSE_MARKETING): ConsentState
    {
        if ($storeId <= 0) {
            return ConsentState::None;
        }

        $normalised = ContactAddress::normalise($channel, $address);

        if ($normalised === null) {
            return ConsentState::None;
        }

        $row = MarketingContactState::query()
            ->where('store_id', $storeId)
            ->where('channel', $channel->value)
            ->where('purpose', $purpose)
            ->where('address_hash', ContactAddress::hash($storeId, $channel, $normalised))
            ->first();

        return $row === null ? ConsentState::None : (ConsentState::tryFrom((string) $row->status) ?? ConsentState::None);
    }

    /**
     * The state recomputed from the EVIDENCE alone, ignoring the projection. For audits and tests: if
     * this and {@see self::stateOf()} ever differ, the events are right and the projection is wrong.
     */
    public function rebuildState(int $storeId, Channel $channel, string $address, string $purpose = self::PURPOSE_MARKETING): ConsentState
    {
        $normalised = ContactAddress::normalise($channel, $address);

        if ($storeId <= 0 || $normalised === null) {
            return ConsentState::None;
        }

        $state = ConsentState::None;

        // Keyset-paged, so a contact with a long history is folded without being held in memory all at once.
        MarketingConsentEvent::query()
            ->where('store_id', $storeId)
            ->where('channel', $channel->value)
            ->where('purpose', $purpose)
            ->where('address_hash', ContactAddress::hash($storeId, $channel, $normalised))
            ->lazyById(500)
            ->each(function (MarketingConsentEvent $event) use (&$state) {
                $kind = ConsentEvent::tryFrom((string) $event->event);

                if ($kind !== null) {
                    $state = $state->after($kind);
                }
            });

        return $state;
    }

    /**
     * IS THERE AN AFFIRMATIVE, TIMESTAMPED, SOURCED CONSENT EVENT FOR THIS ADDRESS IN THIS STORE,
     * NOT SUPERSEDED BY A WITHDRAWAL?  `MKT-008`, owner ruling of 2026-12-06.
     * =============================================================================================
     *
     * THIS IS A STRICTER QUESTION THAN {@see self::stateOf()} AND THE DIFFERENCE IS THE WHOLE POINT.
     * `stateOf()` reads the PROJECTION -- one row per contact, carrying a status. A row saying
     * `granted` is the gate's fast path, and it is the right fast path: it is written under the
     * contact's lock by {@see self::record()} and nothing else in `app/` writes that table. But a
     * row is still only a row. An import, a seeder, a console command or a repair script can put
     * `granted` in that column without one event behind it, and the gate could not tell the
     * difference -- it would read the status and send.
     *
     * SO THE RULE IS THE EVIDENCE, NOT THE ROW. A send is permitted when the fold of this contact's
     * OWN events ends in `granted` AND the event that granted it carries both a timestamp and a
     * source. A projection row with no qualifying event behind it does not count, whatever it says.
     *
     * THIS IS A DECISION ABOUT OUR OWN RECORDS AND NOTHING MORE. It says what this product treats as
     * a record of agreement before it sends on a merchant's behalf; it is not a determination about
     * anybody's obligations, and no rule outside this product is its basis.
     *
     * WHY A TIMESTAMP AND A SOURCE, and not merely an event row:
     *
     *   * WITHOUT A TIME nobody can answer "when did they agree?", which is the first question a
     *     merchant is asked about a message somebody did not want. `record()` always sets
     *     `occurred_at`, and `created_at` is read as a fallback so an event written before that
     *     column existed is not discarded for a reason that is this schema's fault rather than the
     *     record's.
     *   * WITHOUT A SOURCE nobody can answer "where did they agree?" -- and the source is what
     *     distinguishes a checkout checkbox from a merchant typing somebody in. A blank or
     *     whitespace-only value is no answer.
     *
     * EVERY EVENT THIS PRODUCT WRITES QUALIFIES, which is why this is a guard rather than a
     * migration: {@see self::record()} sets `occurred_at` to `now()` and `source` is a required
     * argument on every public recorder. What this excludes is exactly the row nobody can account
     * for.
     *
     * THE FOLD IS BY `id`, like every other fold here -- see the `occurred_at` comment in the
     * events migration. The granting event is tracked only on a transition INTO `granted`, so a
     * `granted` written while the contact is `suppressed` (which leaves the state `suppressed`) is
     * never mistaken for the one that permits the send.
     *
     * @return ?array{occurred_at: ?string, source: string, event_id: int}
     *         the qualifying grant, or null. Never an address and never the evidence payload.
     */
    public function affirmativeGrant(
        int $storeId,
        Channel $channel,
        ?string $address,
        string $purpose = self::PURPOSE_MARKETING,
    ): ?array {
        $normalised = ContactAddress::normalise($channel, $address);

        if ($storeId <= 0 || $normalised === null) {
            return null;
        }

        $state = ConsentState::None;
        $grant = null;

        MarketingConsentEvent::query()
            ->where('store_id', $storeId)
            ->where('channel', $channel->value)
            ->where('purpose', $purpose)
            ->where('address_hash', ContactAddress::hash($storeId, $channel, $normalised))
            ->orderBy('id')
            ->lazyById(500)
            ->each(function (MarketingConsentEvent $event) use (&$state, &$grant): void {
                $kind = ConsentEvent::tryFrom((string) $event->event);

                if ($kind === null) {
                    return;
                }

                $before = $state;
                $state = $state->after($kind);

                if ($state === ConsentState::Granted && $before !== ConsentState::Granted) {
                    $when = $event->getAttributes()['occurred_at'] ?? ($event->getAttributes()['created_at'] ?? null);

                    $grant = [
                        'occurred_at' => $when === null ? null : (string) $when,
                        'source' => trim((string) $event->source),
                        'event_id' => (int) $event->id,
                    ];
                }
            });

        if ($state !== ConsentState::Granted || $grant === null) {
            return null;
        }

        if ($grant['occurred_at'] === null || $grant['occurred_at'] === '' || $grant['source'] === '') {
            return null;
        }

        return $grant;
    }

    /**
     * EVERY CONTACT OF ONE STORE WHOSE PROJECTION DISAGREES WITH ITS EVIDENCE. Read-only.
     *
     * "If they disagree the events are right" is only a safety net if something can tell that they disagree, and the first
     * version had no way to: {@see self::rebuildState()} needs the RAW address, which is deliberately not stored, so it can
     * never be asked about a contact it was not already told about. This works from the hashes the tables do hold. It folds
     * the whole store's log in id order, compares each contact's result with its projection row, and reports:
     *
     *   * a projection that says something else than the log implies (the `1:granted 2:granted 3:withdrawn` -> `granted`
     *     case that the lock-first ordering exists to prevent), and
     *   * a contact with a log and NO projection row, which the gate reads as `none`.
     *
     * It is an audit tool, not a request-path call: it reads the store's entire evidence log. It does NOT repair anything --
     * a repair is a decision about evidence and belongs to a person.
     *
     * @return list<array{channel: string, purpose: string, contact: string, projected: string, replayed: string}>
     *         `contact` is a 12-character hash prefix, never an address.
     */
    public function divergences(int $storeId): array
    {
        if ($storeId <= 0) {
            return [];
        }

        $replayed = [];

        MarketingConsentEvent::query()
            ->where('store_id', $storeId)
            ->lazyById(1000)
            ->each(function (MarketingConsentEvent $event) use (&$replayed) {
                $kind = ConsentEvent::tryFrom((string) $event->event);

                if ($kind === null) {
                    return;
                }

                $contact = $event->channel."\0".$event->purpose."\0".$event->address_hash;
                $replayed[$contact] = ($replayed[$contact] ?? ConsentState::None)->after($kind);
            });

        $projected = [];

        MarketingContactState::query()
            ->where('store_id', $storeId)
            ->lazyById(1000)
            ->each(function (MarketingContactState $row) use (&$projected) {
                $projected[$row->channel."\0".$row->purpose."\0".$row->address_hash] = ConsentState::tryFrom((string) $row->status) ?? ConsentState::None;
            });

        $out = [];

        foreach (array_unique(array_merge(array_keys($replayed), array_keys($projected))) as $contact) {
            $log = $replayed[$contact] ?? ConsentState::None;
            $row = $projected[$contact] ?? ConsentState::None;

            if ($log !== $row) {
                [$channel, $purpose, $hash] = explode("\0", $contact);
                $out[] = [
                    'channel' => $channel,
                    'purpose' => $purpose,
                    'contact' => substr($hash, 0, 12),
                    'projected' => $row->value,
                    'replayed' => $log->value,
                ];
            }
        }

        return $out;
    }

    private function recordForAddress(
        ConsentEvent $event,
        int $storeId,
        Channel $channel,
        string $address,
        string $source,
        array $evidence,
        ?int $customerId,
        ?string $actorType,
        ?int $actorId,
        string $purpose,
    ): MarketingConsentEvent {
        $normalised = ContactAddress::normalise($channel, $address);

        if ($normalised === null) {
            throw new InvalidArgumentException('That is not a valid '.$channel->value.' address, so no consent can be recorded against it.');
        }

        if ($storeId <= 0) {
            throw new InvalidArgumentException('A consent decision belongs to a store.');
        }

        return $this->record(
            $event,
            $storeId,
            $channel,
            ContactAddress::hash($storeId, $channel, $normalised),
            ContactAddress::mask($channel, $normalised),
            $source,
            $evidence,
            $customerId,
            $actorType,
            $actorId,
            $purpose,
        );
    }

    /**
     * A purpose is part of the contact's KEY, so it must be exactly what the column will hold: at 32 characters or fewer, and
     * in a form that cannot alias another purpose under the connection's case-insensitive collation.
     *
     * @throws InvalidArgumentException
     */
    public static function assertPurpose(string $purpose): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $purpose)) {
            throw new InvalidArgumentException('A consent purpose is 1-32 lowercase letters, digits or underscores, starting with a letter.');
        }
    }

    /** Longest `source` / `actor_type` / hint the columns hold. MySQL in the production `strict => false` mode TRUNCATES instead of refusing. */
    private const MAX_SOURCE = 48;

    private const MAX_ACTOR_TYPE = 16;

    private const MAX_HINT = 191;

    /** Bytes of evidence kept. A User-Agent alone can be 8 KB; the point of evidence is to prove the act, not to archive the request. */
    private const MAX_EVIDENCE_BYTES = 4096;

    /** Evidence is flat request metadata. Anything nested deeper than this is a mistake, not proof. */
    private const MAX_EVIDENCE_DEPTH = 6;

    /** The deadlock retries described on the class. */
    private const ATTEMPTS = 3;

    private function record(
        ConsentEvent $event,
        int $storeId,
        Channel $channel,
        string $addressHash,
        ?string $addressHint,
        string $source,
        array $evidence,
        ?int $customerId,
        ?string $actorType,
        ?int $actorId,
        string $purpose,
    ): MarketingConsentEvent {
        if ($storeId <= 0) {
            throw new InvalidArgumentException('A consent decision belongs to a store.');
        }

        if (! preg_match('/^[0-9a-f]{64}$/', $addressHash)) {
            throw new InvalidArgumentException('An address hash is 64 lowercase hex characters.');
        }

        // These three go into string(32) / string(48) / string(16) columns. SQLite enforces no length and MySQL in the
        // production non-strict mode silently TRUNCATES, which for `purpose` changes the key (the row written is no longer
        // the row looked up) and would make every later event for the contact fail. Refuse instead of truncating.
        self::assertPurpose($purpose);

        if (trim($source) === '' || mb_strlen($source) > self::MAX_SOURCE) {
            throw new InvalidArgumentException('A consent event must say where the decision was made, in at most '.self::MAX_SOURCE.' characters.');
        }

        if ($actorType !== null && mb_strlen($actorType) > self::MAX_ACTOR_TYPE) {
            throw new InvalidArgumentException('An actor type is at most '.self::MAX_ACTOR_TYPE.' characters.');
        }

        $addressHint = $addressHint === null ? null : mb_substr($addressHint, 0, self::MAX_HINT);
        $evidence = self::evidenceForStorage($evidence);

        $key = [
            'store_id' => $storeId,
            'channel' => $channel->value,
            'purpose' => $purpose,
            'address_hash' => $addressHash,
        ];

        return DB::transaction(function () use ($event, $key, $addressHint, $source, $evidence, $customerId, $actorType, $actorId) {
            // 1. Serialise on the contact BEFORE the event has an id. See the class docblock: this ordering is what makes
            //    the projection equal the replay of the log.
            $state = $this->lockProjection($key);

            // 2. The id is assigned, and the timestamps are taken, while the lock is held.
            $row = MarketingConsentEvent::create($key + [
                'address_hint' => $addressHint,
                'customer_id' => $customerId,
                'event' => $event->value,
                'source' => $source,
                'evidence' => $evidence,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'occurred_at' => now(),
                'created_at' => now(),
            ]);

            // 3. Fold, still under the lock.
            $before = ConsentState::tryFrom((string) $state->status) ?? ConsentState::None;

            $state->forceFill([
                'status' => $before->after($event)->value,
                'last_event_id' => $row->id,
            ])->save();

            return $row;
        }, self::ATTEMPTS);
    }

    /**
     * The projection row for this contact, locked FOR UPDATE, created as `none` if the contact has never been seen.
     *
     * `none` is what the absence of a row already means, so creating it changes no answer; it exists so there is a row to lock.
     *
     * THE ROW IS CREATED BEFORE IT IS LOCKED, never the other way round, and that order is what removes a deadlock rather than
     * retrying it. The first version read the (possibly absent) row under `FOR UPDATE` and inserted it if the read found nothing.
     * At REPEATABLE READ -- the server default -- a locking read of an ABSENT unique key takes a GAP lock, and a gap lock covers the
     * whole range between two neighbouring keys, so two writers whose keys fall in the same gap both pass the read and then each waits
     * for the other's gap lock to be released before it can insert: `1213 Deadlock found`, one request rolled back and lost. It is not
     * limited to two writers for the SAME contact: measured on MariaDB 10.11, eight processes writing 200 DIFFERENT first-ever contacts
     * lost three of them on every run. A retry absorbs it; it does not remove it.
     *
     * `INSERT ... ON DUPLICATE KEY UPDATE` (Laravel's `upsert`) takes no gap lock: a new contact's row is inserted and X-locked by this
     * transaction, and an existing one is X-locked on the duplicate record (the update list is a no-op, `store_id` to itself, and
     * above all does NOT include `status`, or a racing writer's decision would be reset). The `SELECT ... FOR UPDATE` that follows then
     * finds a row that exists, so it takes a record lock and no gap. Two writers for one contact queue on that record lock; writers for
     * different contacts never conflict. Neither the deadlock retry on the transaction nor the unique-key handling the first version
     * needed for READ COMMITTED is load-bearing any more: both are kept as seatbelts, and the script that measured the problem passes
     * with the retry removed.
     *
     * @param  array{store_id: int, channel: string, purpose: string, address_hash: string}  $key
     */
    private function lockProjection(array $key): MarketingContactState
    {
        MarketingContactState::query()->upsert(
            [$key + ['status' => ConsentState::None->value, 'last_event_id' => 0, 'created_at' => now()]],
            ['store_id', 'channel', 'purpose', 'address_hash'],
            ['store_id'],
        );

        return MarketingContactState::query()->where($key)->lockForUpdate()->firstOrFail();
    }

    /**
     * EVIDENCE MUST NEVER BE THE REASON A WITHDRAWAL IS NOT RECORDED. The column is JSON and the model casts an array
     * with a plain `json_encode`, which THROWS on a byte sequence that is not valid UTF-8 -- and the evidence for an
     * unsubscribe is, by design, the redeeming request's own IP and User-Agent, the least trustworthy bytes in the
     * system. A scanner or a hostile client that sends one bad byte would otherwise turn an unsubscribe into a 500 and
     * leave the person `granted`.
     *
     * So the value is made encodable BEFORE it is encoded, by construction rather than by catching a failure: only strings,
     * integers, booleans, finite floats, null and arrays of those survive. Invalid UTF-8 is substituted (U+FFFD); anything
     * else (an object, a resource, NAN, a structure deeper than {@see self::MAX_EVIDENCE_DEPTH}) becomes null and the record
     * carries a `_note` saying so; an oversized payload is replaced by a marker with its size. Nothing is dropped without a
     * note and nothing here can throw.
     *
     * @param  array<array-key, mixed>  $evidence
     * @return array<array-key, mixed>|null
     */
    private static function evidenceForStorage(array $evidence): ?array
    {
        if ($evidence === []) {
            return null;
        }

        $altered = false;
        $clean = self::encodable($evidence, self::MAX_EVIDENCE_DEPTH, $altered);
        $bytes = strlen((string) json_encode($clean));

        if ($bytes > self::MAX_EVIDENCE_BYTES) {
            return ['_note' => 'evidence exceeded '.self::MAX_EVIDENCE_BYTES.' bytes and was not kept', '_bytes' => $bytes];
        }

        if ($altered) {
            $clean['_note'] = 'part of the evidence could not be kept and was replaced by null';
        }

        return $clean;
    }

    /** @param  bool  $altered  set when something had to be replaced by null (a substituted byte is not an alteration worth a note) */
    private static function encodable(mixed $value, int $depth, bool &$altered): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value) => $value,
            is_float($value) => is_finite($value) ? $value : self::replaced($altered),
            is_string($value) => self::utf8($value),
            is_array($value) && $depth > 0 => self::encodableArray($value, $depth, $altered),
            default => self::replaced($altered),
        };
    }

    /** @param  array<array-key, mixed>  $value */
    private static function encodableArray(array $value, int $depth, bool &$altered): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            $out[is_int($key) ? $key : self::utf8((string) $key)] = self::encodable($item, $depth - 1, $altered);
        }

        return $out;
    }

    private static function replaced(bool &$altered): mixed
    {
        $altered = true;

        return null;
    }

    private static function utf8(string $text): string
    {
        // `json_encode` with SUBSTITUTE cannot fail on a string; decoding it gives the same text with U+FFFD for each bad byte.
        return (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }
}
