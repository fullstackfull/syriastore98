<?php

namespace App\Support\SupportAccess;

use App\Models\AuditLog;
use App\Models\SupportAccessGrant;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * `SUPPORT-004` — THE AUDIT A MERCHANT CAN SEE. The trail existed; nothing read it to them.
 * =================================================================================================
 *
 * {@see SupportAccessAudit} writes ten action names into `audit_logs`, with per-event details, and
 * `SupportAccessGrants::recordUse()`'s own docblock states the purpose: *"ONE ROW PER USE, so a
 * merchant asking 'what did support do with the access I gave them' gets a list rather than a
 * yes."*
 *
 * MEASURED BEFORE THIS CLASS EXISTED: the only reader of those rows anywhere in `app/` was
 * `App\Console\Commands\SupportAccessGapReport`, an operator/owner report counting consent gaps. The
 * merchant's own screen showed `uses` and `last_used_at` — a tally and a date — under a sentence
 * promising *"Each time support uses it, that is recorded too."* The record was real and the
 * merchant could not read it, which is the one audience an access-transparency trail is for.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SUBJECT PAIR IS THE PREDICATE, AND THE GRANT COMES FROM THE CALLER
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forGrant()} takes the grant ROW, never an id — the caller has already resolved it through
 * `SupportAccessConsent::grantFor()`, which confines it to the signed-in merchant's own stores. A
 * `find()` here would be a second lookup with no predicate, and an id taken from request input is
 * the shape CLAUDE.md records as this codebase's most productive defect.
 *
 * `AuditLog` is NOT `Cachable` (CLAUDE.md's exception list), so a row written a second ago is read
 * here. That matters on this screen: a merchant who has just revoked an access and reloads must see
 * the revocation, and a cached trail would show them the state before their own click.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS SHOWN IS AN ENUMERATED SAFE SET, NOT A LIST OF THINGS TO HIDE
 * -------------------------------------------------------------------------------------------------
 *
 * `new_values` is a free json column that every future writer may add a key to, so this class names
 * the keys a merchant MAY see and drops everything else. CLAUDE.md: *"when a census hunts for
 * something dangerous, enumerate the SAFE set instead. A list of dangerous spellings is always
 * short by the one nobody thought of."* A redaction list would be short by whatever the next writer
 * adds, and that key would then render on a merchant's screen.
 *
 * `AuditLog::IMPERSONATED_BY` is not in the set and is not needed: this screen's whole subject is
 * support acting on the merchant's store, so "who was driving" is the actor column, which IS shown.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PERSON IS NAMED, AND THEIR EMAIL IS NOT — a decision, recorded
 * -------------------------------------------------------------------------------------------------
 *
 * A merchant has a plain right to know WHICH support person reached into their store: an audit that
 * says "somebody at Store Syria" is not accountability, and the name is already the thing the
 * operator's own screens show about them. Their EMAIL is their contact detail and adds nothing to
 * that accountability here, so it is not read at all rather than read and dropped. Where no actor
 * was recorded — consent writes its row with a null actor, because the merchant's own click is the
 * event — the trail says so in the merchant's own words rather than inventing a person.
 */
final class SupportAccessTrail
{
    /**
     * THE MOST EVENTS ONE GRANT WILL SHOW.
     *
     * A ceiling and not a paginator: a grant lives for hours at most (`AccessKind`'s ceilings) and
     * fifty events is already an unusual number for one. {@see forGrant()} reports `truncated` so
     * the screen can say the list is cut rather than imply it is complete.
     */
    public const LIMIT = 50;

    /**
     * THE `new_values` KEYS A MERCHANT MAY SEE. See this class's header: a safe set, not a
     * redaction list.
     *
     * `scope` AND `kind` ARE DELIBERATELY NOT HERE, though both are recorded on several events. The
     * card above this trail already states what the access covers, through the screen's own
     * `$scopeLabels` map — printing the raw column beside it would say the same thing twice and say
     * it in English to an Arabic reader, which is exactly how the operator's verification queue came
     * to show `approved` in an otherwise Arabic column.
     *
     * WHAT IS LEFT IS SAFE TO PRINT AS IT STANDS, and that is the test each key had to pass:
     * `reason` and `note` are prose a person typed, `duration_minutes` is a number, `expires_at` is
     * a timestamp, and `door` and `by` are CLOSED vocabularies whose every value has a sentence in
     * {@see detailValue()}. A key whose values are open and machine-shaped does not belong here.
     */
    public const SHOWN_DETAILS = ['door', 'by', 'reason', 'note', 'duration_minutes', 'expires_at'];

    /**
     * One grant's life, newest first.
     *
     * @return array{events: list<object>, truncated: bool}
     */
    public static function forGrant(SupportAccessGrant $grant): array
    {
        $rows = AuditLog::query()
            ->where('subject_type', SupportAccessGrant::class)
            ->where('subject_id', (int) $grant->id)
            ->whereIn('action', SupportAccessAudit::actions())
            ->orderByDesc('id')
            ->limit(self::LIMIT + 1)
            ->get();

        $truncated = $rows->count() > self::LIMIT;
        $rows = $rows->take(self::LIMIT);

        $actors = self::actorNames($rows->pluck('user_id')->all());

        $events = [];

        foreach ($rows as $row) {
            $events[] = (object) [
                'at' => $row->created_at === null ? null : Carbon::parse($row->created_at),
                'action' => (string) $row->action,
                'label' => self::label((string) $row->action),
                'actor_id' => $row->user_id === null ? null : (int) $row->user_id,
                'actor_name' => $row->user_id === null ? null : ($actors[(int) $row->user_id] ?? null),
                'details' => self::details($row->new_values),
            ];
        }

        return ['events' => $events, 'truncated' => $truncated];
    }

    /**
     * WHAT HAPPENED, IN A MERCHANT'S WORDS.
     *
     * EVERY ONE OF THE TEN ACTIONS HAS A SENTENCE, including the four a merchant will almost never
     * see, and the `default` arm is the reason: an action with no label renders its MACHINE NAME,
     * which is how the operator's verification queue came to show `approved` in an otherwise Arabic
     * column. A new action name added to `SupportAccessAudit` therefore reads as *"Something else
     * was recorded"* in both languages rather than as `support_access_whatever` — honest, and
     * `SupportAccessTrailTest::test_every_recorded_action_has_a_sentence_of_its_own` fails so the
     * sentence gets written.
     */
    public static function label(string $action): string
    {
        return match ($action) {
            SupportAccessAudit::REQUESTED => __('Support asked for access'),
            SupportAccessAudit::CONSENTED => __('You allowed it'),
            SupportAccessAudit::REVOKED => __('The access was ended'),
            SupportAccessAudit::USED => __('Support used the access'),
            SupportAccessAudit::UNGRANTED => __('Support reached your store without a live permission'),
            SupportAccessAudit::EMERGENCY_APPROVED => __('Emergency access was approved by Store Syria staff'),
            SupportAccessAudit::EMERGENCY_DECLINED => __('Emergency access was declined by Store Syria staff'),
            SupportAccessAudit::REFUSED => __('An attempt to use the access was refused'),
            SupportAccessAudit::NOT_READY => __('Support reached your store while the permission check was unavailable'),
            SupportAccessAudit::GRACE => __('Support reached your store during the first-deploy allowance'),
            default => __('Something else was recorded'),
        };
    }

    /**
     * WHAT A SHOWN DETAIL KEY IS CALLED, in the reader's language.
     *
     * Mapped here and not in the view, and NOT through a dotted translation key either: a
     * `__('support_access.detail.' . $key)` would render the KEY ITSELF on a screen the moment a
     * catalogue entry is missing — the first draft of this trail did exactly that, which is the
     * raw-key defect this feature's own KYC sibling was fixed for. A `match` with a `default`
     * cannot print a key.
     */
    public static function detailLabel(string $key): string
    {
        return match ($key) {
            'door' => __('Where'),
            'by' => __('Ended by'),
            'reason' => __('Why'),
            'note' => __('Note'),
            'duration_minutes' => __('Minutes asked for'),
            'expires_at' => __('Runs out'),
            default => __('Detail'),
        };
    }

    /**
     * A DETAIL'S VALUE, TRANSLATED WHERE IT COMES FROM A CLOSED VOCABULARY.
     *
     * `door` and `by` are written by this codebase and have six values between them -- three of the
     * four doors arrived with `SUPPORT-004`'s scoped console on 2026-12-13, and the count is said
     * here only because the previous sentence said "three" and would have gone stale silently;
     * everything else in {@see SHOWN_DETAILS} is prose, a number or a timestamp and is printed as
     * stored. An
     * UNKNOWN value of a closed key is returned AS IT STANDS rather than replaced by a placeholder:
     * a trail that hid a value it did not recognise would be hiding exactly the event worth reading,
     * and `SupportAccessTrailTest::test_every_closed_vocabulary_value_has_a_sentence` fails when a
     * new one is added so the sentence gets written instead.
     */
    public static function detailValue(string $key, string $value): string
    {
        if ($key === 'door') {
            /*
             * FOUR DOORS NOW, AND THE THREE NEW ONES ARE `SUPPORT-004`'s FOURTH CLAUSE.
             *
             * Until 2026-12-13 `impersonation` was the only door, because it was the only surface
             * that consulted the gate at all -- so a merchant who consented to support seeing their
             * ORDERS would never have seen a line here, the access having opened nothing. The
             * scoped console (`SupportAccessConsole::DOORS`) writes one value per slice rather than
             * a single `console` plus a second key, because `door` is what this trail PRINTS and a
             * key outside {@see SHOWN_DETAILS} is dropped: `['door' => 'console', 'slice' =>
             * 'orders']` would have told the merchant only that support read *something*.
             *
             * THE SENTENCES ARE IN THE SECOND PERSON AND NAME THE MERCHANT'S OWN DATA -- "your
             * orders", not "the orders slice". This trail's own header is *"what happened, in a
             * merchant's words"*, and a merchant reading their consent record is being told what a
             * stranger looked at.
             */
            return match ($value) {
                'impersonation' => __('Signed in as you'),
                'console_orders' => __('Read your orders'),
                'console_catalogue' => __('Read your products'),
                'console_customers' => __('Read your customers'),
                default => $value,
            };
        }

        if ($key === 'by') {
            return match ($value) {
                'merchant' => __('You'),
                'grantee' => __('The support person'),
                'operator' => __('Store Syria staff'),
                default => $value,
            };
        }

        return $value;
    }

    /**
     * The shown keys of one event's details, in {@see SHOWN_DETAILS} order so two events of the same
     * kind read the same way down the page.
     *
     * @return array<string, string>
     */
    private static function details(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $out = [];

        foreach (self::SHOWN_DETAILS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $value = $values[$key];

            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }

            $out[$key] = (string) $value;
        }

        return $out;
    }

    /**
     * The actors' names in one query.
     *
     * `withoutGlobalScopes()` because `User` carries no `StoreScope` at all (CLAUDE.md's table), so
     * the call states that the absence of a predicate is known rather than assumed — and it must be
     * absent here for the feature to work at all: the actor is a PLATFORM OPERATOR, who belongs to
     * no merchant's tenant, so any store predicate would blank exactly the name this trail exists to
     * show. The ids come from rows already confined to the caller's own grant.
     *
     * @param  array<int, int|null>  $ids
     * @return array<int, string>
     */
    private static function actorNames(array $ids): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            if ($id !== null && (int) $id > 0) {
                $wanted[(int) $id] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $out = [];

        foreach (User::withoutGlobalScopes()->whereIn('id', array_keys($wanted))->get(['id', 'name']) as $user) {
            $out[(int) $user->id] = (string) $user->name;
        }

        return $out;
    }
}
