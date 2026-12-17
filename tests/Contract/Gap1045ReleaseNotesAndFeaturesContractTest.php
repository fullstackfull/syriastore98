<?php

namespace Tests\Contract;

use App\Models\PlatformFeatureFlag;
use App\Models\PlatformFeatureFlagTarget;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\FeatureControl;
use App\Support\Control\MerchantFeatureExplanations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-1045` — THE TWO SURFACES THE APP COULD NOT SEE, PINNED FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/merchant-release-notes` and `GET api/admin/my-features` are new, which is exactly
 * when the contract is worth writing down. Repo B reads every field through the shape-safe helpers
 * in `network/result.dart`, so a server-side rename does not throw: it yields an EMPTY list or a
 * blank title on a screen whose whole job is to say what changed and what this account has. There
 * is no exception and no 404 — just a merchant who is told nothing, which is the state `GAP-1045`
 * describes and this file exists to stop coming back.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR THINGS ARE PINNED, AND THE LAST TWO ARE THE ONES A UNIT TEST COULD NOT SEE.
 *
 *   1. THE KEYS. `data.locale` + `data.release_notes[]` with
 *      `id/version_label/title/body/released_at`; and `data.locale` + `data.features[]` with
 *      `name/description/available/explanation/sentence`.
 *
 *   2. THE TYPES. `available` arrives as a JSON BOOLEAN and `id` as an INTEGER.
 *      `result.dart` records the measurement behind this: 132 of 353 rows red across 25 of 32
 *      response models, from a server sending a type the model did not expect.
 *
 *   3. THE ENVELOPE IS ASSERTED OVER THE **RAW BODY**, NOT OVER `data`. CLAUDE.md records a lane
 *      scoping this claim to `data` and being corrected at a cost of twelve assertions:
 *      `ApiResponser::success()` puts `max_price => 0` on EVERY envelope on this API — it defaults
 *      the parameter to `0` and gates on `isset()` — so a statement about "the whole body" that
 *      only read `data` was false about the body. The constant is pinned here rather than
 *      discovered later.
 *
 *   4. THE REFUSAL IS A 200. CLAUDE.md: `ApiResponser::error()` answers HTTP 200 with `status: 0`
 *      by default, and the shipped app **forces a logout on any 401**. So "the refusal is not a
 *      401" is a CONTRACT property of these paths and not an implementation detail.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE FEATURE PAYLOAD'S **ABSENCES** ARE PART OF THE CONTRACT, WHICH IS UNUSUAL AND DELIBERATE.
 *
 * `J47` keeps internal operational targeting private, and
 * `App\Support\Control\MerchantFeatureExplanations` removed `key` from the merchant payload rather
 * than guarding it at the view — its docblock names *"the Flutter endpoint `GAP-1045` records as
 * missing"* as the next sink the string would travel through if it were kept. This is that
 * endpoint, so the absence is asserted over the ENCODED body here: a nested key hides from
 * `array_keys()`, and a door that re-added `key` "for the app to identify a row by" would be the
 * disclosure the web screen was corrected for.
 */
class Gap1045ReleaseNotesAndFeaturesContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const RELEASE_NOTES = 'api/admin/merchant-release-notes';
    private const MY_FEATURES   = 'api/admin/my-features';

    /**
     * THE FIXTURE'S RELEASE DATE IS AN EXPLICIT CONSTANT, AND IT IS A FIX RATHER THAN A STYLE.
     *
     * This read `Carbon::now()->subDay()` in the fixture AND again in the assertion below, which
     * is a race on the SECOND HAND: `setUp()` stores one value and the assertion recomputes
     * another, so a run whose two calls straddle a tick compares `... 00:10:41` against
     * `... 00:10:42` and fails against perfectly correct code. **Measured 2026-12-17**: the pair
     * read `20 passed` on three consecutive runs and `1 failed, 19 passed` on the fourth, same
     * commit, same tree, nothing changed between them -- which is the worst possible shape,
     * because an intermittent red on a BLOCKING suite reads as somebody else's flake and gets
     * retried rather than diagnosed. CLAUDE.md records the same class as a date-DEPENDENT harness
     * whose required run read as a money regression on the 1st of the month; this is that hazard
     * one unit down, on a clock tick rather than a calendar boundary, and its remedy is the same
     * one: an explicit instant, named once and compared against itself.
     *
     * It must stay in the PAST, because `ReleaseNotes::published()` only serves a note whose
     * `released_at` has arrived.
     */
    private const RELEASED_AT = '2026-01-15 09:30:00';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        FeatureControl::forget();

        DB::table('platform_release_notes')->insert([
            'version_label' => '2.4',
            'title_en' => 'Bulk product import',
            'title_ar' => 'استيراد المنتجات بالجملة',
            'body_en' => 'You can now import a spreadsheet of products.',
            'body_ar' => 'يمكنك الآن استيراد جدول منتجات.',
            'released_at' => self::RELEASED_AT,
            'is_published' => 1,
            'created_by' => null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /** @return array{0: User, 1: Store} */
    private function merchant(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store    = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    private function asApp(User $merchant)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $merchant->createToken('auth_token')->plainTextToken
        );
    }

    /** A flag whose INTERNAL label would be a disclosure, disclosed under a merchant-facing name. */
    private function disclosedFlagFor(Store $store): PlatformFeatureFlag
    {
        $flag = PlatformFeatureFlag::create([
            'key' => 'new-checkout',
            'label' => 'early-access checkout for ring 7',
            'description' => 'internal: zq-internal-ring-7 only',
            'state' => PlatformFeatureFlag::STATE_LIMITED,
            'rollout_percentage' => 0,
            'merchant_label_en' => 'Faster checkout',
            'merchant_label_ar' => 'دفع أسرع',
            'merchant_description_en' => 'A shorter checkout for your shoppers.',
            'merchant_description_ar' => 'دفع أقصر لمشترييك.',
        ]);

        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        return $flag;
    }

    // =============================================================================================
    // the release-note door
    // =============================================================================================

    public function test_the_release_note_envelope_and_keys_are_the_ones_the_app_reads(): void
    {
        [$merchant] = $this->merchant();

        $response = $this->asApp($merchant)->getJson(self::RELEASE_NOTES);

        $response->assertStatus(200);

        $body = $response->json();

        $this->assertSame(1, $body['status'], 'The app reads `status` and treats 0 as a refusal.');
        $this->assertArrayHasKey('data', $body);

        $this->assertSame(
            ['locale', 'release_notes'],
            array_keys($body['data']),
            "The release-note payload's key set has changed. Repo B's `ReleaseNoteModel.fromJson` "
            . 'reads each of these by name through the shape-safe helpers, so a rename does not '
            . 'throw -- it yields an empty list on the one screen that says what the product now '
            . 'does.'
        );

        $row = $body['data']['release_notes'][0];

        $this->assertSame(
            ['id', 'version_label', 'title', 'body', 'released_at'],
            array_keys($row),
            "The release-note row's key set has changed."
        );

        $this->assertIsInt($row['id']);
        $this->assertIsString($row['title']);
        $this->assertNotSame('', $row['title']);
        $this->assertIsString($row['version_label']);
        $this->assertIsString(
            $row['released_at'],
            '`released_at` must arrive as a STRING, not as a serialised Carbon object. '
            . '`ReleaseNotes::published()` hands the web view a Carbon so the Blade can format it; '
            . 'this door formats it, and `toDateTimeString()` is the spelling '
            . '`api/admin/announcements` already uses for `starts_at`/`ends_at`, so the app has one '
            . 'date parser rather than two.'
        );
        $this->assertSame(
            self::RELEASED_AT,
            $row['released_at'],
            'The release date on the wire is not the stored one formatted as `Y-m-d H:i:s`.'
        );
    }

    /**
     * AND THE ENVELOPE'S OWN KEYS, OVER THE RAW BODY. See the class docblock, point 3.
     */
    public function test_the_raw_envelope_carries_the_keys_this_api_always_carries(): void
    {
        [$merchant] = $this->merchant();

        foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $path) {
            $body = $this->asApp($merchant)->getJson($path)->json();

            $keys = array_keys($body);
            sort($keys);

            $this->assertSame(
                ['data', 'max_price', 'message', 'status'],
                $keys,
                $path . "'s raw envelope is not the one every other door on this API sends. "
                . '`ApiResponser::success()` defaults `$max_price` to 0 and gates on `isset()`, so '
                . '`max_price` is on EVERY envelope here -- a claim about the whole body that reads '
                . 'only `data` is false about the body, which CLAUDE.md records costing a '
                . 'correction.'
            );

            $this->assertSame(
                0,
                $body['max_price'],
                $path . ' sends a `max_price` other than 0. No money travels on either door, and '
                . 'the constant is pinned so that a figure arriving there is a red test rather '
                . 'than a number an app might render.'
            );
        }
    }

    public function test_the_app_can_select_either_language_and_the_release_note_payload_says_which(): void
    {
        [$merchant] = $this->merchant('en');

        foreach (['en' => 'Bulk product import', 'ar' => 'استيراد المنتجات بالجملة'] as $lang => $title) {
            $response = $this->asApp($merchant)->getJson(self::RELEASE_NOTES . '?lang=' . $lang);

            $this->assertSame($lang, $response->json('data.locale'));
            $this->assertSame($title, $response->json('data.release_notes.0.title'));
        }
    }

    // =============================================================================================
    // the feature door
    // =============================================================================================

    public function test_the_feature_envelope_and_keys_are_the_ones_the_app_reads(): void
    {
        [$merchant, $store] = $this->merchant();
        $this->disclosedFlagFor($store);

        $response = $this->asApp($merchant)->getJson(self::MY_FEATURES);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $this->assertSame(
            ['locale', 'features'],
            array_keys($response->json('data')),
            "The feature payload's key set has changed."
        );

        $row = $response->json('data.features.0');

        $this->assertSame(
            ['name', 'description', 'available', 'explanation', 'sentence'],
            array_keys($row),
            "The feature row's key set has changed. `explanation` is the STABLE identifier the app "
            . 'branches on and `sentence` is the server-rendered words for an app that does not '
            . 'know the identifier yet -- both, because a client that compiled the vocabulary in '
            . 'would show the wrong words after a server-side wording change, and a client given '
            . 'only prose could not style the two states differently.'
        );

        $this->assertIsBool(
            $row['available'],
            '`available` must be a JSON boolean. The app reads it as `== true`, and the decision '
            . 'is the SERVER\'s -- four internal refusal reasons collapse to one answer, which is '
            . 'the whole of `J47`.'
        );
        $this->assertTrue($row['available']);
        $this->assertSame('Faster checkout', $row['name']);
        $this->assertSame(MerchantFeatureExplanations::AVAILABLE, $row['explanation']);
        $this->assertSame('This is available on your account.', $row['sentence']);
    }

    /**
     * THE VOCABULARY IS THE SERVER'S AND IT IS EXACTLY TWO WORDS.
     *
     * The app branches on `explanation`, so a third identifier would render as whichever branch the
     * app treats as its default — silently, on the one screen a merchant reads to find out what
     * their account has.
     */
    public function test_the_explanation_vocabulary_is_the_two_identifiers_the_app_branches_on(): void
    {
        [$withIt, $itsStore] = $this->merchant();
        [$withoutIt]         = $this->merchant();

        $this->disclosedFlagFor($itsStore);

        foreach ([$withIt, $withoutIt] as $principal) {
            $explanations = array_column(
                (array) $this->asApp($principal)->getJson(self::MY_FEATURES)->json('data.features'),
                'explanation'
            );

            $this->assertNotSame([], $explanations, 'premise: this principal was served a row.');

            $this->assertSame(
                [],
                array_values(array_diff($explanations, [
                    MerchantFeatureExplanations::AVAILABLE,
                    MerchantFeatureExplanations::NOT_AVAILABLE,
                ])),
                'An `explanation` outside the two-word vocabulary reached the app. A third value '
                . 'is a leak the moment it distinguishes two internal reasons, and it renders as '
                . 'the app\'s default branch with no error anywhere.'
            );
        }
    }

    /**
     * THE ABSENCES, OVER THE ENCODED BODY. See the class docblock's closing paragraph.
     */
    public function test_the_feature_payload_carries_no_operator_authored_identifier(): void
    {
        [$merchant, $store] = $this->merchant();
        $this->disclosedFlagFor($store);

        $encoded = (string) $this->asApp($merchant)->getJson(self::MY_FEATURES)->getContent();

        $this->assertStringContainsString('Faster checkout', $encoded,
            'premise: the merchant really was served the disclosed feature, or every absence '
            . 'below is vacuous.');

        foreach ([
            'new-checkout' => 'the operator\'s own flag `key`',
            'ring 7' => 'the internal `label`',
            'zq-internal-ring-7' => 'the internal `description`',
            'rollout_percentage' => 'the rollout column',
            'audience_key' => 'an audience key',
        ] as $forbidden => $what) {
            $this->assertStringNotContainsString(
                $forbidden,
                $encoded,
                'The app payload carries ' . $what . ' (' . $forbidden . '). '
                . '`MerchantFeatureExplanations` removed `key` from the merchant payload rather '
                . 'than guarding it at the view, naming THIS endpoint as the next sink it would '
                . 'travel through. A merchant identifies a feature by the words the operator wrote '
                . 'for them.'
            );
        }
    }

    public function test_the_app_can_select_either_language_and_the_feature_payload_says_which(): void
    {
        [$merchant, $store] = $this->merchant('en');
        $this->disclosedFlagFor($store);

        foreach ([
            'en' => ['Faster checkout', 'This is available on your account.'],
            'ar' => ['دفع أسرع', 'هذه متاحة في حسابك.'],
        ] as $lang => [$name, $sentence]) {
            $response = $this->asApp($merchant)->getJson(self::MY_FEATURES . '?lang=' . $lang);

            $this->assertSame($lang, $response->json('data.locale'));
            $this->assertSame($name, $response->json('data.features.0.name'));
            $this->assertSame(
                $sentence,
                $response->json('data.features.0.sentence'),
                'The `sentence` is not rendered in the language the app ASKED FOR. `__()` resolves '
                . 'against the application locale unless a locale is passed, and the app\'s '
                . 'language is a DEVICE choice the server cannot otherwise know -- so an Arabic '
                . 'merchant whose `users.language` still says `en` would read an English sentence '
                . 'beside an Arabic feature name.'
            );
        }
    }

    // =============================================================================================
    // the property that protects an installed app
    // =============================================================================================

    public function test_a_refusal_is_a_200_and_never_a_401(): void
    {
        [, $store] = $this->merchant();

        $customer = \App\Models\Customer::forceCreate([
            'first_name' => 'Contract',
            'last_name' => 'Probe',
            'email' => 'gap1045' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        foreach ([self::RELEASE_NOTES, self::MY_FEATURES] as $path) {
            $response = $this->withHeader(
                'Authorization',
                'Bearer ' . $customer->createToken('auth_token')->plainTextToken
            )->getJson($path);

            $this->assertSame(
                200,
                $response->getStatusCode(),
                $path . ' answered a non-merchant with a status other than 200. The shipped '
                . 'Flutter app force-logs-out on any 401, so a 401 here would log a merchant out '
                . 'of the app because a shopper\'s token reached a merchant surface.'
            );
            $this->assertSame(0, $response->json('status'));
        }
    }
}
