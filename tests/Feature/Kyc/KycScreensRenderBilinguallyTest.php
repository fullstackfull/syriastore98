<?php

namespace Tests\Feature\Kyc;

use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycDocumentStore;
use App\Services\Kyc\KycReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\AssertsKycScreens;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * THE THREE VERIFICATION SCREENS, RENDERED IN ARABIC (RTL) AND ENGLISH (LTR).
 * =================================================================================================
 *
 * THIS IS NOT A DESIGN REVIEW. It is the set of failures that are INVISIBLE in the source and that
 * this project has paid for more than once:
 *
 *   AN EMPTY CONTENT AREA        A view written in the `<x-*-layout>` slot shape renders perfect
 *                                chrome and HTTP 200 with NOTHING in it, because the WorkDo layouts
 *                                `@yield` and contain zero `$slot` references — measured 2026-11-10
 *                                in all four language/theme combinations. A status-code assertion
 *                                photographs that as success, so every assertion here names a
 *                                string that must be ON THE PAGE.
 *   A BLADE COMPILER 500         Three measured 500s in this repository, none of whose messages
 *                                mentioned a comment: `storeUncompiledBlocks()` runs before
 *                                `compileComments()`, so a raw-PHP directive's name inside a
 *                                `{{-- --}}` comment opens a raw block to the next closing
 *                                directive. These views carry long comments, so they are rendered
 *                                rather than read.
 *   A RAW TRANSLATION KEY        `__('kyc.kind.commercial_register')` with no translation returns
 *                                THE KEY, so a merchant would read `kyc.kind.commercial_register`
 *                                on their own compliance screen. The document kinds are
 *                                owner-decided and cannot be shipped translated, so
 *                                `KycAuthority::kindLabel()` humanises what it cannot translate —
 *                                and both directions are asserted below.
 *   A HARD-CODED DIRECTION       The layout forces `dir` from the principal's `lang`; a directional
 *                                margin or a literal `dir="ltr"` in a view would survive that
 *                                silently. Asserted on the rendered document.
 *
 * WHAT IT DOES NOT CLAIM: that the Arabic reads like Arabic, or that the contrast passes. Those are
 * human review and a contrast harness respectively, and this project records that a quick colour
 * probe is NOT the instrument.
 */
class KycScreensRenderBilinguallyTest extends SecurityTestCase
{
    use AssertsKycScreens;
    use MakesKycFixtures;
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    /**
     * @dataProvider locales
     */
    public function test_the_merchants_screen_renders_in_both_directions(string $locale): void
    {
        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);

        [$merchant, $store] = $this->kycMerchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        KycDocumentStore::store($record, $this->kycPngUpload('register.png'), 'commercial_register', $merchant);

        $response = $this->actingAs($merchant->fresh())->get('/verification');

        $response->assertStatus(200);

        $html = $response->getContent();

        $this->assertDirection($locale, $html);

        // The content area is really populated — the slot-layout trap.
        $this->assertStringContainsString('Commercial register', $html, 'the document list is empty');
        $this->assertStringContainsString('name="document"', $html, 'the upload form is absent');

