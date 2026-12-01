<?php

namespace Tests\Unit\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * `J31` / `D-P6-46` — THE OWNER'S DOCUMENT LIST, AND THE FOUR CELLS THEY DID NOT FILL.
 * =================================================================================================
 *
 * The owner answered on 2026-11-30: **"Store Syria cells only, for now."** So of the six cells in
 * `config('kyc.document_kinds')` — two subject types × three authorities — exactly TWO are filled
 * and FOUR are deliberately empty.
 *
 * THIS TEST ASSERTS BOTH HALVES, AND THE SECOND HALF IS THE ONE THAT MATTERS.
 *
 * The filled cells are easy: a list is either the owner's list or it is not. The EMPTY cells are
 * the fragile half, because emptiness is what a well-meaning later change destroys — somebody
 * filling `payment_provider` from the candidate table in
 * `docs/development/phase-6/KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md` would look like completing
 * the work and would in fact be taking an owner decision that was explicitly NOT taken. That
 * document's own §3 states the reason: what a contracted payment provider demands is a contractual
 * fact, not a technical one, and nobody in this repository knows it.
 *
 * So the emptiness is asserted two ways, which is what "both directions" means here:
 *
 *   1. THE CELL IS AN EMPTY LIST — `KycAuthority::documentKinds()` answers `[]`.
 *   2. THE EMPTINESS REFUSES — `KycDocumentStore::refusalFor()` answers `no_kinds` for those four
 *      cells (asserted by `KycAuthorityAnswersStayApartTest`, which drives the real store).
 *
 * A test on (1) alone would pass against a config whose empty array no longer reached the gate.
 *
 * AND THE LABELS ARE ASSERTED AS TRANSLATIONS, NOT AS PROSE. `KycAuthority::kindLabel()` humanises
 * a machine name it cannot translate, so `national_id` would read "National id" on a merchant's own
 * compliance screen in Arabic as well as English — HTTP 200, no error, no log line. The owner's
 * instruction names the labels as the translation keys `kyc.kind.<name>`, so every configured kind
 * must have a real entry in BOTH `resources/lang/en/kyc.php` and `resources/lang/ar/kyc.php`, and
 * the Arabic one must actually be Arabic.
 */
class KycDocumentKindsDecisionTest extends TestCase
{
    /**
     * The owner's two lists, verbatim and in order.
     *
     * IN ORDER, deliberately: the order is what a merchant reads down their upload form, and
     * `national_id` before `passport` is the owner's sequence, not an alphabetisation.
     *
     * @var array<string, list<string>>
     */
    private const OWNER_LIST = [
        KycVerification::INDIVIDUAL => [
            'national_id',
            'passport',
            'selfie_with_id',
            'proof_of_address',
        ],
        KycVerification::COMPANY => [
            'commercial_registration',
            'articles_of_association',
            'authorised_signatory_id',
            'authorisation_letter',
            'proof_of_address',
        ],
    ];

    /** The four cells the owner did NOT fill. "for now" is part of the decision, not a hedge. */
    private const STILL_EMPTY = [
        [KycVerification::INDIVIDUAL, KycAuthority::PAYMENT_PROVIDER],
        [KycVerification::INDIVIDUAL, KycAuthority::GOVERNMENT_LICENCE],
        [KycVerification::COMPANY, KycAuthority::PAYMENT_PROVIDER],
        [KycVerification::COMPANY, KycAuthority::GOVERNMENT_LICENCE],
    ];

    /**
     * THE FILLED CELLS CARRY THE OWNER'S LIST AND NOTHING ELSE.
     *
     * Read through `config()` rather than through `KycAuthority::documentKinds()` so the FILE is
     * the subject: `documentKinds()` filters out anything that is not a `[a-z0-9_]{1,64}` machine
     * name, so a typo with a capital letter would vanish from its answer and this assertion would
     * read clean against a config the product cannot use.
     */
    public function test_the_two_store_syria_cells_carry_exactly_the_owners_list(): void
    {
        foreach (self::OWNER_LIST as $subjectType => $expected) {
            $this->assertSame(
                $expected,
                config('kyc.document_kinds.' . $subjectType . '.' . KycAuthority::STORE_SYRIA),
                'config/kyc.php\'s ' . $subjectType . '.store_syria cell must carry the owner\'s '
                . 'J31 list, in the owner\'s order, and nothing else.'
            );
        }
    }

