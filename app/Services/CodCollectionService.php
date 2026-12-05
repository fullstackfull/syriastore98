<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A VERIFIED CASH COLLECTION EVENT -- the only thing that settles a COD order.
 * ===========================================================================
 *
 * OWNER DECISION, 2026-10-24, FINAL:
 *
 *     "Withdraw the Delivered-based COD payment/settlement trigger now. Delivered must never, by
 *      itself, mark COD as Paid or credit a merchant wallet. Require a separate verified cash
 *      collection event, recording the collector (merchant, courier or delivery company),
 *      collection amount, time and supporting evidence. Keep order delivery reporting separate
 *      from cash collection and financial settlement reporting. Preserve historical records and
 *      avoid destructive migration. Implement the safe state transitions and required tests now;
 *      any schema-dependent accounting functionality remains gated on GATE F."
 *
 * This class is the "separate verified cash collection event". It is the seam, and the seam is
 * what the decision asks for NOW; the persistence behind it is schema-dependent and therefore
 * waits for GATE F, which is the other half of the same sentence.
 *
 * ===========================================================================================
 *  WHY A SERVICE THAT CANNOT YET WRITE ANYTHING IS THE RIGHT THING TO BUILD
 * ===========================================================================================
 *
 * The alternative was to withdraw the Delivered trigger and stop -- leaving COD with no route to
 * Paid except a merchant flipping a dropdown, and no definition anywhere of what a collection IS.
 * That would make the next person to implement this invent the four fields again, probably
 * differently, and probably inside whatever controller happened to need them. The decision names
 * those four fields precisely; they belong in one place, with the rules that make an event
 * VERIFIED rather than merely recorded.
 *
 * So: the shape is defined and enforced here, `record()` refuses loudly while the table is
 * absent, and `verifiedCollectionFor()` answers null. Nothing silently half-works.
 *
 * ===========================================================================================
 *  WHAT MAKES AN EVENT *VERIFIED* RATHER THAN MERELY WRITTEN
 * ===========================================================================================
 *
 * All four of the owner's fields, each refused when missing rather than defaulted:
 *
 *   collector_type   one of COLLECTOR_TYPES -- merchant, courier, delivery_company. Not free text:
 *                    "who collected" is a question with three answers in this product, and an
 *                    unrecognised fourth is a mistake, not a new kind of collector.
 *   collector_id     WHICH merchant, courier or company. A type without an id names nobody and
 *                    cannot support the collector-liability distinction the decision asks to keep.
 *   amount           strictly positive. Zero is not a collection.
 *   collected_at     when the cash changed hands -- NOT when the row was written. They differ, and
 *                    reconciliation keys on the former.
 *   evidence         the supporting evidence, non-empty. What counts as sufficient is the owner's
 *                    to define per store; that it EXISTS is enforced here.
 *
 * `recorded_by` is captured separately from `collector_id` on purpose: the person who enters the
 * event into the system is often not the person who took the money, and collapsing them destroys
 * exactly the collector-liability trail the decision asks to preserve.
 *
 * ===========================================================================================
 *  WHAT THIS CLASS DELIBERATELY DOES NOT DO
 * ===========================================================================================
 *
 * IT DOES NOT CREDIT A WALLET. It records that cash was collected; `OrderFinancialService` decides
 * what that means for a merchant's balance, and that service's tables are themselves behind
 * GATE F. The decision asks for delivery, collection and settlement to stay SEPARATE, and three
 * separate things are three separate classes.
 *
 * IT DOES NOT TOUCH HISTORICAL ROWS. "Preserve historical records and avoid destructive
 * migration": existing COD orders already marked Paid under the withdrawn trigger keep that
 * status. They are not re-opened, not reversed and not back-filled with invented events. The
 * draft migration creates a table and alters nothing.
 */
class CodCollectionService
{
    /**
     * The table this writes. **Declared by `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php` since `P04-COD-01`, 2026-12-04** --
     * this line said "Declared by NO migration" until that promotion, and the superseded draft is
     * parked under `_gate_f_pending/` for history only. `isAvailable()` still asks the SCHEMA and
     * not the migration file, because an unmigrated environment is production's real state until
     * the owner runs it: *"No production execution is authorized."*
     *
     * AND THE TWO `DB::table()` CALLS BELOW SPELL IT OUT AS A LITERAL RATHER THAN USING THIS
     * CONSTANT, WHICH IS DELIBERATE DUPLICATION. `RawQueryTenancyInventoryTest`'s per-table
     * exposure ratchet -- the one its own docblock calls "the ratchet that matters", because it
     * fails when a table's unscoped-query count goes UP -- matches
     * `/DB::table\s*\(\s*['"]([a-zA-Z0-9_]+)['"]/`. It can only see a QUOTED LITERAL. Written
     * as `DB::table(self::TABLE)` these two statements were invisible to it: the per-directory
     * COUNT moved from 143 to 145 and the per-table exposure map did not gain a row at all, so a
     * later change dropping the `store_id` predicate would have raised no alarm anywhere.
     *
     * Being legible to the tenancy ratchet is worth more than not repeating a string. The
     * constant stays for `Schema::hasTable()` and as the public name other code and the tests
     * refer to, and `test_the_table_constant_and_the_literals_agree` pins the two together so
     * they cannot drift.
     */
    public const TABLE = 'cod_collection_events';

    /** True only where a row really exists for THIS order in THIS store -- see writeFailureMessage(). */
    public const MESSAGE_ALREADY_RECORDED = 'This order already has a recorded cash collection.';

    /**
     * THE HONEST ALTERNATIVE. It does not guess at the cause, because the door cannot know it --
     * the insert threw and `record()` logged the identifiers. What it must not do is name a cause
     * that is false, so it names the ACT that failed and leaves the merchant still chasing the
     * cash rather than believing it is accounted for.
     */
    public const MESSAGE_WRITE_FAILED = 'The cash collection could not be recorded. Nothing has been saved for this order, so the collection is still outstanding.';