        $this->assertNoRawTranslationKeys($html);
    }

    /**
     * @dataProvider locales
     */
    public function test_the_operator_queue_renders_in_both_directions(string $locale): void
    {
        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);

        $operator = $this->makePlatformAdmin(['language' => $locale]);
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);
        KycReview::submit($record->fresh(), $merchant);

        $response = $this->actingAs($operator)->get('/platform/verification');

        $response->assertStatus(200);

        $html = $response->getContent();

        $this->assertDirection($locale, $html);
        $this->assertStringContainsString($store->name, $html, 'the queue row is missing');
        $this->assertStringContainsString('name="decision"', $html, 'the decision form is absent');
        $this->assertNoRawTranslationKeys($html);
    }

    /**
     * `J31`'s VALIDITY PERIOD HAS TO BE READABLE, IN THE READER'S OWN LANGUAGE, ON BOTH SCREENS.
     *
     * A setting a merchant cannot read is not a policy they can plan around, and the Arabic half is
     * where this fails silently: `trans_choice` falls back to ENGLISH for a key missing from
     * `ar.json`, so the sentence renders, the page is 200, and the only symptom is English prose on
     * an Arabic page. `mutate-j31-validity.py` drives exactly that by deleting the Arabic entry.
     *
     * @dataProvider locales
     */
    public function test_the_validity_period_is_stated_on_both_screens_in_both_languages(string $locale): void
    {
        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);

        [$merchant, $store] = $this->kycMerchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        KycDocumentStore::store($record, $this->kycPngUpload('register.png'), 'commercial_register', $merchant);
        KycReview::submit($record->fresh(), $merchant);

        $expected = $locale === 'ar' ? 'صالح لمدة سنة واحدة بعد الموافقة.' : 'Valid for one year after approval.';
        $expectedNone = $locale === 'ar' ? 'لا يوجد تجديد دوري' : 'No periodic renewal';

        /* THE MERCHANT'S SCREEN — every authority's policy, including the two that have none. */
        $merchantHtml = $this->actingAs($merchant->fresh())->get('/verification')->getContent();

        $this->assertStringContainsString('data-ss-kyc-validity="store_syria"', $merchantHtml);
        $this->assertStringContainsString($expected, $merchantHtml,
            'the merchant cannot read how long their own verification lasts');
        $this->assertStringContainsString($expectedNone, $merchantHtml,
            'an authority with NO platform period must say so in words — printing nothing reads as '
            . '"nothing is known about renewal", which is the state this closes');

        /* THE OPERATOR'S FORM — what leaving the date blank will do. */
        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $queueHtml = $this->actingAs($operator)->get('/platform/verification')->getContent();

        $this->assertStringContainsString($expected, $queueHtml,
            'the approve form does not say what a blank date applies, which is how "forever" '
            . 'became the shipped default in the first place');
        $this->assertStringContainsString('aria-describedby="kyc-record-expires-help-', $queueHtml,
            'the help text must be programmatically associated with the date field, not merely '
            . 'next to it');

        $this->assertNoRawTranslationKeys($merchantHtml);
        $this->assertNoRawTranslationKeys($queueHtml);
    }

    /**
     * `J31`'s DELEGATION SECTION, IN BOTH LANGUAGES AND BOTH DIRECTIONS.
     *
     * THE ARABIC HALF IS WHERE THIS FAILS SILENTLY, which is why the expected strings are the
     * ARABIC sentences rather than the keys: `__()` returns the KEY itself when `ar.json` has no
     * entry, and the key here is an English sentence — so a missing translation renders English
     * prose on an Arabic page at HTTP 200, with no error anywhere. `assertNoRawTranslationKeys()`
     * cannot see it either, because the key IS readable English.
     *
     * AND THE FORM'S OWN STATE IS ASSERTED, not just its presence: the required marker (the design
     * system's `ss-label__required`, which `RequiredFieldMarkerTest` ratchets across the merchant
     * tree) and the `aria-describedby` tying the email field to its help text. A form that renders
     * in both languages and announces neither constraint is not a finished surface.
     *
     * @dataProvider locales
     */
    public function test_the_delegation_section_renders_in_both_directions(string $locale): void
    {
        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $expected = $locale === 'ar' ? 'من يجوز له مراجعة التوثيقات' : 'Who may review verifications';
        $expectedConjunction = $locale === 'ar'
            ? 'يلزم أمران معًا'
            : 'Two things are needed together';
        $expectedConflict = $locale === 'ar'
            ? 'لا يجوز لأحد مراجعة توثيق يخص متجرًا يملكه'
            : 'Nobody may review a verification belonging to a store they own';

        $html = $this->actingAs($operator)->get('/platform/verification')->getContent();

        $this->assertDirection($locale, $html);

        $this->assertStringContainsString('id="kyc-reviewers"', $html, 'the delegation section is absent');
        $this->assertStringContainsString($expected, $html);
        $this->assertStringContainsString($expectedConjunction, $html,
            'the screen must say that the permission and the delegation are needed TOGETHER — a '
            . 'half-made delegation grants nothing, and an operator who is not told reads the '
            . 'feature as broken');
        $this->assertStringContainsString($expectedConflict, $html,
            'the self-tenant refusal is a rule the operator has to know before delegating, not a '
            . 'surprise at decision time');

        $this->assertStringContainsString('name="email"', $html, 'the grant form is absent');
        $this->assertStringContainsString('name="authority"', $html);
        $this->assertStringContainsString('ss-label__required', $html,
            'the two required fields must carry the design system\'s required marker');
        $this->assertStringContainsString('aria-describedby="kyc-reviewer-email-help"', $html,
            'the help text must be programmatically associated with the field, not merely beside it');

        $this->assertNoRawTranslationKeys($html);
    }

    /**
     * @dataProvider locales
     */
    public function test_the_access_log_screen_renders_in_both_directions(string $locale): void
    {
        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);

        $operator = $this->makePlatformAdmin();
        [$merchant, $store] = $this->kycMerchantWithStore();
        $merchant->language = $locale;
        $merchant->save();

        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $document = KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);

        // One operator read, so the screen has something to show and the "who" column is exercised.
        KycDocumentStore::readForActor($document, $operator);

        $response = $this->actingAs($merchant->fresh())
            ->get('/verification/documents/' . $document->id . '/access-log');

        $response->assertStatus(200);

        $html = $response->getContent();

        $this->assertDirection($locale, $html);
        $this->assertStringContainsString('<table', $html, 'the trail table is absent');

        /*
         * THE LABEL IS ASSERTED IN THE LOCALE'S OWN WORDS, and the first version of this assertion
         * looked for the literal `Store Syria` in both. It passed in Arabic too — the LAYOUT prints
         * the site name — so it was not measuring this screen's cell at all. The label is what the
         * merchant reads about who opened their passport scan, so it is asserted as rendered.
         */
        $expectedLabel = $locale === 'ar' ? 'ستور سوريا' : 'Store Syria';

        $this->assertStringContainsString(
            '<td>' . $expectedLabel . '</td>',
            $html,
            'an operator read must be attributed to the platform, in the reader\'s own language, '
            . 'and never to a named account'
        );

        $this->assertStringNotContainsString(
            (string) $operator->name,
            $html,
            'a compliance screen is not a staff directory'
        );
        $this->assertNoRawTranslationKeys($html);
    }

    /** The humanised fallback, and the translated key when one exists — both directions. */
    public function test_a_document_kind_never_renders_as_a_dotted_key(): void
    {
        $this->assertSame(
            'Commercial register',
            KycAuthority::kindLabel('commercial_register'),
            'with no translation the machine name must be humanised, never printed as a key'
        );

        app('translator')->addLines(['kyc.kind.commercial_register' => 'السجل التجاري'], 'ar');
        app()->setLocale('ar');

        $this->assertSame(
            'السجل التجاري',
            KycAuthority::kindLabel('commercial_register'),
            'a translation, once supplied, must win over the fallback'
        );
    }

    /**
     * THE UPLOAD FORM TELLS THE MERCHANT WHICH KIND BELONGS TO WHICH VERIFICATION.
     *
     * A CONSEQUENCE OF `J31`, AND IT ARRIVED AS A DEFECT. Until 2026-11-30 every cell of
     * `config('kyc.document_kinds')` was empty, so this `<select>` rendered nothing and its shape
     * could not be wrong. With the owner's two lists in force the ORIGINAL shape -- one flat list
     * over every subject type and authority -- renders **nine options with `Proof of address`
     * twice**, because that kind is in both `store_syria` cells, and gives the merchant no way to
     * tell which of two identical labels goes with the subject type they picked above. It also
     * offers combinations the server refuses: `national_id` is an `individual` kind, so choosing it
     * beside "A company" is an `unknown_kind` refusal the form invited.
     *
     * So the options are GROUPED, one `<optgroup>` per subject type and authority, labelled with
     * both. That is the smallest change that makes the duplicate meaningful rather than confusing,
     * and it needs no JavaScript -- which matters, because this form is Blade and Bootstrap with no
     * build step.
     *
     * THE ASSERTION IS PER GROUP, NOT PER DOCUMENT. The same kind legitimately appears in two
     * groups (that is the owner's list); what must never happen is the same kind twice inside ONE
     * group, or an option loose outside every group.
     */
    public function test_the_upload_form_groups_each_kind_under_its_subject_type_and_authority(): void
    {
        Storage::fake('kyc');

        [$merchant] = $this->kycMerchantWithStore();

        $html = $this->actingAs($merchant)->get('/verification')->getContent();

        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        $select = null;

        foreach ($document->getElementsByTagName('select') as $candidate) {
            if ($candidate->getAttribute('name') === 'document_kind') {
                $select = $candidate;
                break;
            }
        }

        $this->assertNotNull($select, 'the document-kind select is not on the page at all');

        /* THE PREMISE: the owner's lists really reached the form. Eight distinct kinds across the
           two cells, nine options in all because `proof_of_address` is in both. */
        $options = $select->getElementsByTagName('option');

        $this->assertSame(
            9,
            $options->length,
            'the form no longer offers the owner\'s J31 lists, so the grouping assertion below is '
            . 'about nothing'
        );

        $loose = 0;
        $perGroup = [];

        foreach ($options as $option) {
            $parent = $option->parentNode;

            if (! $parent instanceof \DOMElement || $parent->tagName !== 'optgroup') {
                $loose++;

                continue;
            }

            $label = $parent->getAttribute('label');
            $perGroup[$label][] = $option->getAttribute('value');
        }

        $this->assertSame(
            0,
            $loose,
            'a document kind is offered outside any group, so the merchant cannot tell which '
            . 'verification it belongs to'
        );

        $this->assertCount(
            2,
            $perGroup,
            'J31 filled exactly two cells, so there must be exactly two groups; an empty cell must '
            . 'not render an empty group'
        );

        foreach ($perGroup as $label => $values) {
            $this->assertSame(
                array_values(array_unique($values)),
                $values,
                'the group "' . $label . '" offers the same document kind twice'
            );

            $this->assertNotSame('', trim($label), 'a group with no label is worse than no group');
        }
    }

    /*
     * `assertDirection()` and `assertNoRawTranslationKeys()` moved to
     * `Tests\Support\Kyc\AssertsKycScreens` on 2026-12-06, unchanged, when
     * `OperatorSeesTheVerifiedPopulationTest` needed the same two assertions — extracted rather
     * than copied, for the reason that trait's docblock gives.
     */
}