    /** And the gate agrees with the file — the machine names really survive the filter. */
    public function test_the_gate_serves_the_owners_list_for_store_syria(): void
    {
        foreach (self::OWNER_LIST as $subjectType => $expected) {
            $this->assertSame(
                $expected,
                KycAuthority::documentKinds($subjectType, KycAuthority::STORE_SYRIA),
                'every kind in the owner\'s list must be a valid machine name, or '
                . 'KycAuthority::documentKinds() silently drops it'
            );
        }
    }

    /**
     * THE FOUR OTHER CELLS ARE EMPTY ARRAYS — THE DECISION, NOT AN OVERSIGHT.
     *
     * The key must EXIST and be an empty array, rather than be absent: an absent key reads as `[]`
     * through `documentKinds()`'s default, so deleting the cell would look identical here while
     * removing the place the next decision is written and the comment that says why it is blank.
     */
    public function test_the_other_four_cells_are_empty_and_present(): void
    {
        foreach (self::STILL_EMPTY as [$subjectType, $authority]) {
            $cell = config('kyc.document_kinds.' . $subjectType . '.' . $authority, '(absent)');

            $this->assertSame(
                [],
                $cell,
                $subjectType . '.' . $authority . ' must be an EMPTY ARRAY. The owner answered J31 '
                . '"Store Syria cells only, for now." — filling this cell from the candidate table '
                . 'would be taking a decision the owner explicitly did not take. '
                . 'KYC-DOCUMENT-KINDS-FOR-OWNER-DECISION.md §3 says why: what a contracted payment '
                . 'provider demands is a contractual fact nobody in this repository knows.'
            );
        }
    }

    /** The same, through the gate, so an empty cell really reaches the refusal. */
    public function test_the_gate_serves_nothing_for_the_other_four_cells(): void
    {
        foreach (self::STILL_EMPTY as [$subjectType, $authority]) {
            $this->assertSame(
                [],
                KycAuthority::documentKinds($subjectType, $authority),
                $subjectType . '.' . $authority . ' must collect nothing'
            );
        }
    }

    /**
     * THE CENSUS CANNOT PASS BY FINDING NOTHING — the premise for every assertion above.
     *
     * Six cells, two subject types, three authorities. If a later edit restructured the config,
     * every `config()` read above would answer `null` or `[]` and three of the four tests would
     * still be satisfiable. This one fails instead.
     */
    public function test_the_config_still_has_six_cells_keyed_by_subject_type_and_authority(): void
    {
        $kinds = config('kyc.document_kinds');

        $this->assertIsArray($kinds);
        $this->assertSame(KycVerification::SUBJECT_TYPES, array_keys($kinds));

        foreach (KycVerification::SUBJECT_TYPES as $subjectType) {
            $this->assertSame(
                KycAuthority::ALL,
                array_keys($kinds[$subjectType]),
                'KYC-003 keys the list by authority as well as by subject type, so one list cannot '
                . 'stand in for another'
            );
        }
    }