    /** Who may have taken the cash. The decision names exactly these three. */
    public const COLLECTOR_TYPES = ['merchant', 'courier', 'delivery_company'];

    /**
     * WHICH KIND OF PRINCIPAL ENTERED THE EVENT -- `J270`, owner ruling 2026-12-03.
     *
     * =============================================================================================
     *  WHY A STORED KIND AND NOT A DERIVATION, WITH THE MEASUREMENT THAT DECIDES IT
     * =============================================================================================
     *
     * The ruling requires a courier collection to be *"confirmation attributable to the
     * authenticated and authorized courier actually assigned to the order"*. `recorded_by` alone
     * cannot carry that, because it is a BARE ID and the two id spaces COLLIDE: a courier is a
     * `delivery_boys` row and every other principal is a `users` row, so `recorded_by = 7` names
     * two different people depending on which door wrote it.
     *
     * THAT COLLISION IS NOT HYPOTHETICAL IN THIS CODEBASE. `OrderController`'s assignment door
     * carries the note that a limb comparing `$order->deliveryboy_id` to `$actor->id` was wrong
     * because `users.id` collided with an order's `deliveryboy_id`. So deriving the recorder's kind
     * from `collector_id === recorded_by` would let a merchant whose `users.id` happens to equal
     * the order's `deliveryboy_id` self-attest a courier confirmation -- precisely the
     * collector-type substitution the ruling says to prevent.
     *
     * THE SHAPE IS THE ONE THIS SCHEMA ALREADY USES FOR THE SAME QUESTION, not a new invention:
     * `marketing_consent_events` carries `actor_type` beside `actor_id` for exactly this reason
     * ({@see \App\Services\Marketing\ConsentLedger}), and the draft's column is sized the same way.
     *
     * `'user'` COVERS MERCHANT, STAFF AND THE PLATFORM OPERATOR deliberately. The distinction this
     * value exists to make is *panel principal vs the courier themselves*; WHICH panel principal is
     * already in `recorded_by`, and `OrderPolicy::recordCashCollection()` is what decides whether
     * they may act on the order at all. A third value would be a second copy of that question.
     */
    public const RECORDER_TYPES = ['user', 'deliveryboy'];

    /**
     * THE COLLECTOR TYPES A CALLER CAN PUT ON AN EVENT BY ASKING. `J410` limb 2.
     *
     * MEASURED, NOT ASSUMED, AND THE TWO DOORS DIFFER. `CodCollectionController::store()` passes
     * `$validated['collector_type']` through, so a merchant may label their event with ANY of
     * {@see self::COLLECTOR_TYPES}. `Api\CodCourierConfirmationController::confirm()` writes the
     * literal `'courier'` and reads no type from its caller. So the self-selectable set is the
     * whole vocabulary, and it is stated as its own constant rather than as "all of them" because
     * the day a door is narrowed, THIS is the list that should shrink -- and the asymmetry guard
     * below gets weaker automatically and correctly when it does.
     *
     * WHY THIS IS NOT A DEFECT ON ITS OWN. A merchant recording that a COURIER took the cash is a
     * workflow the owner's ruling keeps open (*"An unconfirmed collection may remain pending"*),
     * so the door cannot force the type to `merchant`. What the type must not do is let the caller
     * pick a WEAKER evidence rule, and **as of 2026-12-04 it cannot**: this constant is the set
     * {@see \App\Services\CodSettlementRule::evidencePolicySubjects()} judges any caller-chosen
     * label against, so every label gets the same policy. **THIS PARAGRAPH NAMED
     * `CodSettlementRule::evidencePolicyAsymmetry()` AS THE THING THAT PREVENTED IT, AND THAT WAS A
     * DOCBLOCK ASSERTING A PROTECTION IT DID NOT HAVE** -- that method only REPORTS a lopsided
     * configuration and fails the build on it, which says nothing about a row already written under
     * a configuration that has since changed. It remains as the hygiene signal; the rule is in the
     * money path.
     *
     * @see \App\Services\CodSettlementRule::collectorAuthorityRefusal() for the AUTHORITY half,
     *      which option D closed: naming a type cannot grant that type's authority.
     */
    public const SELF_SELECTABLE_COLLECTOR_TYPES = self::COLLECTOR_TYPES;

    /**
     * THE (recorder kind => collector type) PAIRS THIS PLATFORM *DERIVES*. `J410` limb 2, owner
     * ruling 2026-12-04: *"Collector identity and type must be derived from authoritative
     * authenticated identity, assignment and authorized collection context. Caller-selected
     * strings must not determine which security or evidence policy applies."*
     *
     * WHY A PAIR AND NOT A RECORDER KIND. `recorded_by_type` identifies the DOOR -- neither writer
     * takes it from its caller and `CodCollectorAuthorityTest` asserts that on the source -- and
     * the door is what decides whether the collector type was asked for or written as a literal.
     * `Api\CodCourierConfirmationController::confirm()` writes `('deliveryboy', 'courier')` and
     * reads neither from its caller; `CodCollectionController::store()` writes `'user'` and takes
     * the TYPE from the request. So the pair, and not either half alone, is the fact.
     *
     * ENUMERATED, NOT INFERRED, which is this file's own discipline three methods down
     * ({@see self::collectorDoesNotBelongToThisStore()}, *"the safe set is the thing to
     * enumerate"*) and CLAUDE.md's twice over. Anything outside this map is CLAIMED, so a door
     * added later that reads a type from its caller is judged by the strictest rule until somebody
     * adds its pair here deliberately -- the failure direction that costs a lopsided policy rather
     * than a wallet.
     *
     * NOT A SECOND COPY OF THE AUTHORITY RULE. Whether a courier's confirmation is *authoritative*
     * also needs the ORDER's assignment and the collector id, and that stays in
     * {@see \App\Services\CodSettlementRule::collectorAuthorityRefusal()}. This map answers only
     * the narrower question "did the caller choose this label", which no order can answer.
     */
    public const DERIVED_COLLECTOR_TYPE_BY_RECORDER = ['deliveryboy' => 'courier'];

