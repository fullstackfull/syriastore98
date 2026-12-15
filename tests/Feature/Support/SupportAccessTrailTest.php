<?php

namespace Tests\Feature\Support;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessConsole;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use App\Support\SupportAccess\SupportAccessTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `SUPPORT-004` — THE AUDIT A MERCHANT CAN SEE. The rows existed; nothing read them to the merchant.
 * =================================================================================================
 *
 * MEASURED ON THIS BRANCH BEFORE A LINE WAS WRITTEN. `SupportAccessAudit` writes ten action names
 * into `audit_logs` with per-event details, and `SupportAccessGrants::recordUse()`'s own docblock
 * states the purpose: *"ONE ROW PER USE, so a merchant asking 'what did support do with the access I
 * gave them' gets a list rather than a yes."* The only reader of those rows anywhere in `app/` was
 * `App\Console\Commands\SupportAccessGapReport`, an operator/owner report counting consent gaps. The
 * merchant's screen showed `uses` and `last_used_at` — a tally and a date — under a sentence
 * promising *"Each time support uses it, that is recorded too."* A promise kept in a console command
 * is not kept.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT WOULD MAKE THIS FEATURE PASS ITS TESTS AND STILL BE WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **IT SHOWS SOMEBODY ELSE'S TRAIL.** The only identifier involved is a grant id, and
 *    `SupportAccessGrant` carries NO `StoreScope` on purpose (the model's own header: a scope would
 *    confine the operator's reads to store 1). So nothing in the ORM stops a trail from being built
 *    for another merchant's grant, and {@see test_a_merchant_sees_no_trail_for_another_merchants_grant}
 *    drives that from the screen rather than from the service.
 * 2. **IT RENDERS A MACHINE NAME.** Ten action names and two closed detail vocabularies all come
 *    out of the database as English tokens. An unlabelled one prints as `support_access_used`, which
 *    is how the operator's verification queue came to show `approved` in an otherwise Arabic column.
 *    Two set-comparison cases below assert EVERY action and EVERY closed value has a sentence, so a
 *    new one fails here instead of on a merchant's screen.
 * 3. **IT LEAKS A KEY NOBODY REVIEWED.** `audit_logs.new_values` is free json that any future
 *    writer may add to, so the shown keys are an enumerated safe set and
 *    {@see test_an_unlisted_detail_key_is_not_rendered} pins the inversion by writing a row with an
 *    invented key.
 */
class SupportAccessTrailTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store} a type-`admin` tenant root and a store they own */
    private function merchantWithStore(string $label): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'Trail Merchant ' . $label,
            'email' => 'trail-merchant-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'Trail Store ' . $label,
            'email' => 'trail-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'trail-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function operator(string $name): User
    {
        return $this->makePlatformAdmin([
            'name' => $name,
            'email' => 'trail-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    private function grant(User $operator, Store $store): SupportAccessGrant
    {
        return SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'Investigating a reported checkout failure',
            60
        );
    }

    /* ------------------------------------------------------------------ the screen */

    #[DataProvider('locales')]
    public function test_the_merchant_reads_what_support_did_in_both_languages(string $locale): void
    {
        /*
         * THE OPERATOR'S NAME CARRIES A CHARACTER BLADE ESCAPES, so the assertion below can tell an
         * escaped page from an unescaped one. `TicketAssignmentAndSlaTest` records what a generated
         * name costs: with one, the raw-print mutation survives because the two spellings are
         * usually identical.
         */
        $operator = $this->operator("Noor O'Brien");
        [$merchant, $store] = $this->merchantWithStore('A');

        $grant = $this->grant($operator, $store);

        $merchant->language = $locale;
        $merchant->save();

        SupportAccessGrants::consent($grant->fresh(), $merchant->fresh());
        SupportAccessGrants::recordUse($grant->fresh(), $operator, ['door' => 'impersonation', 'target_user_id' => (int) $merchant->id]);

        $html = $this->actingAs($merchant->fresh())->get('/support-access')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-ss-support-access-trail="' . $grant->id . '"', $html);

        $heading = $locale === 'ar' ? 'ما الذي حدث، الأحدث أولًا' : 'What happened, newest first';
        $this->assertStringContainsString($heading, $html);

        $used = $locale === 'ar' ? 'استخدم الدعم الوصول' : 'Support used the access';
        $this->assertStringContainsString($used, $html, 'the USE must be on the screen as an event, not only as a tally');

        $asked = $locale === 'ar' ? 'طلب الدعم الوصول' : 'Support asked for access';
        $this->assertStringContainsString($asked, $html);

        $allowed = $locale === 'ar' ? 'سمحت به' : 'You allowed it';
        $this->assertStringContainsString($allowed, $html);

        $this->assertStringContainsString('Noor O&#039;Brien', $html,
            'the merchant must be able to see WHICH support person used the access: an audit that '
            . 'says "somebody at Store Syria" is not accountability. And the page must escape it.');

        $where = $locale === 'ar' ? 'سجّل الدخول بصفتك' : 'Signed in as you';
        $this->assertStringContainsString($where, $html, 'the closed `door` vocabulary must be a sentence, not `impersonation`');

        /*
         * NO MACHINE NAME ANYWHERE ON THE PAGE. The ten action names are what a database read hands
         * back, and the whole risk of this screen is printing one of them.
         */
        foreach (SupportAccessAudit::actions() as $action) {
            $this->assertStringNotContainsString($action, $html,
                'the raw action name `' . $action . '` reached the page, which means an action has no sentence');
        }
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    public function test_a_grant_with_no_events_says_so_rather_than_showing_an_empty_list(): void
    {
        $operator = $this->operator('Quiet Operator');
        [$merchant, $store] = $this->merchantWithStore('B');

        $grant = $this->grant($operator, $store);

        /*
         * THE REQUEST ROW IS DELETED, which is the only way to reach the empty state: a grant
         * ALWAYS has a `requested` event because `request()` writes one. The state is still worth a
         * sentence — an installation whose `audit_logs` has been pruned, which is a real operational
         * choice — and an empty `<ol>` would read as "support did nothing" rather than "nothing is
         * recorded".
         */
        DB::table('audit_logs')->where('subject_id', $grant->id)->delete();

        $html = $this->actingAs($merchant->fresh())->get('/support-access')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-ss-support-access-trail="empty"', $html);
        $this->assertStringContainsString('Nothing has been recorded against this request yet.', $html);
    }

    /* ------------------------------------------------------------------ tenancy */

    public function test_a_merchant_sees_no_trail_for_another_merchants_grant(): void
    {
        $operator = $this->operator('Crossing Operator');

        [$mine, $myStore] = $this->merchantWithStore('MINE');
        [$theirs, $theirStore] = $this->merchantWithStore('THEIRS');

        $myGrant = $this->grant($operator, $myStore);
        $theirGrant = $this->grant($operator, $theirStore);

        SupportAccessGrants::consent($theirGrant->fresh(), $theirs->fresh());
        SupportAccessGrants::recordUse($theirGrant->fresh(), $operator, ['door' => 'impersonation']);

        $html = $this->actingAs($mine->fresh())->get('/support-access')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-ss-support-access-trail="' . $myGrant->id . '"', $html,
            'premise: my own grant must carry a trail, or the absence below proves nothing');

        $this->assertStringNotContainsString('data-ss-support-access-trail="' . $theirGrant->id . '"', $html);

        /*
         * AND THE EVENTS THEMSELVES, NOT ONLY THE CARD. The attribute above is keyed on the grant
         * being RENDERED, which is mine either way — so dropping the subject predicate would pour
         * the OTHER merchant's events into MY card and that assertion would still pass. MEASURED:
         * mutation T1 (`where('subject_id', ...)` -> `whereNotNull('subject_id')`) SURVIVED until
         * these two assertions existed. The other merchant consented and used their access; I did
         * neither, so both sentences are theirs alone.
         */
        $this->assertStringNotContainsString('Signed in as you', $html,
            'the other merchant\'s USE reached my page, so the trail is not keyed on my grant');
        $this->assertStringNotContainsString('You allowed it', $html,
            'the other merchant\'s CONSENT reached my page');

        $mineTrail = SupportAccessTrail::forGrant($myGrant->fresh());

        $this->assertCount(1, $mineTrail['events'],
            'my grant has exactly one event — the request that created it — so any more means the '
            . 'trail is reading rows that are not its subject\'s');

        $this->assertSame(SupportAccessAudit::REQUESTED, $mineTrail['events'][0]->action);

        /*
         * AND THE SERVICE IS DRIVEN TOO, because the screen only ever offers it grants the
         * consent service has already confined — so the screen's silence is evidence about the
         * screen and not about the trail. `SupportAccessGrant` carries NO `StoreScope` by design,
         * which is exactly why this is asserted rather than assumed.
         */
        $trail = SupportAccessTrail::forGrant($theirGrant->fresh());

        $this->assertNotSame([], $trail['events'],
            'premise: the other merchant\'s grant really does have events, so the screen\'s silence '
            . 'above is about confinement and not about an empty table');
    }

    /* ------------------------------------------------------------------ the vocabularies */

    public function test_every_recorded_action_has_a_sentence_of_its_own(): void
    {
        $fallback = SupportAccessTrail::label('an action nobody has declared');

        $labels = [];

        foreach (SupportAccessAudit::actions() as $action) {
            $label = SupportAccessTrail::label($action);

            $this->assertNotSame($fallback, $label,
                '`' . $action . '` has no sentence of its own, so it renders as the generic one. '
                . 'Every action `SupportAccessAudit` can write appears on this screen.');

            $this->assertNotSame($action, $label, '`' . $action . '` renders its own machine name');

            $labels[$label] = ($labels[$label] ?? 0) + 1;
        }

        foreach ($labels as $label => $count) {
            $this->assertSame(1, $count,
                'two actions share the sentence "' . $label . '", so a merchant cannot tell them '
                . 'apart — and "approved" and "declined" differing by one word is the pair this '
                . 'would most likely collapse');
        }
    }

    public function test_every_closed_vocabulary_value_has_a_sentence(): void
    {
        /*
         * THE VALUES ARE READ FROM THE WRITERS, not typed here: `recordUse()` is the only writer of
         * `door` and `revoke()` the only writer of `by`, whose three values are its own three
         * branches. A list typed into this test would be a second copy that goes stale silently.
         *
         * **AND IT WAS ONE UNTIL 2026-12-13, WHICH IS THE WHOLE POINT OF THIS CASE ARRIVING LATE.**
         * The paragraph above said the values are read from the writers and then typed
         * `['impersonation']` -- true while one door existed, and `SUPPORT-004`'s scoped console
         * added three more without reddening anything. A declared set is only a ratchet if it is
         * LOADED from the declaration: `SupportAccessConsole::DOORS` is the console's own map of
         * slice to door value, so a fourth slice fails this case until its sentence is written,
         * and `impersonation` stays named here because its writer -- `StoreController` -- declares
         * it as an inline literal with no constant to read.
         */
        $doors = array_merge(['impersonation'], array_values(SupportAccessConsole::DOORS));

        $this->assertGreaterThan(1, count($doors),
            'the door vocabulary collapsed to one value, so the loop below proves almost nothing');

        foreach ($doors as $door) {
            $this->assertNotSame($door, SupportAccessTrail::detailValue('door', $door),
                'the `door` value `' . $door . '` renders as a machine name');
        }

        foreach (['merchant', 'grantee', 'operator'] as $by) {
            $this->assertNotSame($by, SupportAccessTrail::detailValue('by', $by),
                'the `by` value `' . $by . '` renders as a machine name');
        }

        foreach (SupportAccessTrail::SHOWN_DETAILS as $key) {
            $this->assertNotSame(
                SupportAccessTrail::detailLabel('a key nobody has declared'),
                SupportAccessTrail::detailLabel($key),
                'the shown detail key `' . $key . '` has no label of its own, so it renders as the '
                . 'generic one'
            );
        }

        /*
         * AND AN UNKNOWN VALUE OF A CLOSED KEY IS RETURNED AS IT STANDS rather than hidden. A trail
         * that dropped a value it did not recognise would drop exactly the event worth reading.
         */
        $this->assertSame('something-new', SupportAccessTrail::detailValue('door', 'something-new'));
    }

    public function test_an_unlisted_detail_key_is_not_rendered(): void
    {
        $operator = $this->operator('Detail Operator');
        [$merchant, $store] = $this->merchantWithStore('C');

        $grant = $this->grant($operator, $store);

        /*
         * A ROW WITH AN INVENTED KEY, which is what a future writer adding one to `new_values`
         * looks like. `scope` is in the same row and is NOT shown either — the card above the trail
         * already states what the access covers, through the screen's own label map.
         */
        AuditLog::record(SupportAccessAudit::USED, $grant, [], [
            'door' => 'impersonation',
            'internal_debug_token' => 'SHOULD-NEVER-RENDER',
            'scope' => SupportAccessScope::FULL,
        ], $operator);

        $html = $this->actingAs($merchant->fresh())->get('/support-access')->assertStatus(200)->getContent();

        $this->assertStringContainsString('Signed in as you', $html, 'premise: the listed key on the same row must render');
        $this->assertStringNotContainsString('SHOULD-NEVER-RENDER', $html,
            'an unlisted `new_values` key reached a merchant\'s screen. The shown keys are an '
            . 'enumerated safe set precisely because this column is free json that any future writer '
            . 'may add to.');
        $this->assertStringNotContainsString('internal_debug_token', $html);
    }

    public function test_the_trail_is_bounded_and_says_when_it_is_cut(): void
    {
        $operator = $this->operator('Busy Operator');
        [$merchant, $store] = $this->merchantWithStore('D');

        $grant = $this->grant($operator, $store);

        for ($i = 0; $i < SupportAccessTrail::LIMIT + 2; $i++) {
            SupportAccessGrants::recordUse($grant->fresh(), $operator, ['door' => 'impersonation']);
        }

        $trail = SupportAccessTrail::forGrant($grant->fresh());

        $this->assertCount(SupportAccessTrail::LIMIT, $trail['events']);
        $this->assertTrue($trail['truncated']);

        $html = $this->actingAs($merchant->fresh())->get('/support-access')->assertStatus(200)->getContent();

        $this->assertStringContainsString('data-ss-support-access-trail-truncated', $html,
            'a cut list must say it is cut rather than imply it is complete');
    }
}