    /**
     * EVERY CONFIGURED KIND HAS A REAL ENGLISH AND ARABIC LABEL.
     *
     * Not `kindLabel()` returning *something* — it always does, by humanising — but
     * `Lang::has('kyc.kind.<name>')` being true in both locales. The owner's instruction says the
     * labels ARE the translation keys, so a kind with no entry is an unimplemented half of the
     * decision that renders as plausible English on an Arabic page.
     *
     * `$fallback = false` IS THE WHOLE TEST, AND THE FIRST VERSION OMITTED IT AND WAS USELESS.
     * `Translator::has($key, $locale, $fallback = true)` defaults to TRUE, so with the Arabic entry
     * DELETED it still answered true — via the English fallback. Measured, not reasoned: the
     * mutation "remove an Arabic label" SURVIVED this assertion on its first run
     * (`tests/Support/bin/mutate-j30-j31.py`), which is precisely the failure this census exists to
     * prevent — an Arabic page rendering English words — being invisible to the census about it.
     * `KycStringsAreTranslatedTest` avoids the trap by reading the JSON file directly; a
     * `Lang::has()` census has to say which question it is asking.
     */
    public function test_every_configured_kind_has_an_english_and_an_arabic_label(): void
    {
        $missing = [];
        $kinds = $this->configuredKinds();

        /*
         * THE PREMISE. With no kind configured this census walks an empty list and reports no
         * missing label — a vacuous pass that reads exactly like a complete translation set, which
         * is how it read before `J31` was wired. The owner's two lists name EIGHT distinct kinds
         * (`proof_of_address` appears in both), so anything under that means the config regressed
         * and the assertion below is about nothing.
         */
        $this->assertCount(
            8,
            $kinds,
            'the owner\'s J31 answer names eight distinct document kinds across the two '
            . 'store_syria cells; with fewer configured this census proves nothing'
        );

        foreach ($kinds as $kind) {
            foreach (['en', 'ar'] as $locale) {
                if (! Lang::has('kyc.kind.' . $kind, $locale, false)) {
                    $missing[] = $locale . ': kyc.kind.' . $kind;
                }
            }
        }

        sort($missing);

        $this->assertSame(
            [],
            $missing,
            "These document kinds have no label, so KycAuthority::kindLabel() humanises the machine\n"
            . "name — which renders as English words on the Arabic compliance screen, with no error:\n  "
            . implode("\n  ", $missing)
        );
    }

    /** The Arabic label is Arabic, and neither label is the machine name dressed up. */
    public function test_the_labels_are_real_translations_rather_than_the_machine_name(): void
    {
        $problems = [];
        $kinds = $this->configuredKinds();

        $this->assertCount(8, $kinds, 'see the premise note on the census above');

        foreach ($kinds as $kind) {
            $humanised = ucfirst(str_replace('_', ' ', $kind));

            $arabic = (string) Lang::get('kyc.kind.' . $kind, [], 'ar');
            $english = (string) Lang::get('kyc.kind.' . $kind, [], 'en');

            if (preg_match('/\p{Arabic}/u', $arabic) !== 1) {
                $problems[] = $kind . ': the Arabic label "' . $arabic . '" carries no Arabic script';
            }

            if (trim($arabic) === '' || trim($english) === '') {
                $problems[] = $kind . ': an empty label renders as a blank, which is worse than English';
            }

            if ($arabic === $humanised) {
                $problems[] = $kind . ': the Arabic label is the humanised machine name';
            }
        }

        sort($problems);

        $this->assertSame([], $problems, implode("\n  ", $problems));
    }

    /**
     * `kindLabel()` PREFERS THE TRANSLATION — the whole point of adding them.
     *
     * The humanising fallback is asserted elsewhere (`KycScreensRenderBilinguallyTest`); this
     * asserts the other direction for a kind the owner really named, because a label that exists
     * and is not read is the same screen as no label at all.
     */
    public function test_kind_label_reads_the_translation_for_an_owner_named_kind(): void
    {
        app()->setLocale('ar');

        $label = KycAuthority::kindLabel('national_id');

        $this->assertNotSame('National id', $label, 'the Arabic page must not read the English fallback');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $label);

        app()->setLocale('en');

        $this->assertSame(
            (string) Lang::get('kyc.kind.national_id', [], 'en'),
            KycAuthority::kindLabel('national_id')
        );
    }

    /** @return list<string> every distinct kind named anywhere in the config */
    private function configuredKinds(): array
    {
        $found = [];

        foreach ((array) config('kyc.document_kinds') as $byAuthority) {
            foreach ((array) $byAuthority as $kinds) {
                foreach ((array) $kinds as $kind) {
                    $found[(string) $kind] = true;
                }
            }
        }

        $kinds = array_keys($found);
        sort($kinds);

        return $kinds;
    }
}