    /**
     * Was this event's collector type written by the platform rather than chosen by the caller?
     *
     * Accepts the array shape the write doors build and the row shape the settlement read holds,
     * because the same question is asked on both sides and a second overload would be a second
     * definition. Unknown or absent values answer **false**, i.e. "claimed", which is the
     * fail-closed direction: an event whose provenance cannot be established is judged by the
     * strictest rule rather than by the cell its own label names.
     *
     * @param  object|array  $event
     */
    public static function collectorTypeWasDerived($event): bool
    {
        $recorder = strtolower(trim((string) (
            is_array($event) ? ($event['recorded_by_type'] ?? '') : ($event->recorded_by_type ?? '')
        )));

        $type = strtolower(trim((string) (
            is_array($event) ? ($event['collector_type'] ?? '') : ($event->collector_type ?? '')
        )));

        if ($recorder === '' || $type === '') {
            return false;
        }

        return (self::DERIVED_COLLECTOR_TYPE_BY_RECORDER[$recorder] ?? null) === $type;
    }

    /** Money comparison tolerance, matching PaymentVerificationService::codMayBeSettled(). */
    private const AMOUNT_TOLERANCE = 0.005;

    /**
     * THE RANGE THE DRAFT'S `collected_at` COLUMN CAN ACTUALLY HOLD. `J57`.
     *
     * A MySQL `timestamp` spans 1970-01-01 00:00:01 .. 2038-01-19 03:14:07 UTC, which is the whole
     * of the finding these two constants close: `strtotime()` bounds the FORMAT and said nothing
     * about the RANGE, so `1900-01-01` parsed (to -2208988800, not `false`), was written, and under
     * production's `strict => false` connection COERCED to a zero date rather than failing the
     * insert -- "a collection that happened at no time", in the one field this class's own comment
     * says reconciliation keys on. A far-future value does the same at the other end.
     *
     * SQLite HAS NO SUCH RANGE, so the engine half of this is invisible to the suite: that is
     * `tests/Support/Security/bin/verify-cod-collected-at-range-on-mysql.php`, and the rule half is
     * `Tests\Unit\Commerce\CodCollectionEventRulesTest`. The `P01-SEC-13` class exactly.
     *
     * JUDGED AS A UNIX TIMESTAMP, because that is what the engine's limit really is -- and the
     * conversion from the merchant's wall-clock string to that timestamp reads **the application's
     * timezone**, which is a SETTING and not a fact.
     *
     * **THIS PARAGRAPH SAID *"the application's timezone is UTC (`config/app.php`), so the two
     * agree"*, AND THAT IS TRUE OF THE DEFAULT RATHER THAN OF THE SETTING** -- refused by an
     * independent review. `config('app.timezone')` is `env('APP_TIMEZONE', 'UTC')`, so the two
     * agree on every deployment that leaves it alone, which is every deployment today and the
     * shipped `.env.example`. On one that does not:
     *
     *   - EAST of UTC the bound is CONSERVATIVE at the bottom -- it refuses a band of instants the
     *     column could have held -- and SHORT at the top, admitting a band the column cannot hold,
     *     which is the coercion this rule exists to stop, re-opened by the offset.
     *   - WEST of UTC the two swap ends.
     *
     * The band is the size of the offset, so what it costs is hours at a 1970/2038 edge and
     * nothing at all for a real collection. It is INERT while `APP_TIMEZONE` is UTC, there is no
     * table to write to yet, and compensating for the offset here would be a behaviour change on a
     * money path for a column that does not exist -- so it is DISCLOSED and carried as a residual
     * of `GAP-1260` rather than taken. **Whoever sets a non-UTC `APP_TIMEZONE`, or promotes the
     * draft, re-decides it** -- and note that the connection's own `time_zone` is the other half of
     * the same question and is not set by `config/database.php`.
     *
     * BOTH INSTRUMENTS NOW BUILD THEIR BOUNDARY STRINGS FROM THESE CONSTANTS instead of typing
     * `'1970-01-01 00:00:01'`, because a typed literal made each of them report a red against
     * CORRECT behaviour under a non-UTC setting -- measured in three timezones, the date-dependent
     * harness class CLAUDE.md §3 records. See `Tests\Unit\Commerce\CodCollectionEventRulesTest` and
     * `tests/Support/Security/bin/verify-cod-collected-at-range-on-mysql.php`.
     */
    public const COLLECTED_AT_EARLIEST = 1;             // 1970-01-01 00:00:01 UTC
    public const COLLECTED_AT_LATEST = 2147483647;      // 2038-01-19 03:14:07 UTC

