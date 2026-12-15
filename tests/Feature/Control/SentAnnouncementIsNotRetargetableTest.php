<?php

namespace Tests\Feature\Control;

use App\Models\PlatformMaintenanceAnnouncement;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\AnnouncementAudience;
use App\Support\Control\MaintenanceAnnouncements;
use App\Support\Control\PlatformChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CTRL-003` / OWNER RULING `J45` — THE AUDIENCE GOVERNS ADMISSION, NEVER RETROSPECT.
 * =================================================================================================
 *
 * `J45` permits targeting and attaches four conditions. Three were already met when this file was
 * written and are asserted here as PREMISES rather than re-implemented, because a condition that
 * holds by accident is one refactor from not holding: the axes are the existing pilot/plan/store
 * mechanism, the stored default is `everyone`, and the operator's screen names the audience in
 * words. **The fourth was not met at all: an announcement that had already been sent could be
 * retargeted**, which is the one condition with a consequence a merchant can observe.
 *
 * WHY RETROSPECT IS THE DANGEROUS DIRECTION, stated because "we simply disallow it" is not a
 * reason. A published announcement has already been READ. Changing its audience afterwards cannot
 * un-tell the merchants who saw it, so the row stops describing what the platform did and starts
 * describing what it currently intends — and `platform_control_changes`, the append-only record an
 * operator consults when somebody asks *"who was told about the outage?"*, then answers with an
 * audience that was never the audience. The same rule the reviews lane applied to its own setting.
 *
 * THE FREEZE IS ON THE AUDIENCE AND ON NOTHING ELSE, which is the half that makes it usable. An
 * operator must still be able to fix a typo in the body of a live notice, or correct a window, or
 * withdraw it — so wording, severity and dates stay editable after publication and only the two
 * audience columns are held. A blanket "a published announcement is read-only" would push the
 * operator into writing a second announcement to correct a spelling mistake, which is how an
 * audience ends up fragmented for a reason that has nothing to do with targeting.
 *
 * "ALREADY SENT" MEANS *EVER PUBLISHED*, NOT *CURRENTLY PUBLISHED*, and that distinction is the
 * whole point: withdrawing is explicitly not a delete — `MaintenanceAnnouncements::withdraw()`
 * keeps the wording "so it can be published again" — so a withdrawn row has still been read by its
 * audience. Reading `is_published` alone would leave a one-step evasion: withdraw, retarget,
 * republish. The evidence used is the append-only change log's `published` action, which no
 * withdrawal erases, with the live `is_published` flag as a second source so a row published out
 * of band is frozen too.
 */
final class SentAnnouncementIsNotRetargetableTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function operator(): User
    {
        return $this->makePlatformAdmin();
    }

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        /* Store 1 belongs to user 1, so the first fixture is burned to move the ids past the
           collision where "the store", "its owner" and a hardcoded 1 are one number. */
        $this->makeTenant();

        return $this->makeTenant();
    }

    private function applyAs(User $operator, array $fields)
    {
        return $this->actingAs($operator)->post('/platform/maintenance', array_merge([
            'action' => 'save',
            'title_en' => 'Scheduled maintenance tonight',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_NOTICE,
        ], $fields));
    }

    private function storedAudience(int $id): array
    {
        $row = DB::table('platform_maintenance_announcements')->where('id', $id)->first();

        return [(string) ($row->audience_type ?? ''), (string) ($row->audience_key ?? '')];
    }

    // --------------------------------------------------------------- J45's other three conditions

    #[Test]
    public function test_premise_the_three_conditions_this_file_does_not_implement_are_met(): void
    {
        /* (1) THE EXISTING MECHANISM, not a second one: the axes ARE the feature-control target
           types, so a pilot group here is `PlatformPilotGroupMember` and nothing new. */
        $this->assertSame(
            \App\Models\PlatformFeatureFlagTarget::TARGET_TYPES,
            AnnouncementAudience::AXES,
            'the announcement audience has grown an axis of its own, which is the parallel-engine '
            . 'mistake J45 forbids'
        );

        /* (2) THE DEFAULT IS EVERYONE, in the resolver AND in the column, so an announcement
           written without a thought about targeting behaves exactly as it did before J45. */
        $this->assertSame(AnnouncementAudience::EVERYONE,
            (new PlatformMaintenanceAnnouncement())->resolvedAudienceType());

        $operator = $this->operator();
        $this->applyAs($operator, [])->assertSessionHas('success');
        $fresh = DB::table('platform_maintenance_announcements')->orderByDesc('id')->first();
        $this->assertSame(AnnouncementAudience::EVERYONE, (string) $fresh->audience_type,
            'a save that said nothing about the audience did not store `everyone`');

        /* (3) THE OPERATOR IS TOLD WHO WILL SEE IT, IN WORDS AND IN BOTH LANGUAGES. The keys are
           single literals in the view, so this reads the translation files rather than the render —
           the render is asserted by `MaintenanceAnnouncementAudienceTest`. */
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach (['Every merchant on the platform', 'Who it is for'] as $key) {
            $this->assertArrayHasKey($key, $en, "`{$key}` is not an English string any more");
            $this->assertArrayHasKey($key, $ar, "`{$key}` has no Arabic, so an Arabic operator "
                . 'reads English while choosing who a notice reaches');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $ar[$key]);
        }
    }

    // ------------------------------------------------------------------- the rule this file adds

    #[Test]
    public function test_a_draft_can_still_be_retargeted_freely(): void
    {
        /* THE PERMISSIVE HALF FIRST, so the refusals below cannot pass by refusing everything. */
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $this->applyAs($operator, [])->assertSessionHas('success');
        $id = (int) DB::table('platform_maintenance_announcements')->orderByDesc('id')->value('id');

        $this->applyAs($operator, [
            'id' => $id,
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ])->assertSessionHas('success');

        $this->assertSame([AnnouncementAudience::STORE, (string) $store->id], $this->storedAudience($id),
            'an unpublished draft refused a retarget, which J45 does not ask for and which would '
            . 'make the operator write a second announcement to fix a mis-chosen audience');
    }

    #[Test]
    public function test_a_published_announcement_cannot_be_retargeted_and_says_why(): void
    {
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $this->applyAs($operator, [])->assertSessionHas('success');
        $id = (int) DB::table('platform_maintenance_announcements')->orderByDesc('id')->value('id');

        $this->actingAs($operator)->post('/platform/maintenance', ['action' => 'publish', 'id' => $id])
            ->assertSessionHas('success');

        $response = $this->applyAs($operator, [
            'id' => $id,
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ]);

        /* KEYED ON THE FLASH KEY AND THE STORED ROW, never on the status: this handler answers 302
           for every outcome including success, so a status assertion cannot tell a refusal from a
           retarget that worked. */
        $response->assertSessionHas('error');
        $this->assertStringContainsString('already been sent', (string) session('error'));

        $this->assertSame([AnnouncementAudience::EVERYONE, ''], $this->storedAudience($id),
            'the audience of an announcement merchants have already read was changed');
    }

    #[Test]
    public function test_withdrawing_does_not_thaw_it(): void
    {
        /* THE ONE-STEP EVASION. `withdraw()` is deliberately not a delete, so a withdrawn row has
           still been read; if the freeze read `is_published` alone, withdraw-retarget-republish
           would retarget an announcement that had already gone out. */
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $this->applyAs($operator, [])->assertSessionHas('success');
        $id = (int) DB::table('platform_maintenance_announcements')->orderByDesc('id')->value('id');

        $this->actingAs($operator)->post('/platform/maintenance', ['action' => 'publish', 'id' => $id]);
        $this->actingAs($operator)->post('/platform/maintenance', ['action' => 'withdraw', 'id' => $id])
            ->assertSessionHas('success');

        $this->assertSame(0, (int) DB::table('platform_maintenance_announcements')->where('id', $id)->value('is_published'),
            'premise: the withdrawal did not clear the flag, so this case is not testing the evasion');

        $this->applyAs($operator, [
            'id' => $id,
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ])->assertSessionHas('error');

        $this->assertSame([AnnouncementAudience::EVERYONE, ''], $this->storedAudience($id));
    }

    #[Test]
    public function test_the_wording_the_severity_and_the_window_stay_editable_after_publication(): void
    {
        /* THE FREEZE IS ON THE AUDIENCE ONLY. A typo in a live notice must be fixable, or the
           operator writes a second announcement and the audience fragments for a reason that has
           nothing to do with targeting. */
        $operator = $this->operator();

        $this->applyAs($operator, [])->assertSessionHas('success');
        $id = (int) DB::table('platform_maintenance_announcements')->orderByDesc('id')->value('id');

        $this->actingAs($operator)->post('/platform/maintenance', ['action' => 'publish', 'id' => $id]);

        $this->applyAs($operator, [
            'id' => $id,
            'title_en' => 'Scheduled maintenance tomorrow, not tonight',
            'body_en' => 'The window moved.',
            'severity' => PlatformMaintenanceAnnouncement::SEVERITY_URGENT,
        ])->assertSessionHas('success');

        $row = DB::table('platform_maintenance_announcements')->where('id', $id)->first();

        $this->assertSame('Scheduled maintenance tomorrow, not tonight', (string) $row->title_en);
        $this->assertSame(PlatformMaintenanceAnnouncement::SEVERITY_URGENT, (string) $row->severity);
        $this->assertSame(AnnouncementAudience::EVERYONE, (string) $row->audience_type);
    }

    #[Test]
    public function test_the_service_refuses_a_retarget_even_without_the_screen(): void
    {
        /* DEFENCE IN DEPTH, and the reason it is not redundant: the controller's refusal is what
           the operator reads, but `MaintenanceAnnouncements::save()` is the single writer and a
           later caller — a console command, a second screen — would otherwise bypass the rule
           entirely. The service KEEPS the stored audience rather than throwing, so a caller that
           posts a whole row cannot be made to fail by a field it did not mean to change.
           `CLAUDE.md`'s handler-behind-a-gate lesson, one layer down. */
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $row = MaintenanceAnnouncements::save([
            'title_en' => 'Window tonight',
            'audience_type' => AnnouncementAudience::EVERYONE,
        ], $operator);

        MaintenanceAnnouncements::publish((int) $row->getKey(), $operator);

        MaintenanceAnnouncements::save([
            'title_en' => 'Window tonight',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ], $operator, (int) $row->getKey());

        $this->assertSame([AnnouncementAudience::EVERYONE, ''], $this->storedAudience((int) $row->getKey()),
            'the service retargeted a sent announcement for a caller that did not come through the '
            . 'operator screen');
    }

    #[Test]
    public function test_the_freeze_is_visible_to_the_operator_before_they_try(): void
    {
        /* A RULE THE SCREEN DOES NOT STATE IS A RULE THE OPERATOR MEETS AS A REFUSAL. The picker is
           disabled on a sent announcement and says why, in a single translated literal so the
           Arabic operator reads Arabic. */
        $operator = $this->operator();

        $this->applyAs($operator, [])->assertSessionHas('success');
        $id = (int) DB::table('platform_maintenance_announcements')->orderByDesc('id')->value('id');
        $this->actingAs($operator)->post('/platform/maintenance', ['action' => 'publish', 'id' => $id]);

        $body = $this->actingAs($operator)->get('/platform/maintenance')->getContent();

        $this->assertStringContainsString('already been sent', $body,
            'the screen does not say that a sent announcement cannot be retargeted');
    }

    #[Test]
    public function test_the_change_log_still_holds_the_audience_that_was_published(): void
    {
        /* THE REASON FOR THE RULE, asserted: the append-only record must keep answering "who was
           told?" with the audience that really applied. */
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $row = MaintenanceAnnouncements::save([
            'title_en' => 'Aimed at one store',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ], $operator);

        MaintenanceAnnouncements::publish((int) $row->getKey(), $operator);

        MaintenanceAnnouncements::save([
            'title_en' => 'Aimed at one store',
            'audience_type' => AnnouncementAudience::EVERYONE,
        ], $operator, (int) $row->getKey());

        $this->assertSame([AnnouncementAudience::STORE, (string) $store->id],
            $this->storedAudience((int) $row->getKey()));

        $published = PlatformChangeLog::forSubject(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            (string) $row->getKey()
        )->first(fn ($change) => $change->action === PlatformChangeLog::ACTION_PUBLISHED);

        $this->assertNotNull($published, 'nothing recorded the publication, so the freeze has no evidence');
    }

    #[Test]
    public function test_a_typo_in_a_live_targeted_notice_is_still_fixable(): void
    {
        /* THE DIRECTION A FREEZE GETS WRONG. A rule that refuses a retarget by refusing the SAVE
           would make an operator unable to fix a word in a notice already aimed at one store --
           and the way they would then fix it is a SECOND announcement, which fragments the
           audience for a reason that has nothing to do with targeting.

           IT IS ALSO WHERE A DISABLED CONTROL BITES. A disabled `<select>` posts nothing, so the
           save arrives carrying no audience at all; a handler that read an absent field as
           `everyone` would WIDEN a targeted announcement on a save that only fixed a typo. Three
           independent things stop that, and this case drives all three: the form posts the stored
           audience in a hidden field, the handler only compares when the field is present, and
           `MaintenanceAnnouncements::save()` keeps the stored audience whatever it is handed. */
        $operator = $this->operator();
        [, $store] = $this->tenant();

        $row = MaintenanceAnnouncements::save([
            'title_en' => 'Aimed at one store, with a typpo',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ], $operator);

        $id = (int) $row->getKey();
        MaintenanceAnnouncements::publish($id, $operator);

        /* THE FORM SHOWS THE AUDIENCE AND POSTS IT BACK, rather than showing a disabled control
           that silently sends nothing. */
        $body = $this->actingAs($operator)->get('/platform/maintenance')->getContent();

        $this->assertStringContainsString('name="audience_type" value="' . AnnouncementAudience::STORE . '"', $body,
            'the frozen picker does not post the audience it is showing, so a wording edit would '
            . 'arrive with no audience at all');

        $this->applyAs($operator, [
            'id' => $id,
            'title_en' => 'Aimed at one store, with the typo fixed',
            'audience_type' => AnnouncementAudience::STORE,
            'audience_key' => (string) $store->id,
        ])->assertSessionHas('success');

        $this->assertSame([AnnouncementAudience::STORE, (string) $store->id], $this->storedAudience($id),
            'resubmitting the SAME audience was treated as a retarget');

        /* AND THE SAME EDIT WITH THE AUDIENCE FIELD ABSENT ENTIRELY -- the shape a disabled
           control without the hidden field would produce. */
        $this->applyAs($operator, [
            'id' => $id,
            'title_en' => 'Aimed at one store, edited again',
        ])->assertSessionHas('success');

        $this->assertSame([AnnouncementAudience::STORE, (string) $store->id], $this->storedAudience($id),
            'a save that said nothing about the audience widened a targeted announcement to the '
            . 'whole platform, which is the quietest possible version of the thing J45 forbids');

        $this->assertSame('Aimed at one store, edited again',
            (string) DB::table('platform_maintenance_announcements')->where('id', $id)->value('title_en'));
    }

    #[Test]
    public function test_the_mutation_roster_for_this_rule_still_measures_something(): void
    {
        /* THE FIFTH WAY A MUTATION RUN LIES, asked statically and cheaply. `mutate.py`'s own
           docblock records FOUR dead anchors found on two rosters in one day: an unrelated edit to
           a quoted line turns a mutation into a no-op that prints "proves nothing" and that nobody
           ever reads, because the full run is a human instrument. `--check` asserts every anchor
           occurs exactly once and every filter names a method that exists -- seconds, not minutes,
           so it can live here.

           THE ROSTER SIZE IS ASSERTED TOO, because a checker that read no mutations at all also
           exits 0, which is the vacuous-census failure in a different costume. */
        $script = base_path('tests/Support/bin/mutate-j45-sent-not-retargetable.py');

        $this->assertFileExists($script);

        $output = [];
        $status = 0;
        exec('python3 ' . escapeshellarg($script) . ' --check 2>&1', $output, $status);
        $printed = implode("\n", $output);

        $this->assertSame(0, $status, 'the J45 freeze mutation roster no longer measures what it '
            . "says it measures:\n" . $printed);

        $this->assertStringContainsString('roster=8', $printed,
            'the roster has changed size, so either a mutation was dropped or this premise is '
            . 'stale -- read the roster rather than editing the number');
    }
}
