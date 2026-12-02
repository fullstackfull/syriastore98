<?php

namespace Tests\Feature\Control;

use App\Models\PlatformControlChange;
use App\Models\ThemeVersion;
use App\Services\Theme\ThemeConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `J46`, SECOND SENTENCE — "Do not describe a mutable table as immutable."
 * =================================================================================================
 *
 * > `J46` — Preserve an operator audit-oriented change record and provide a separate
 * > merchant-readable release-notes surface where required by the original plan. **Do not describe a
 * > mutable table as immutable.**
 *
 * THE CLAIM THE RULING IS ABOUT WAS IN THE PRODUCT, NOT IN A DOCUMENT, AND IT WAS IN BOTH
 * LANGUAGES. Two operator screens printed, as a card note:
 *
 *   *"What was written, published and withdrawn, and by whom. These entries are kept and **cannot be
 *   edited or removed**."*                      — `platform/maintenance.blade.php`
 *   *"What was switched, when, and by whom. These entries are kept and **cannot be edited or
 *   removed**."*                                — `platform/feature_control.blade.php`
 *
 * and in Arabic, *"تُحفظ هذه القيود ولا يمكن تعديلها أو حذفها"* — the same unqualified claim.
 *
 * **IT IS FALSE, AND THIS REPOSITORY ALREADY KNEW IT WAS FALSE.** `PlatformControlChange`'s own
 * docblock says so in capitals — *"nothing in the database refuses an `UPDATE` or a `DELETE`.
 * `DB::table('platform_control_changes')->delete()` works, and so does a database client"* — and
 * `PlatformChangeLogTest::test_the_append_only_guard_is_a_model_boundary_and_not_a_database_constraint`
 * measures exactly that. So the code, the model and the test were all careful and the SCREEN was
 * not: the one place an operator actually reads the claim was the one place it was overstated.
 *
 * WHY THAT IS WORSE THAN A WRONG DOCUMENT. The audience is an operator deciding, after an incident,
 * what they can rely on. "Cannot be removed" invites them to treat the change log as evidence of
 * record; what is true is that no first-party writer and no screen will change it, which is a real
 * and useful property and a different one.
 *
 * -------------------------------------------------------------------------------------------------
 * AND A SECOND INSTANCE, IN A DESIGN DOCUMENT, FOUND BY LOOKING FOR THE FIRST.
 *
 * `docs/development/phase-3/PHASE-03-M3-THEME-VERSIONING.md` labels `theme_versions` *"immutable
 * payload once published"* and `payload_hash` *"immutability evidence"*. The guard that makes the
 * first true is `ThemeConfigurationService::updateDraft()`, a SERVICE-level refusal — `ThemeVersion`
 * carries no `updating` guard, unlike `PlatformControlChange` and `LoyaltyPointTransaction`, both of
 * which throw. The second is weaker still, and the service's own docblock admits it:
 * *"`hashIsIntact()` would still say the payload matched, since the hash is rewritten with it"* — a
 * hash stored in the same row as the thing it hashes is corruption evidence, not tamper evidence.
 *
 * BOTH HALVES ARE MEASURED BELOW RATHER THAN ARGUED, and in both directions: the service really does
 * refuse, and the table really does not.
 */
class ImmutabilityIsNotClaimedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    /**
     * The screens whose card note described the change log. Both, because one copy is never one copy
     * in this repository — CLAUDE.md records a mutation applied to one of several identical prints
     * being reported as killed while the others stayed open.
     */
    private const SCREENS = [
        'resources/views/platform/maintenance.blade.php',
        'resources/views/platform/feature_control.blade.php',
    ];

    private const LOCALE_FILES = ['resources/lang/en.json', 'resources/lang/ar.json'];

    private function path(string $relative): string
    {
        return base_path($relative);
    }

    /** A Blade file with its `{{-- --}}` comments removed, so prose about a claim is not the claim. */
    private function bladeWithoutComments(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', ' ', (string) file_get_contents($this->path($relative)));
    }

    // ---------------------------------------------------------------------------------------------
    // the product no longer overstates it
    // ---------------------------------------------------------------------------------------------

    /**
     * NO OPERATOR SCREEN TELLS ANYBODY THE CHANGE LOG CANNOT BE EDITED OR REMOVED.
     *
     * Asserted over the Blade with comments STRIPPED, because this very file's reasoning quotes the
     * old string and the views carry notes about it — CLAUDE.md records eight occasions on which a
     * census was satisfied, or broken, by prose about its own subject.
     */
    #[Test]
    public function test_no_operator_screen_claims_the_change_log_cannot_be_edited_or_removed(): void
    {
        foreach (self::SCREENS as $screen) {
            $source = $this->bladeWithoutComments($screen);

            $this->assertStringNotContainsString('cannot be edited or removed', $source,
                $screen . ' tells the operator that the change log cannot be edited or removed. '
                . 'PlatformControlChange\'s own docblock says a raw DB::table()->delete() works, '
                . 'and PlatformChangeLogTest measures it. J46: do not describe a mutable table as '
                . 'immutable.');
        }
    }

    /** AND NEITHER LANGUAGE FILE STILL CARRIES THE CLAIM — a stale key would be printed by a cache. */
    #[Test]
    public function test_neither_language_file_still_carries_the_overstated_claim(): void
    {
        foreach (self::LOCALE_FILES as $file) {
            $this->assertStringNotContainsString('These entries are kept and cannot be edited or removed',
                (string) file_get_contents($this->path($file)),
                $file . ' still carries the overstated English key. A key left behind is still '
                . 'served to whichever screen asks for it.');
        }

        $this->assertStringNotContainsString('ولا يمكن تعديلها أو حذفها',
            (string) file_get_contents($this->path('resources/lang/ar.json')),
            'The Arabic translation still makes the unqualified claim. An Arabic-reading operator '
            . 'must be told the same true thing as an English-reading one.');
    }

    /**
     * WHAT THE SCREENS SAY NOW IS PRESENT, AND IN BOTH LANGUAGES.
     *
     * The absence assertions above are satisfied by a card with NO note at all, which would be a
     * reduction rather than a correction: the operator would lose a true and useful property
     * (nothing in the product changes these rows) along with the false one. So the replacement is
     * pinned as well, in both directions, and the Arabic key is asserted to be really translated
     * rather than falling back to English — CLAUDE.md records that a translated string split across
     * concatenation *"is satisfied by the English fallback while the real key stays untranslated"*.
     */
    #[Test]
    public function test_both_screens_state_the_honest_property_in_both_languages(): void
    {
        $honest = 'The platform only ever adds entries';

        foreach (self::SCREENS as $screen) {
            $this->assertStringContainsString($honest, $this->bladeWithoutComments($screen),
                $screen . ' no longer says anything about how durable the change log is. Removing '
                . 'the false half must not remove the true half with it.');
        }

        $en = json_decode((string) file_get_contents($this->path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents($this->path('resources/lang/ar.json')), true);

        $keys = array_values(array_filter(
            array_keys($en ?? []),
            static fn (string $key): bool => str_contains($key, 'The platform only ever adds entries')
        ));

        $this->assertCount(2, $keys,
            'Expected exactly two card notes to carry the honest wording -- one per screen. Found: '
            . count($keys) . '. A single shared key would be wrong: the two screens describe '
            . 'different subjects ("written, published and withdrawn" against "switched").');

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $ar ?? [],
                'The Arabic file has no entry for "' . $key . '", so an Arabic-reading operator '
                . 'falls back to the English sentence.');

            $this->assertNotSame($key, $ar[$key],
                'The Arabic entry for "' . $key . '" is the English string, which is a declared '
                . 'key that was never translated.');

            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $ar[$key],
                'The Arabic entry for "' . $key . '" contains no Arabic script.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // the measurement the claim has to agree with, in both directions
    // ---------------------------------------------------------------------------------------------

    /**
     * `theme_versions` IS MUTABLE AT THE TABLE, so the design document may not call it immutable.
     *
     * TWO MEASUREMENTS, BECAUSE THE DOCUMENT MAKES TWO CLAIMS. A published version's payload can be
     * rewritten through plain Eloquent — `ThemeVersion` registers no `updating` guard, which is the
     * difference from `PlatformControlChange` and `LoyaltyPointTransaction` — and `hashIsIntact()`
     * still answers TRUE afterwards, because the hash lives in the row it vouches for.
     */
    #[Test]
    public function test_a_published_theme_version_is_mutable_at_the_table_and_the_hash_does_not_notice(): void
    {
        $payload = '{"a":1}';

        /* A REAL STORE, because `theme_versions.store_id` carries a foreign key to `stores.id` --
           measured here as `FOREIGN KEY constraint failed` on a literal id, which is the engine
           backstop the table's own migration docblock calls load-bearing. */
        [, $store] = $this->makeTenant();

        $version = ThemeVersion::create([
            'store_id' => $store->id,
            'theme_id' => 'stylique',
            'version_no' => 1,
            'status' => ThemeVersion::STATUS_PUBLISHED,
            'label' => 'measured',
            'payload' => $payload,
            'payload_hash' => hash('sha256', $payload),
            'created_by' => null,
        ]);

        $this->assertTrue($version->hashIsIntact(), 'Premise: the fixture row is self-consistent.');

        $rewritten = '{"a":2}';

        /* PLAIN ELOQUENT, the shape a reader of "immutable payload once published" would expect to
           fail. Nothing throws, and nothing in `booted()` is listening. */
        $version->payload = $rewritten;
        $version->payload_hash = hash('sha256', $rewritten);
        $version->save();

        $this->assertSame($rewritten,
            (string) DB::table('theme_versions')->where('id', $version->id)->value('payload'),
            'A PUBLISHED theme version\'s payload was expected to be rewritable at the table: if '
            . 'this now fails, an enforcement was added and the design document may be strengthened '
            . 'to match it. Until then the document must not call the payload immutable.');

        $this->assertTrue(ThemeVersion::find($version->id)->hashIsIntact(),
            '`payload_hash` is stored in the row it hashes, so rewriting both leaves it intact. '
            . 'That makes it corruption evidence, not immutability evidence, and the design '
            . 'document\'s column table says the latter.');
    }

    /**
     * AND THE OTHER DIRECTION: THE SERVICE REALLY DOES REFUSE, so the correction must not overshoot.
     *
     * The honest statement is *"the editor refuses to revise anything but a draft"*, and that
     * property is real. A correction that deleted the claim altogether would lose it, and a reader
     * would conclude a published version is freely editable through the product. It is not.
     */
    #[Test]
    public function test_the_editor_still_refuses_to_revise_a_published_version(): void
    {
        $service = app(ThemeConfigurationService::class);

        $this->assertTrue(
            method_exists($service, 'updateDraft'),
            'ThemeConfigurationService::updateDraft() is the service-level guard the design '
            . 'document\'s "immutable once published" claim actually rests on. If it is gone, the '
            . 'claim has no mechanism at all.'
        );

        $source = $this->sourceWithoutComments(app_path('Services/Theme/ThemeConfigurationService.php'));

        $this->assertStringContainsString("status !== ThemeVersion::STATUS_DRAFT", $source,
            'The only thing that stops a published version being revised through the product is '
            . 'updateDraft()\'s status check. It is not in the source any more, so the design '
            . 'document\'s claim now rests on nothing.');
    }

    /**
     * THE CHANGE LOG'S OWN GUARD IS STILL THERE, so "only ever adds entries" is true of the product.
     *
     * The correction narrows a claim; it must not be read as withdrawing the guard. This is the
     * premise that makes the new wording accurate.
     */
    #[Test]
    public function test_the_change_log_still_refuses_an_eloquent_update_and_delete(): void
    {
        $entry = PlatformControlChange::create([
            'subject_type' => 'announcement',
            'subject_key' => '1',
            'action' => 'defined',
            'before' => null,
            'after' => ['severity' => 'notice'],
            'actor_id' => null,
            'actor_name' => null,
            'note' => null,
        ]);

        try {
            $entry->note = 'rewritten';
            $entry->save();
            $this->fail('An Eloquent update on a change-log entry did not throw, so "the platform '
                . 'only ever adds entries" is no longer true of the product either.');
        } catch (\RuntimeException $refusal) {
            $this->assertStringContainsString('append-only', $refusal->getMessage());
        }

        try {
            $entry->delete();
            $this->fail('An Eloquent delete on a change-log entry did not throw.');
        } catch (\RuntimeException $refusal) {
            $this->assertStringContainsString('append-only', $refusal->getMessage());
        }
    }
}