    /** Is the schema-dependent half available? Everything else keys on this. */
    public function isAvailable(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $e) {
            // A connection that cannot answer is not an invitation to assume yes.
            return false;
        }
    }

    /**
     * Validate an event WITHOUT persisting it. Returns the reason it is not verifiable, or null.
     *
     * Separated from record() so the rules can be asserted, and asserted NOW, without a table --
     * which is what lets the required tests exist before GATE F rather than after.
     */
    public function rejectionReason(array $event): ?string
    {
        $type = strtolower(trim((string) ($event['collector_type'] ?? '')));

        if (!in_array($type, self::COLLECTOR_TYPES, true)) {
            return 'collector_type must be one of: ' . implode(', ', self::COLLECTOR_TYPES);
        }

        if (filter_var($event['collector_id'] ?? null, FILTER_VALIDATE_INT) === false
            || (int) $event['collector_id'] <= 0) {
            return 'collector_id must identify WHICH ' . $type . ' collected the cash';
        }

        if (!is_numeric($event['amount'] ?? null) || (float) $event['amount'] <= 0.0) {
            return 'amount must be a positive number; zero is not a collection';
        }

        $collectedAt = is_scalar($event['collected_at'] ?? null) ? trim((string) $event['collected_at']) : '';

        if ($collectedAt === '') {
            return 'collected_at must record WHEN the cash changed hands, not when this row was written';
        }

        /*
         * AND IT MUST BE A TIME. `J57`.
         *
         * The non-empty check above is all this method had, and the draft column is a `timestamp`.
         * Under production's `strict => false` MySQL connection an unparseable string does not
         * fail the insert -- it coerces, and a zero date is a collection that happened at no time,
         * which is the one field reconciliation keys on. SQLite's affinity hides that entirely,
         * which is the class of defect `P01-SEC-13` survived on. Judged here rather than with a
         * `date` rule in the door, so the event's rules stay in ONE place and the refusal names
         * the field.
         */
        $collectedAtTimestamp = strtotime($collectedAt);

        if ($collectedAtTimestamp === false) {
            return 'collected_at must be a date and time that can be read; "' . $collectedAt . '" cannot';
        }

        /*
         * AND IT MUST BE A TIME THE COLUMN CAN HOLD. `J57`, second half.
         *
         * The check above bounds the FORMAT and said nothing about the RANGE -- see
         * {@see self::COLLECTED_AT_EARLIEST} for the measurement. The refusal is kept SEPARATE from
         * the unreadable-value one above, and deliberately: a mutant that changes WHICH rule
         * refuses rather than whether is invisible to a test that reads only the status, which is
         * the skill's fourteenth way a test passes for the wrong reason.
         */
        if ($collectedAtTimestamp < self::COLLECTED_AT_EARLIEST
            || $collectedAtTimestamp > self::COLLECTED_AT_LATEST) {
            return 'collected_at "' . $collectedAt . '" is outside the range this record can hold '
                . '(' . date('Y-m-d H:i:s', self::COLLECTED_AT_EARLIEST) . ' to '
                . date('Y-m-d H:i:s', self::COLLECTED_AT_LATEST) . ')';
        }

        $evidence = trim((string) ($event['evidence'] ?? ''));

        if ($evidence === '') {
            return 'evidence must be present; what counts as sufficient is the store owner\'s to define';
        }

        /*
         * AND IT MUST CARRY A *TRACEABLE REFERENCE*, NOT ARBITRARY TEXT. OWNER RULING `J270`,
         * 2026-12-03: *"Do not treat arbitrary non-empty text as sufficient proof of settlement."*
         *
         * THE FLOOR IS ASKED AT THE WRITE DOOR AND NOT ONLY AT THE SETTLEMENT READ, AND THE REASON
         * IS THIS TABLE'S UNIQUE INDEX. The draft schema carries `unique('order_id')` -- one event
         * per order, deliberately, because a second event is either a duplicate or a partial
         * collection and partial collection is a concept this product does not have. So an event
         * written with untraceable evidence would not merely fail to settle: it OCCUPIES the
         * order's one slot, and the merchant could never record the real reference afterwards.
         * Refusing it here, in a sentence naming what is wanted, is the only shape in which the
         * merchant can fix their own entry. It is judged at the settlement read as well --
         * {@see \App\Services\CodSettlementRule::evidenceCarriesATraceableReference()} -- because
         * the two CAN disagree: a store's floor may be raised after a row was written, and that row
         * must then stop settling. That is the same reason `CodEvidenceDecisionTest` gives for the
         * kinds check living on both sides.
         *
         * WHAT THE FLOOR IS AND IS NOT: see `config/cod.php`'s own comment at
         * `evidence_reference_digits`, which records why the default is 1, why a digit run invents
         * no provider format, and -- stated there rather than implied -- that a digit run is not
         * proof. The controls that bear the money are the attribution rule and the kinds list.
         *
         * THE REFUSAL ECHOES AT MOST 60 CHARACTERS of what was typed. The field accepts 16,000, and
         * a sentence that quotes all of them back is not a message a merchant can read.
         */
        /*
         * AND THE FLOOR IS THE ONE THE SETTLEMENT READ WILL APPLY, NOT THE ONE THIS EVENT'S OWN
         * LABEL NAMES -- `J410` limb 2, owner ruling 2026-12-04. {@see
         * \App\Services\CodSettlementRule::governingReferenceDigits()} is the single definition:
         * for a claimed type it is the strictest floor among the types the caller could have
         * claimed, and for a derived one it is that collector's own cell.
         *
         * BOTH DOORS MUST READ THE SAME NUMBER, and that is this call rather than a copy. If this
         * door read the CLAIMED cell while the settlement read used the strictest, a merchant could
         * write a row that passes here and can never settle -- and the unique index above means
         * they could never replace it either. The refusal sentence quotes the number it actually
         * applied for the same reason.
         */
        $digits = CodSettlementRule::governingReferenceDigits($event);

        if ($digits > 0 && preg_match('/[0-9]{' . $digits . ',}/', $evidence) !== 1) {
            return sprintf(
                'evidence must carry a traceable reference -- at least %d consecutive digit%s, such '
                . 'as a receipt, waybill or signature number. "%s" is text a later reader cannot '
                . 'look anything up with.',
                $digits,
                $digits === 1 ? '' : 's',
                mb_strimwidth($evidence, 0, 60, '...')
            );
        }

        /*
         * AND THE RECORDER'S KIND MUST BE PRESENT AND KNOWN -- `J270`.
         *
         * REQUIRED, NOT OPTIONAL, AND A DRAFT OF THIS RULE HAD IT THE OTHER WAY ROUND. That draft
         * argued absence was safe because `collectorAuthorityRefusal()` treats an absent kind as
         * establishing nothing, so such an event "records and never settles". True, and the wrong
         * trade: combined with the unique index above, an event with no recorder kind takes the
         * order's one slot and can NEVER settle, so a caller that forgets the field silently
         * destroys that order's only chance of a settled collection. Required turns that into a
         * sentence naming the field, which the caller can act on.
         *
         * THERE IS ALSO NOTHING TO BE PERMISSIVE FOR. The table is a GATE F draft and exists in no
         * environment, so there is no historical population; and both writers in this codebase set
         * the value as a LITERAL -- `CodCollectionController` writes `'user'`,
         * `Api\CodCourierConfirmationController` writes `'deliveryboy'`. A default here would be a
         * settlement decision wearing a default's clothes: `'user'` would hand a courier the
         * merchant path and `'deliveryboy'` would hand a merchant the courier path, and both are
         * the substitution the ruling forbids.
         */
        $recorderType = strtolower(trim((string) ($event['recorded_by_type'] ?? '')));

        if (! in_array($recorderType, self::RECORDER_TYPES, true)) {
            return 'recorded_by_type must say what kind of principal entered this event, and be one '
                . 'of: ' . implode(', ', self::RECORDER_TYPES);
        }

        /*
         * AND THE RECORDER'S ID, WHICH THE KIND ALONE DOES NOT CARRY. `J270`; added 2026-12-04 when
         * the table was promoted and the column became `NOT NULL`.
         *
         * THE GAP THIS CLOSES WAS IN THE *MERCHANT* ARM AND NOWHERE ELSE, which is why reading the
         * rules together found it and reading either alone did not.
         * `CodSettlementRule::collectorAuthorityRefusal()` requires `recorded_by > 0` on the COURIER
         * arm -- it has to, because a courier confirmation is defined as the collector confirming
         * their own collection, so the id is compared. The merchant arm asks only whether a PANEL
         * principal entered the event, i.e. the KIND. So an event with `recorded_by_type = 'user'`
         * and no recorder id satisfied every rule and settled with **nobody named** -- in the
         * collector-liability trail the 2026-10-24 decision exists to preserve.
         *
         * NOT REACHABLE THROUGH EITHER SHIPPED DOOR, and that is stated rather than left for a
         * reader to assume a hole was live: `CodCollectionController::store()` is behind `auth` and
         * writes `auth()->id()`, and `Api\CodCourierConfirmationController::confirm()` writes the
         * courier's own id. `record()`'s own fallback (`$event['recorded_by'] ?? auth('web')->id()
         * ?: null`) is what could produce it, from a context with no web session. So this is a
         * LATENT defect, closed at the rule and at the schema together.
         *
         * REQUIRED RATHER THAN DEFAULTED, for the reason the kind above gives: the unique index
         * means an unattributable event occupies the order's one slot for ever, so a sentence
         * naming the field is the only shape in which the caller can fix it. And a default would be
         * worse here than for the kind -- there is no id that could stand in for "whoever did this".
         */
        $recordedBy = (int) ($event['recorded_by'] ?? 0);

        if ($recordedBy <= 0) {
            return 'recorded_by must name the principal who entered this event; a collection '
                . 'attributable to nobody is not evidence that cash was collected';
        }

        return null;
    }

    /**
     * WHY THIS EVENT MAY NOT BE RECORDED AGAINST THIS ORDER, or null when it may. `J57`.
     *
     * SPLIT OUT OF `record()` SO THE RECORDING DOOR CAN SHOW THE MERCHANT THE REASON. That is not
     * cosmetic: `record()` answered a bare `false` for five different refusals, so a merchant whose
     * event was rejected could not tell a short collection from a missing signature, and neither
     * could a test -- the skill's fourteenth way a test passes for the wrong reason is a refusal
     * asserted without its reason, and a mutant that changes WHICH rule refuses is invisible to it.
     *
     * THE AVAILABILITY OF THE TABLE IS DELIBERATELY NOT ASKED HERE. It is an OPERATOR condition and
     * not a property of the event, the door reports it in its own sentence naming GATE F, and
     * `record()` still asks it separately with its own `critical` log. Folding it in would make
     * "your evidence is wrong" and "this platform cannot store anything yet" the same answer.
     *
     * @param  \App\Models\Order|object  $order
     */
    public function refusalFor($order, array $event): ?string
    {
        /*
         * A COLLECTION IS ONLY MEANINGFUL FOR CASH ON DELIVERY, and this check was missing.
         *
         * The owner's decision of 2026-10-24 is about COD; an event recorded against a card order
         * would assert that cash changed hands when the gateway already holds the money, and
         * `CodSettlementRule` would then read it as settling evidence. Asked through
         * `PaymentVerificationService::isCashOnDelivery()` so every spelling the platform
         * recognises is covered and this is not a fourth place that decides what COD means.
         */
        $paymentType = $order->payment_type ?? null;

        if (! app(PaymentVerificationService::class)->isCashOnDelivery(
            $paymentType === null ? null : (string) $paymentType
        )) {
            return 'payment_type is not cash on delivery, so there is no cash collection to record';
        }

        $reason = $this->rejectionReason($event);

        if ($reason !== null) {
            return $reason;
        }

        $unresolved = $this->collectorDoesNotBelongToThisStore(
            strtolower(trim((string) $event['collector_type'])),
            (int) $event['collector_id'],
            $order->store_id ?? null
        );

        if ($unresolved !== null) {
            return $unresolved;
        }

        // The amount must settle what is owed. A short collection is a PARTIAL collection, which is
        // a different record this product does not yet have, and must not be written as if it were
        // a full one.
        $owed = (float) ($order->final_price ?? 0);

        if (abs((float) $event['amount'] - $owed) > self::AMOUNT_TOLERANCE) {
            return sprintf(
                'amount %.2f does not settle the order total %.2f; a partial collection is a '
                . 'different record this product does not have',
                (float) $event['amount'],
                $owed
            );
        }

        return null;
    }

    /**
     * WHY THIS COLLECTOR ID DOES NOT NAME A COLLECTOR OF THIS ORDER'S STORE, or null when it does.
     * `J57`.
     *
     * =============================================================================================
     *  THE RULE THE DRAFT MIGRATION ALREADY CLAIMED EXISTED
     * =============================================================================================
     * The draft's own prose said, of `collector_id`: *"Deliberately NOT a foreign key: the three
     * collector types live in three different tables (`users`, `delivery_boys`, and a
     * delivery-company table that does not exist yet), so a single FK cannot express it. **The
     * integrity rule is enforced in the service.**"* **There was no such rule.** `rejectionReason()`
     * checked membership in `COLLECTOR_TYPES` and a positive integer, and nothing resolved the id
     * against any table or against the order's store -- so a merchant recording a collection named
     * a courier who does not exist, or another store's, and the collector-liability trail the
     * owner's 2026-10-24 decision asks to preserve recorded a fiction. The draft's sentence is
     * corrected in the same change, in both directions.
     *
     * =============================================================================================
     *  THIS IS EXISTENCE AND TENANCY. AUTHORISATION IS `J270`, NOW ANSWERED, AND STILL NOT HERE
     * =============================================================================================
     * Two different questions hid behind one omission:
     *
     *   - *May a merchant self-attest a COURIER's collection?* Authorisation, deferred to owner
     *     question `J270` and ANSWERED on 2026-12-03. Still permitted here, and that is the
     *     ruling's own shape rather than a leftover: such an event RECORDS and does not SETTLE
     *     (*"An unconfirmed collection may remain pending, but must not be represented as
     *     settled"*), so the refusal lives at the settlement read in
     *     {@see \App\Services\CodSettlementRule::collectorAuthorityRefusal()}. Refusing it HERE
     *     would destroy the collector-liability trail the 2026-10-24 decision asks to preserve.
     *   - *Does the id name a real collector in THIS order's store?* Existence and tenancy, settled
     *     by no decision and answerable without one. That is this method.
     *
     * AND THE SECOND HALF OF `J270` WAS SHARPER THAN THE FIRST, AND IS THE HALF THE RULING
     * ANSWERED. `CodSettlementRule::evidenceIsAuthoritative()` selects the governing evidence rule
     * with `config('cod.authoritative_evidence.' . $collectorType)`, and `$collectorType` came off
     * the REQUEST -- so a merchant recording `collector_type=merchant` would escape a filled
     * `courier` cell on their own event. That was opened as `J410`, the second limb, with four
     * options measured in `docs/development/phase-4/PHASE-04-J410-COD-COLLECTOR-SUBJECT.md`.
     *
     * THE OWNER APPROVED **OPTION D** ON 2026-12-03: *"identity derived from authoritative order
     * assignment, authenticated identity and authorized collection context. Never trust a
     * caller-selected collector type as authority."* The type is still written from the request on
     * THIS door -- it has to be, since a merchant reporting a courier's collection must be able to
     * say so -- but it no longer confers authority: `collectorAuthorityRefusal()` reads the STORED
     * type and asks the ORDER who the assigned courier is, and
     * {@see \App\Http\Controllers\Api\CodCourierConfirmationController} takes no type from its
     * caller at all. So the escape the paragraph above describes now reaches a pending event
     * instead of a settled one.
     *
     * =============================================================================================
     *  THE PREDICATE IS EXPLICIT, AND IT HAS TO BE
     * =============================================================================================
     * `DeliveryBoy` IS in `config/tenancy.php`'s `scoped_models` and its `StoreScope` really does
     * filter -- but the event is written through `DB::table()`, which no global scope can see, and
     * the scope resolves the tenant from the AMBIENT principal rather than from the order. For the
     * platform operator that is `MODE_SUPER_ADMIN` (no predicate at all) and for a merchant whose
     * `current_store` has moved it could be a different store entirely, so an ambient answer is the
     * wrong one in both directions. `withoutGlobalScopes()` plus an explicit `store_id` taken from
     * the POLICY-VOUCHED order is the only predicate that says what is meant: `$order->store_id` is
     * never request input, and CLAUDE.md records four separate defects produced by a tenant
     * predicate built from a caller-supplied `store_id`.
     *
     * **THIS SENTENCE USED TO END *"-- `OrderPolicy::recordCashCollection()` has already compared
     * it with the principal's own store"*, AND THAT IS NOT TRUE FOR EVERY PRINCIPAL.** Refused by
     * an independent review and measured in `OrderPolicy::allow()`: `isPlatformAdmin()` returns
     * `true` **before** `sameStore()` is reached -- it has to, because `isAbleTo()` alone refuses
     * the platform operator -- so for a `super admin` no comparison happens at all, by design and
     * matching the sibling order doors. What the policy guarantees is that the principal may act
     * on THIS order; it does not guarantee that a comparison was made. The predicate below is
     * unaffected, because its safety comes from WHERE the value is read -- the order row the policy
     * vouched for, never the request bag -- and not from a comparison. Only the premise a later
     * reader would have relied on was too strong, which is the same shape as the two docblocks
     * `GAP-1260` corrected: a comment asserting a protection is not the protection.
     * `CodSettlementWorkflowTest::test_the_platform_operator_records_against_the_orders_own_store`
     * is the case that measures the operator reaching this code with no store of their own.
     *
     * `created_by = 1` IS NOT A TENANT, which is why the staff limb is conditional. Every merchant
     * is created with `created_by = 1`, so a store whose owner is the platform operator would fan
     * `created_by = <owner>` out across the whole platform. `UserPolicy::tenantRootIsAMerchant()`
     * is the rule that closed exactly that as an account takeover, and it is asked here rather than
     * re-implemented; where it answers false only the store's own owner qualifies.
     *
     * `delivery_company` KEEPS THE POSITIVE-INTEGER CHECK AND NOTHING MORE, because there is no
     * table to resolve it against -- the draft says so in terms. Refusing it instead would remove
     * the only way to record a delivery company's collection at all, which is the
     * closure-by-disablement `J57` refused. Stated rather than silent, and pinned in both
     * directions by
     * `CodSettlementWorkflowTest::test_a_delivery_company_collector_is_still_only_a_positive_integer`,
     * which fails the day a `delivery_companies` table appears.
     *
     * @param  string  $type        one of COLLECTOR_TYPES, already normalised and validated
     * @param  int  $collectorId    already proved a positive integer by rejectionReason()
     * @param  mixed  $storeId      the ORDER's own store, which the policy has vouched for
     */
    private function collectorDoesNotBelongToThisStore(string $type, int $collectorId, $storeId): ?string
    {
        if ($storeId === null || (int) $storeId <= 0) {
            return 'collector_id cannot be checked because this order names no store';
        }

        if ($type === 'delivery_company') {
            // No table exists. See the docblock: declared, not silently skipped.
            return null;
        }

        if ($type === 'courier') {
            $exists = \App\Models\DeliveryBoy::withoutGlobalScopes()
                ->whereKey($collectorId)
                ->where('store_id', $storeId)
                ->exists();

            return $exists
                ? null
                : 'collector_id ' . $collectorId . ' is not a courier of the store this order belongs to';
        }

        /*
         * AND THE THREE ARMS ARE ENUMERATED RATHER THAN FALLEN THROUGH. `rejectionReason()` has
         * already refused any type outside `COLLECTOR_TYPES`, so a fourth value cannot arrive
         * today -- but a fall-through would silently treat a type ADDED to that constant tomorrow
         * as a `merchant`, and the safe set is the thing to enumerate. An unrecognised type is
         * refused by default and whoever adds the fourth collector has to say what resolves it.
         */
        if ($type !== 'merchant') {
            return 'collector_type ' . $type . ' has no rule for resolving a collector_id';
        }

        $ownerId = (int) (\App\Models\Store::withoutGlobalScopes()
            ->whereKey($storeId)
            ->value('created_by') ?? 0);

        if ($ownerId <= 0) {
            return 'collector_id cannot be checked because this order\'s store has no owner';
        }

        if ($collectorId === $ownerId) {
            return null;
        }

        /*
         * THE STAFF LIMB IS ASKED THROUGH `User::creatorId()` AND NOT THROUGH `created_by`, AND THE
         * FIRST DRAFT OF THIS METHOD GOT IT WRONG IN EXACTLY THE WAY CLAUDE.md WARNS ABOUT.
         *
         * `where('created_by', $ownerId)` reads plausibly and is a cross-tenant hole whenever
         * `$ownerId` is 1: EVERY merchant row is created with `created_by = 1`, so the predicate
         * matched every merchant on the platform as a "staff member" of the store owned by user 1.
         * Found by a red test, not by reading -- `test_a_merchant_collector_must_name_a_user_of_the
         * _orders_store` accepted another store's merchant, because under `RefreshDatabase` the
         * first fixture merchant IS user 1.
         *
         * `creatorId()` is the platform's ONE definition of "which tenant is this user rooted in":
         * `$this->id` for a type-`admin`/`super admin` row, `created_by` for everything else. So
         * another merchant answers with their OWN id and is refused however their `created_by`
         * reads, and a staff member answers with their employer's. Reused rather than re-expressed,
         * because a second copy of a tenant-root rule is a second thing to get wrong.
         *
         * AND THE `tenantRootIsAMerchant()` GUARD STAYS IN FRONT OF IT. Where the store's owner is
         * NOT a merchant root -- the platform operator's own store, or an owner who demoted their
         * own `type` -- `created_by = <that root>` is not a tenant at all, so only the owner
         * themselves qualifies. That is the rule `UserPolicy::sameTenant()` records as an
         * account-takeover when it was missing.
         */
        if (\App\Policies\UserPolicy::tenantRootIsAMerchant($ownerId)) {
            $candidate = \App\Models\User::withoutGlobalScopes()->whereKey($collectorId)->first();

            if ($candidate !== null && (int) $candidate->creatorId() === $ownerId) {
                return null;
            }
        }

        return 'collector_id ' . $collectorId . ' is not a merchant of the store this order belongs to';
    }

    /**
     * Record a verified collection against an order.
     *
     * Returns false and logs when it cannot -- never throws, because the caller is a merchant
     * workflow and a missing table is an operator problem rather than that merchant's.
     *
     * @param \App\Models\Order $order
     */
    public function record($order, array $event): bool
    {
        $reason = $this->refusalFor($order, $event);

        if ($reason !== null) {
            Log::warning('COD collection refused: the event is not verifiable', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'reason' => $reason,
            ]);

            return false;
        }

        if (!$this->isAvailable()) {
            Log::critical('COD collection cannot be recorded: cod_collection_events has no table', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                /*
                 * THE SENTENCE AN OPERATOR READS DURING AN INCIDENT, so it names the act that is
                 * actually outstanding. It said "promote the draft under _gate_f_pending/" until
                 * 2026-12-04; the migration exists now, so the remaining act is RUNNING it, and
                 * sending an operator to a parked draft would have them promote a superseded file
                 * alongside the real one.
                 */
                'gate' => 'the cod_collection_events migration has not been run in this environment'
                    . ' -- database/migrations/2026_12_04_000100_create_cod_collection_events_table.php',
            ]);

            return false;
        }

        /*
         * THE INSERT IS GUARDED BECAUSE THE SCHEMA HAS A UNIQUE INDEX ON `order_id`, AND THIS
         * METHOD'S OWN DOCBLOCK PROMISES IT NEVER THROWS. `J57`.
         *
         * One event per order is deliberate -- the draft says so in terms, because a second
         * collection against the same order is either a duplicate or a partial-collection record
         * and partial collection is a concept this product does not have. So a merchant recording
         * the same collection twice is an ORDINARY thing to do, and before this guard it was an
         * uncaught QueryException, i.e. HTTP 500 on a merchant workflow. The duplicate is refused
         * and logged, which is what "one event per order" should feel like.
         */
        try {
            DB::table('cod_collection_events')->insert([
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'collector_type' => strtolower(trim((string) $event['collector_type'])),
                'collector_id' => (int) $event['collector_id'],
                'amount' => (float) $event['amount'],
                /*
                 * NORMALISED, NOT PASSED THROUGH. `rejectionReason()` has already proved this
                 * parses; writing the parsed value means the `timestamp` column receives a real
                 * time whatever format the merchant typed, instead of relying on the engine to
                 * interpret it -- and the engines disagree.
                 */
                'collected_at' => date('Y-m-d H:i:s', (int) strtotime(trim((string) $event['collected_at']))),
                'evidence' => (string) $event['evidence'],
                'recorded_by' => $event['recorded_by'] ?? (auth('web')->id() ?: null),
                /*
                 * `J270`: WHICH KIND of principal that id belongs to, normalised the same way the
                 * collector type is. `rejectionReason()` has already proved it is one of
                 * `RECORDER_TYPES`, so there is no guess to make here and no default to fall back
                 * on -- see that rule for why a default would be a settlement decision.
                 */
                'recorded_by_type' => strtolower(trim((string) $event['recorded_by_type'])),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            /*
             * THE LOG SAYS WHAT HAPPENED, AND KEEPS THE LIKELY CAUSE AS A HYPOTHESIS.
             *
             * Until 2026-12-04 the `reason` key read *"one event per order is enforced by a unique
             * index; this order may already have a recorded collection"* -- unconditionally, for
             * every `\Throwable`. That is one inferred diagnosis standing in for the measured
             * symptom, which this repository has corrected elsewhere for the same reason: a lost
             * connection, a column the environment has not migrated, or a type the driver refuses
             * all arrive here, and every one of them was reported to the operator as a duplicate
             * collection. Someone reading the log would have gone looking for an event that does
             * not exist.
             *
             * `exception` and `message` are the measurement. `likely_cause` keeps the duplicate
             * hypothesis, which IS the common case (`cod_collection_events` carries
             * `unique('order_id')`), labelled as a guess rather than stated as the reason. The
             * message is included because the class alone does not distinguish a unique-constraint
             * violation from any other `QueryException`.
             */
            Log::warning('COD collection refused: the event could not be written', [
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'likely_cause' => 'one event per order is enforced by a unique index, so a second '
                    . 'collection on the same order lands here -- but any write failure does too; '
                    . 'read `exception` and `message` before concluding it is a duplicate',
            ]);

            return false;
        }

        return true;
    }

    /**
     * The verified collection for an order, or null.
     *
     * Null while the table is absent, which is what keeps
     * `PaymentVerificationService::codMayBeSettled()` refusing every COD order until GATE F.
     *
     * @param \App\Models\Order $order
     */
    /**
     * THE SENTENCE A DOOR SAYS WHEN `record()` RETURNED FALSE -- chosen by asking, not assumed.
     *
     * All three COD doors used to map EVERY failed write to *"This order already has a recorded
     * cash collection"*. That is the DESIGNED cause (the unique index on `order_id` is what makes
     * a replay a refusal rather than a second collection) but it is not the only one, and the
     * others are money paths: a merchant who reads it stops chasing cash that was never recorded.
     *
     * THE CASE THAT PROVES THE TWO ARE DIFFERENT, because it is not hypothetical: the unique index
     * is on `order_id` ALONE, while `verifiedCollectionForOrder()` reads `order_id` AND `store_id`
     * (see its docblock for why that predicate is not redundant). So an event row carrying this
     * order's id under ANOTHER store fails the insert while this store genuinely has no
     * collection -- and that is precisely the cross-store data fault the predicate exists to
     * catch. `CodCollectionApiDoorTest` drives it in both directions.
     *
     * ONE METHOD RATHER THAN THREE `if`s, because the three doors are an admin API handler, a
     * courier API handler and a web controller, and a message that must be true of a row in the
     * database is the kind of claim that goes stale in two of three copies. `J270`.
     */
    public function writeFailureMessage($order): string
    {
        return $this->verifiedCollectionFor($order) !== null
            ? self::MESSAGE_ALREADY_RECORDED
            : self::MESSAGE_WRITE_FAILED;
    }

    public function verifiedCollectionFor($order): ?object
    {
        if ($order === null) {
            return null;
        }

        return $this->verifiedCollectionForOrder((int) ($order->id ?? 0), $order->store_id ?? null);
    }

    /**
     * The same read, keyed on the two values rather than on a model. `J57`.
     *
     * WHY BOTH EXIST. The credit guard in `OrderFinancialService::markFinancialAsPaid()` runs
     * inside a transaction that has already read the financial row RAW, so it holds an `order_id`
     * and a `store_id` and no `Order` instance -- and loading one there would be an Eloquent read
     * of a `Cachable` model from inside the write that brought us there, which CLAUDE.md records as
     * three measured false readings. `verifiedCollectionFor()` keeps its model-shaped signature for
     * the callers that have a model, and delegates, so there is still exactly ONE query.
     *
     * AND THERE IS STILL EXACTLY ONE `DB::table()` SITE FOR THE READ, which matters beyond tidiness:
     * `RawQueryTenancyInventoryTest`'s per-table exposure ratchet counts quoted literals, so a
     * second copy of this statement would move its figures and a second place would have to carry
     * the `store_id` predicate correctly for ever.
     *
     * @param  int  $orderId
     * @param  mixed  $storeId  the order's own store, from the caller's authenticated context
     */
    public function verifiedCollectionForOrder(int $orderId, $storeId): ?object
    {
        if ($orderId <= 0 || $storeId === null || !$this->isAvailable()) {
            return null;
        }

        try {
            /*
             * THE store_id PREDICATE IS WRITTEN AT THE CALL SITE, and it has to be: a raw
             * `DB::table()` query is invisible to every Eloquent global scope, so there is no
             * other remedy. `RawQueryTenancyInventoryTest` exists to make exactly this omission
             * impossible to ship quietly, and it caught the first version of this method, which
             * keyed on `order_id` alone.
             *
             * `order_id` IS UNIQUE IN THE DRAFT SCHEMA, so the predicate looks redundant today.
             * It is not, for two reasons. The unique index is the first thing that has to change
             * when partial collection is designed -- the draft says so in terms -- and at that
             * moment a read keyed on order_id alone becomes ambiguous rather than wrong, which is
             * the harder kind of bug to notice. And an order whose store_id disagrees with the
             * event's is a data fault that should return nothing rather than settle something.
             */
            return DB::table('cod_collection_events')
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)
                ->orderBy('id')
                ->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
