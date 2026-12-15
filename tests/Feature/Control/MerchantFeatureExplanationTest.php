<?php

namespace Tests\Feature\Control;

use App\Models\PlatformFeatureFlag;
use App\Models\PlatformFeatureFlagTarget;
use App\Models\PlatformPilotGroupMember;
use App\Models\Store;
use App\Models\User;
use App\Support\Control\FeatureControl;
use App\Support\Control\MerchantFeatureExplanations;
use App\Support\Control\PlatformChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `J47` — THE MERCHANT GETS AN ACCURATE ANSWER AND LEARNS NOTHING INTERNAL.
 * =================================================================================================
 *
 * > `J47` — Keep internal pilot membership details private **unless explicitly intended for
 * > merchant disclosure**. Merchants should receive accurate explanations of their available
 * > features without exposing internal operational targeting.
 *
 * Two obligations pulling opposite ways, so this file drives both and the hard cases are the ones
 * where satisfying one would break the other.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR WAYS THIS COULD LEAK, EACH WITH ITS OWN CASE.
 *
 *   1. **THROUGH A NAME.** `platform_feature_flags.label` is the OPERATOR's shorthand, and a
 *      merchant screen built on it would publish *"early-access checkout for ring 7"* to the reader
 *      it names. Asserted: the internal label never reaches a merchant, and a feature with no
 *      merchant-facing copy does not appear at all.
 *   2. **THROUGH A DISTINGUISHABLE REASON.** `FeatureControl::decide()` can refuse for four
 *      different internal reasons. If the merchant's sentence differed between them, two merchants
 *      comparing notes could reconstruct the targeting WITHOUT ever learning a group's name.
 *      Asserted: all four produce byte-identical output.
 *   3. **THROUGH THE VOCABULARY GROWING.** A third sentence is a leak the moment it separates two
 *      internal reasons. Asserted: the vocabulary is exactly two, in both directions.
 *   4. **THROUGH REQUEST INPUT.** A merchant who could pass a store id would read another tenant's
 *      availability — a tenant breach and the disclosure `J47` forbids in one request. Asserted:
 *      the handler takes no arguments, and the screen answers for the principal's own store.
 *
 * AND THE OTHER OBLIGATION, WHICH A PRIVACY-ONLY TEST WOULD LET ROT: the merchant must actually be
 * TOLD something. Every absence assertion here is paired with a positive control through the same
 * door, so "nothing leaked" can never be satisfied by a screen that says nothing at all.
 *
 * WHAT THIS CANNOT ASSERT, STATED RATHER THAN IMPLIED. A merchant who has a feature and whose
 * neighbour does not can still infer that *some* rule separates them. That inference is inherent in
 * per-store availability; what is removable, and is asserted removed, is the axis, the group, the
 * bucket, the percentage, and whether the exclusion was deliberate.
 */
class MerchantFeatureExplanationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private bool $idsBurned = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        FeatureControl::forget();
    }

    /** @return array{0: User, 1: Store} */
    private function aTenantWhoseIds(): array
    {
        if (! $this->idsBurned) {
            $this->idsBurned = true;
            $this->makeTenant();
            $this->makeMerchant();
        }

        [$merchant, $store] = $this->makeTenant();

        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();
        Cache::forget('admin_details');

        $this->assertGreaterThan(1, (int) $store->id, 'Premise: the store under test is not store 1.');
        $this->assertNotSame((int) $merchant->id, (int) $store->id, 'Premise: store id != owner id.');

        return [User::find($merchant->id), $store];
    }

    private function operator(): User
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator']);
        $this->makeStore($operator, ['default_language' => 'en']);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    /**
     * A flag with an INTERNAL label that would be a disclosure if it ever reached a merchant.
     *
     * The internal label names a ring and a number, which is what makes case 1 above a real test
     * rather than a tautology: if the merchant screen printed `label`, this string would be on it.
     */
    private function flag(array $attributes = []): PlatformFeatureFlag
    {
        $flag = PlatformFeatureFlag::create(array_merge([
            'key' => 'new-checkout',
            'label' => 'early-access checkout for ring 7',
            'description' => 'internal: zq-internal-ring-7 only, see the rollout plan',
            'state' => PlatformFeatureFlag::STATE_LIMITED,
            'rollout_percentage' => 0,
        ], $attributes));

        FeatureControl::forget();

        return $flag;
    }

    private function disclose(PlatformFeatureFlag $flag, string $name = 'Faster checkout'): void
    {
        $flag->fill([
            'merchant_label_en' => $name,
            'merchant_label_ar' => 'دفع أسرع',
            'merchant_description_en' => 'A shorter checkout for your shoppers.',
            'merchant_description_ar' => 'دفع أقصر لمشترييك.',
        ])->save();

        FeatureControl::forget();
    }

    /**
     * The one list row whose heading carries `$name`, as readable text, with the name removed.
     *
     * WHY THIS EXISTS, AND IT IS A DEFECT THIS FILE SHIPPED AND A MUTATION FOUND. The refusal-reason
     * comparison below used `preg_match` for the FIRST `<h3>` on the page. Its four cases each add a
     * flag and the flags ACCUMULATE, so by the fourth iteration the merchant screen listed four
     * features and every iteration extracted the SAME row -- the first one. The test compared four
     * copies of one string and passed, and a mutation that gave the rollout cases their own sentence
     * SURVIVED it. CLAUDE.md names the class exactly: *"The test cannot tell the two readings
     * apart… When a mutation survives, do not weaken the mutation; ask what input would make the two
     * behaviours disagree."*
     *
     * So the row is found BY ITS OWN NAME, the name is then removed, and what is compared is the
     * badge plus the sentence -- the part that must not vary. `assertCount(1, …)` is the guard that
     * makes the lookup unambiguous: two features sharing a merchant-facing name would silently
     * reintroduce the same ambiguity.
     */
    private function rowFor(User $merchant, string $name): string
    {
        $block = $this->featureBlock($merchant);

        preg_match_all('/<li class="mb-3">(.*?)<\/li>/s', $block, $matches);

        $mine = array_values(array_filter(
            $matches[1] ?? [],
            static fn (string $row): bool => str_contains($row, $name)
        ));

        $this->assertCount(1, $mine,
            'Expected exactly one feature row naming "' . $name . '" and found ' . count($mine)
            . '. A lookup that matches none compares empty strings; one that matches several '
            . 'compares whichever came first, which is the ambiguity this helper exists to remove.');

        $text = trim(preg_replace('/\s+/', ' ', strip_tags($mine[0])));

        $this->assertStringContainsString($name, $text,
            'Premise: stripping the tags left the row\'s readable text, or the comparison below is '
            . 'between two empty strings.');

        return trim(str_replace($name, '', $text));
    }

    private function screen(User $merchant): string
    {
        $response = $this->actingAs($merchant)->get(route('merchant.features'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'The my-features route answered 404, so every assertion here would be vacuous.');

        $response->assertOk();

        return (string) $response->getContent();
    }

    /**
     * JUST THE FEATURE LIST, because an absence asserted over a whole panel page is not an absence.
     *
     * MEASURED, AND IT COST THREE RED TESTS BEFORE IT WAS WRITTEN. `assertStringNotContainsString`
     * over the full response reported the word "ring" present (the chrome's own markup contains
     * `ordering`, `string`, `settings`), the number `37` present, and the store id `2` present --
     * all in the vendored layout, none in the feature list. CLAUDE.md states the rule and the
     * reason: *"Scope the search to the block too: an assertion over a whole 7,000-line stylesheet
     * answers 'does this string exist anywhere'"*, and a mutation dropping one component's rule
     * survived because another component had the same one.
     *
     * The caller still asserts something POSITIVE inside the block, so a scoped absence cannot be
     * satisfied by an empty region -- which is the failure mode scoping introduces.
     */
    private function featureBlock(User $merchant): string
    {
        $body = $this->screen($merchant);

        $from = strpos($body, 'ss-feature-list');
        $to = $from === false ? false : strpos($body, 'ss-feature-list-end', $from);

        if ($from === false || $to === false) {
            return '';
        }

        return substr($body, $from, $to - $from);
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the vocabulary
    // ---------------------------------------------------------------------------------------------

    /**
     * EXACTLY TWO SENTENCES, ASSERTED IN BOTH DIRECTIONS.
     *
     * The count is the control: a third entry is a leak the moment it distinguishes two internal
     * reasons, so adding one has to turn this red and make somebody read `J47` first. Asserted both
     * ways — the two that must be there, and that there is nothing else.
     */
    #[Test]
    public function test_the_explanation_vocabulary_is_exactly_two_entries(): void
    {
        $this->assertCount(2, MerchantFeatureExplanations::EXPLANATIONS,
            'The merchant explanation vocabulary has ' . count(MerchantFeatureExplanations::EXPLANATIONS)
            . ' entries. It is two on purpose: a third sentence separates two internal reasons, and '
            . 'two merchants comparing notes can then reconstruct the targeting. Read J47 before '
            . 'adding one.');

        $this->assertSame(
            [MerchantFeatureExplanations::AVAILABLE, MerchantFeatureExplanations::NOT_AVAILABLE],
            array_keys(MerchantFeatureExplanations::EXPLANATIONS)
        );

        foreach (MerchantFeatureExplanations::EXPLANATIONS as $key => $sentence) {
            $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
            $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

            $this->assertArrayHasKey($sentence, $en ?? [], 'Undeclared English sentence: ' . $sentence);
            $this->assertArrayHasKey($sentence, $ar ?? [], 'Undeclared Arabic sentence: ' . $sentence);

            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $ar[$sentence],
                'The Arabic entry for "' . $sentence . '" carries no Arabic script, so an '
                . 'Arabic-reading merchant gets the English sentence.');
        }
    }

    /** AN UNKNOWN OUTCOME DOES NOT PRINT AS ITSELF. `__()` returns its own argument. */
    #[Test]
    public function test_an_unknown_outcome_falls_back_to_a_declared_sentence(): void
    {
        $this->assertSame(
            MerchantFeatureExplanations::EXPLANATIONS[MerchantFeatureExplanations::NOT_AVAILABLE],
            MerchantFeatureExplanations::sentenceFor('something_nobody_declared'),
            'An unknown outcome did not fall back to a declared sentence. __() returns its own '
            . 'argument when nothing is declared, so a typo would print the raw identifier to a '
            . 'merchant in both languages.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the name
    // ---------------------------------------------------------------------------------------------

    /**
     * A FEATURE NOBODY DISCLOSED IS INVISIBLE — not listed as unavailable, not listed at all.
     *
     * This is `J47`'s *"unless explicitly intended for merchant disclosure"*: the merchant learns
     * neither the feature's internal name, nor that it exists, nor whether they have it.
     */
    #[Test]
    public function test_an_undisclosed_feature_is_invisible_to_a_merchant(): void
    {
        [$merchant, $store] = $this->aTenantWhoseIds();
        $flag = $this->flag();

        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);

        $this->assertTrue(FeatureControl::decide('new-checkout', (int) $store->id)->isAllowed(),
            'Premise: the feature really IS allowed for this store, so its absence from the screen '
            . 'is the disclosure rule and not the resolver refusing it.');

        $screen = $this->screen($merchant);

        $this->assertStringNotContainsString('early-access checkout for ring 7', $screen,
            'The operator\'s INTERNAL label reached a merchant. It names a ring and a number: the '
            . 'reader would learn that rings exist, that there are several, and which one they are '
            . 'in. That is J47\'s disclosure arriving through a name.');

        $this->assertStringNotContainsString('zq-internal-ring-7', $screen,
            'The internal description reached a merchant.');

        $this->assertStringNotContainsString('new-checkout', $screen,
            'The flag KEY reached a merchant. A key is an internal identifier too.');

        $this->assertStringContainsString('Nothing to show here yet', $screen,
            'With one undisclosed feature the merchant should see the empty state. Seeing something '
            . 'else means the row was filtered somewhere that also hid the empty case.');

        /* THE CONTROL: disclosed, the same feature and the same merchant DO produce a row -- so the
           absences above are the disclosure rule, not a screen that lists nothing. */
        $this->disclose($flag);

        $disclosed = $this->screen($merchant);

        $this->assertStringContainsString('Faster checkout', $disclosed,
            'Control: a disclosed feature must reach the merchant, or every absence in this file '
            . 'is satisfied by a screen that renders no features at all.');

        $this->assertStringNotContainsString('early-access checkout for ring 7', $disclosed,
            'The internal label appeared alongside the merchant-facing one. Disclosure replaces the '
            . 'words a merchant reads; it does not add the operator\'s own to them.');
    }

    /** THE ARABIC MERCHANT READS THE ARABIC COPY, and the fallback runs in both directions. */
    #[Test]
    public function test_the_merchant_copy_is_localised_and_falls_back_in_both_directions(): void
    {
        [$arabicMerchant, $store] = $this->aTenantWhoseIds();
        $arabicMerchant->language = 'ar';
        $arabicMerchant->save();
        (new User)->flushCache();

        $flag = $this->flag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        $this->disclose($flag);

        $this->assertStringContainsString('دفع أسرع', $this->screen(User::find($arabicMerchant->id)),
            'The Arabic merchant did not read the Arabic merchant-facing name.');

        /* ENGLISH ONLY: the Arabic reader still gets something rather than nothing. */
        $flag->fill(['merchant_label_ar' => null, 'merchant_description_ar' => null])->save();
        FeatureControl::forget();

        $this->assertStringContainsString('Faster checkout', $this->screen(User::find($arabicMerchant->id)),
            'With no Arabic copy the Arabic merchant saw nothing. An Arabic merchant told NOTHING '
            . 'about a feature they have is worse than being told in English.');

        /* AND BOTH EMPTY MEANS NOT DISCLOSED -- which is NOT the same as falling back further. */
        $flag->fill(['merchant_label_en' => null])->save();
        FeatureControl::forget();

        $screen = $this->screen(User::find($arabicMerchant->id));

        $this->assertStringNotContainsString('Faster checkout', $screen);
        $this->assertStringNotContainsString('early-access checkout for ring 7', $screen,
            'With both merchant labels cleared the resolver fell back to the INTERNAL label. '
            . 'Clearing the copy must undisclose the feature, not reveal the operator\'s own words.');
    }

    // ---------------------------------------------------------------------------------------------
    // 2. the reason -- the case that matters most
    // ---------------------------------------------------------------------------------------------

    /**
     * FOUR DIFFERENT INTERNAL REASONS, ONE IDENTICAL MERCHANT ANSWER, COMPARED BYTE FOR BYTE.
     *
     * `FeatureControl::decide()`'s refusal steps:
     *
     *     step 2   the flag's kill switch is off for everybody
     *     step 3   a DENY target names this store
     *     step 5a  the flag is `limited` and no ALLOW target names it
     *     step 5b  it fell outside the rollout percentage
     *
     * Each is built for real — not simulated — and the merchant's row is extracted and compared.
     * If any two differed, a merchant could tell a deliberate exclusion from a staged release, and
     * two merchants comparing notes could reconstruct the targeting between them without ever
     * learning a group's name. That reconstruction is what `J47` is about.
     *
     * THE PREMISE IS ASSERTED PER CASE: each scenario is confirmed to be REFUSED for the reason it
     * claims, through `decide()`, before the merchant's row is read. Four cases that all happened
     * to be allowed would produce four identical rows and pass this test while proving nothing.
     */
    #[Test]
    public function test_every_internal_refusal_reason_gives_the_merchant_the_same_answer(): void
    {
        $rows = [];

        foreach (['kill switch', 'deny target', 'no allow target', 'outside the rollout'] as $reason) {
            [$merchant, $store] = $this->aTenantWhoseIds();

            $key = 'f-' . str_replace(' ', '-', $reason);

            $state = match ($reason) {
                'kill switch' => PlatformFeatureFlag::STATE_OFF,
                'deny target' => PlatformFeatureFlag::STATE_ON,
                default => PlatformFeatureFlag::STATE_LIMITED,
            };

            $flag = $this->flag([
                'key' => $key,
                'label' => 'internal name for ' . $reason,
                'state' => $state,
                /* `1` rather than `0`: with a 0 percentage, step 5b is never consulted at all, so
                   "outside the rollout" and "no allow target" would be the SAME refusal and the
                   comparison would be two copies of one case. CLAUDE.md's ninth way a test passes
                   for the wrong reason: a fixture in which the two readings coincide. */
                'rollout_percentage' => $reason === 'outside the rollout' ? 1 : 0,
            ]);

            if ($reason === 'deny target') {
                FeatureControl::deny($key, PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
            }

            if ($reason === 'outside the rollout') {
                /* The store must really be OUTSIDE a 1% rollout. `bucket()` is public precisely so
                   a test can read it rather than reimplement the hash. */
                $this->assertGreaterThanOrEqual(1, FeatureControl::bucket($key, (int) $store->id),
                    'Premise: this store falls outside a 1% rollout for ' . $key . '. If its '
                    . 'bucket were 0 the feature would be ALLOWED and this case would not be a '
                    . 'refusal at all.');
            }

            /*
             * A DISTINCT MERCHANT-FACING NAME PER CASE, because the flags ACCUMULATE across the
             * four iterations and every merchant sees all of them. Without this, `rowFor()` cannot
             * tell which row belongs to this case -- which is exactly the ambiguity that made an
             * earlier version of this test compare four copies of one row and survive a mutation
             * that gave the rollout cases their own sentence. `rowFor()`'s docblock has the whole
             * account.
             */
            $name = 'Feature for the ' . $reason . ' case';

            $this->disclose($flag, $name);
            FeatureControl::forget();

            $this->assertTrue(FeatureControl::decide($key, (int) $store->id)->isDenied(),
                'Premise: ' . $reason . ' really refuses this store. A case that is quietly '
                . 'ALLOWED would produce a row identical to the other allowed ones and pass this '
                . 'comparison while measuring nothing.');

            $this->assertStringNotContainsString('internal name for ' . $reason, $this->screen($merchant),
                'The internal label leaked for the ' . $reason . ' case.');

            /* THE NAME IS REMOVED BY `rowFor()`, so what is compared is the BADGE plus the
               SENTENCE -- the part that must not vary with the internal reason. */
            $rows[$reason] = $this->rowFor($merchant, $name);
        }

        $this->assertCount(4, $rows, 'Premise: all four refusal reasons produced a row.');

        $distinct = array_values(array_unique($rows));

        $this->assertCount(1, $distinct,
            'The merchant is told DIFFERENT things depending on WHY a feature is unavailable: '
            . json_encode($rows, JSON_UNESCAPED_UNICODE) . '. A merchant who can tell a deliberate '
            . 'exclusion from a staged rollout can, with one neighbour, reconstruct the targeting '
            . 'without ever learning a group\'s name. That is what J47 keeps private.');

        $this->assertStringContainsString('Not available on your account yet', $distinct[0],
            'The single answer is not the declared NOT_AVAILABLE sentence.');
    }

    /** AND A PILOT MEMBER IS TOLD "ON" AND NOTHING ABOUT THE PILOT. */
    #[Test]
    public function test_a_pilot_member_is_told_the_feature_is_on_and_nothing_about_the_pilot(): void
    {
        [$merchant, $store] = $this->aTenantWhoseIds();

        PlatformPilotGroupMember::create([
            'pilot_group' => 'zq-internal-ring-7',
            'store_id' => $store->id,
            'added_by' => null,
        ]);

        $flag = $this->flag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_PILOT_GROUP, 'zq-internal-ring-7');
        $this->disclose($flag);

        $this->assertTrue(FeatureControl::decide('new-checkout', (int) $store->id)->isAllowed(),
            'Premise: the pilot membership is what allows this store, or the case proves nothing.');

        $block = $this->featureBlock($merchant);

        $this->assertStringContainsString('Faster checkout', $block,
            'Premise: the disclosed feature is in the list, or every absence below is vacuous.');
        $this->assertStringContainsString('This is available on your account', $block,
            'The merchant was not told the feature is on for them, which is the accurate '
            . 'explanation J47 asks for.');

        /* THE SLUG IS CHECKED OVER THE WHOLE PAGE, because a slug that distinctive cannot occur in
           the chrome by accident and a leak could land outside the list -- in a title, a data
           attribute or a flash message. */
        $this->assertStringNotContainsString('zq-internal-ring-7', $this->screen($merchant),
            'The pilot group slug reached the merchant.');

        /* THE WORDS ARE CHECKED OVER THE LIST ONLY. Measured: the vendored layout's own markup
           contains `ordering`, `string` and `settings`, so the same assertion over the full
           response is satisfied by chrome and says nothing about this feature. */
        $this->assertStringNotContainsString('pilot', strtolower($block),
            'The word "pilot" is in the merchant\'s feature list. A merchant who learns a pilot '
            . 'programme exists and that they are in it has been told exactly what J47 keeps '
            . 'private.');

        $this->assertStringNotContainsString('ring', strtolower($block),
            'The word "ring" is in the merchant\'s feature list.');
    }

    /** NOR THE BUCKET OR THE PERCENTAGE, which are the quantitative half of the same disclosure. */
    #[Test]
    public function test_the_merchant_screen_names_no_bucket_and_no_percentage(): void
    {
        [$merchant, $store] = $this->aTenantWhoseIds();

        $flag = $this->flag(['state' => PlatformFeatureFlag::STATE_LIMITED, 'rollout_percentage' => 37]);
        $this->disclose($flag);

        $bucket = FeatureControl::bucket('new-checkout', (int) $store->id);

        $block = $this->featureBlock($merchant);

        $this->assertStringContainsString('Faster checkout', $block,
            'Premise: the disclosed feature is in the list, or the absences are vacuous.');

        /* SCOPED TO THE LIST: a bare `37` occurs in the chrome's own markup (ids, widths, a
           vendored script), so the same assertion over the full response is satisfied by it. */
        $this->assertStringNotContainsString('37', $block,
            'The rollout percentage is in the merchant\'s feature list. A merchant who knows the '
            . 'share knows how many of their competitors have the feature.');

        $this->assertStringNotContainsString('bucket', strtolower($block));

        $this->assertStringNotContainsString('(' . $bucket . ')', $block,
            'This store\'s rollout bucket (' . $bucket . ') appears in its own feature list. The '
            . 'bucket is a deterministic hash of the key and the store id: published, it lets '
            . 'anybody compute which stores join at which share.');
    }

    /**
     * NOR THE FLAG'S OWN `key`, WHICH IS AN OPERATOR-AUTHORED STRING FROM THE SAME KEYBOARD.
     * =============================================================================================
     *
     * This class's stated finding is that `label` and `description` must not be published because a
     * flag named *"early-access checkout for ring 7"* discloses that rings exist, that there are
     * several, and which one the reader is in. **The `key` is the same kind of string from the same
     * person**, and `PlatformFeatureControlController::state()` validates it only as
     * `max:64|regex:/^[A-Za-z0-9._-]+$/` — so `early-access-checkout-ring-7` is a LEGAL key, which
     * is what this case seeds.
     *
     * IT WAS IN THE MERCHANT PAYLOAD. `forStore()` emitted `'key' => (string) $flag->key` as the
     * first element of every row. Nothing rendered it — `features/index.blade.php` prints `name`,
     * `description`, `available` and the sentence, with no `@json` and no data attribute — so this
     * was not a hole. It was the one element of that payload the class's own rule forbids, sitting
     * one `@json($features)` or one Flutter endpoint away from a merchant's device, and the element
     * is now gone rather than guarded: a key nobody needs cannot be printed by mistake, and the
     * alternative — keeping it and asserting the VIEW — protects one sink and licenses the string
     * to travel through any future one.
     *
     * ASSERTED OVER THE ENCODED PAYLOAD AND NOT OVER `array_keys()`, which is the same reason
     * `TargetedAnnouncementReachesOneReaderPerClientTest::test_the_flutter_payload_carries_no_audience_at_all`
     * reads the response body: a nested key hides from `array_keys()`.
     */
    #[Test]
    public function test_the_merchant_payload_carries_no_operator_authored_identifier(): void
    {
        [, $store] = $this->aTenantWhoseIds();

        $flag = $this->flag(['key' => 'early-access-checkout-ring-7']);
        $this->disclose($flag);

        $rows = MerchantFeatureExplanations::forStore((int) $store->id, 'en');

        $this->assertCount(1, $rows,
            'Premise: the disclosed feature is in the payload at all, or every absence below is '
            . 'vacuous.');

        $this->assertSame('Faster checkout', $rows[0]['name'],
            'Premise: the row carries the operator\'s MERCHANT-FACING name, so the payload is the '
            . 'one a merchant reads.');

        $encoded = (string) json_encode($rows);

        $this->assertStringNotContainsString('early-access-checkout-ring-7', $encoded,
            'The merchant payload carries the feature flag\'s internal `key`. It is written by the '
            . 'operator and validated only as `max:64|regex:/^[A-Za-z0-9._-]+$/`, so it can name a '
            . 'ring exactly as `label` can -- and this class refuses to publish `label` for that '
            . 'very reason. J47: accurate explanations WITHOUT exposing internal operational '
            . 'targeting.');

        $this->assertStringNotContainsString('ring-7', $encoded,
            'A fragment of the internal key is in the merchant payload.');
    }

    /**
     * AND THE SCREEN IS ASSERTED TOO, because the removal has to stay removed.
     *
     * The case above measures the payload, which is where the element was. This measures the SINK,
     * and it is the same pairing the announcement work uses: the control is the ABSENT KEY, and the
     * absence is proved over the thing a client actually receives rather than argued in a docblock.
     *
     * **MEASURED, AND THE FIRST VERSION OF THIS PARAGRAPH WAS WRONG IN THE WAY IT WARNS ABOUT.** It
     * claimed `@json($features)` alone *"turns this red while the payload case above stays green"*.
     * Run: that mutation SURVIVES BOTH CASES, because the payload the view now encodes no longer
     * carries a key, so there is nothing for `@json` to print. The mutation that kills this pair is
     * the TWO-change one -- re-add `'key' => (string) $flag->key` to `forStore()` AND print the
     * array -- which turns both red (measured 2026-12-02). CLAUDE.md's rule is the lesson:
     * *"a correction can be wrong in the way the thing it corrects was"*, and the only way to find
     * out is to run the mutant rather than reason about it.
     *
     * SO THE HONEST STATEMENT OF WHAT EACH CASE BUYS: the payload case is the live control and goes
     * red on the first change by itself. This one is the second gate, and it is what makes the
     * removal non-decaying -- a future view that reads the flag table itself, or a payload that
     * reacquires an operator-authored string by another name, is red here even if the key is not
     * literally re-added.
     */
    #[Test]
    public function test_the_merchant_screen_prints_no_operator_authored_identifier(): void
    {
        [$merchant] = $this->aTenantWhoseIds();

        $flag = $this->flag(['key' => 'early-access-checkout-ring-7']);
        $this->disclose($flag);

        $block = $this->featureBlock($merchant);

        $this->assertStringContainsString('Faster checkout', $block,
            'Premise: the disclosed feature is in the list, or the absences are vacuous.');

        /* SCOPED TO THE LIST, for the reason `featureBlock()` records: the chrome's own markup
           contains `ring` inside `ordering` and `string`, so the same absence over the whole
           response is satisfied by the layout. The hyphen-and-digit form cannot occur there. */
        $this->assertStringNotContainsString('early-access-checkout-ring-7', $block,
            'The feature flag\'s internal key is printed in the merchant\'s feature list.');

        $this->assertStringNotContainsString('ring-7', $block,
            'A fragment of the internal key is printed in the merchant\'s feature list.');
    }

    // ---------------------------------------------------------------------------------------------
    // 4. request input
    // ---------------------------------------------------------------------------------------------

    /**
     * THE HANDLER TAKES NO ARGUMENTS, so there is nothing a caller can supply that reaches the answer.
     *
     * Asserted by reflection rather than by trying one crafted request: a parameter list is the
     * whole set, and a probe only covers the names somebody thought of. CLAUDE.md's rule for a
     * census — enumerate the SAFE set — applied to a method signature.
     */
    #[Test]
    public function test_the_handler_reads_no_request_input_at_all(): void
    {
        $method = new \ReflectionMethod(\App\Http\Controllers\MerchantFeatureAvailabilityController::class, 'index');

        $this->assertSame(0, $method->getNumberOfParameters(),
            'MerchantFeatureAvailabilityController::index() takes ' . $method->getNumberOfParameters()
            . ' parameter(s). It must take none: a merchant who could pass a store id would read '
            . 'another tenant\'s availability, which is a tenant breach and the targeting '
            . 'disclosure J47 forbids, in one request.');

        $source = $this->sourceWithoutComments(
            app_path('Http/Controllers/MerchantFeatureAvailabilityController.php')
        );

        foreach (['$request', 'request()->', 'Request::', '->input(', '->query('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'MerchantFeatureAvailabilityController reads ' . $forbidden . '. The store must '
                . 'come from getCurrentStore() on the web guard and from nothing else.');
        }
    }

    /** AND TWO TENANTS GET THEIR OWN ANSWERS, which is the positive half of the same boundary. */
    #[Test]
    public function test_each_tenant_reads_its_own_availability(): void
    {
        [$withIt, $itsStore] = $this->aTenantWhoseIds();
        [$withoutIt] = $this->aTenantWhoseIds();

        $flag = $this->flag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $itsStore->id);
        $this->disclose($flag);

        $this->assertStringContainsString('This is available on your account', $this->screen($withIt),
            'The store the feature is allowed for was not told it has it.');

        $theirs = $this->featureBlock($withoutIt);

        $this->assertStringContainsString('Faster checkout', $theirs,
            'The other tenant does not see the disclosed feature at all. Disclosure is per FEATURE '
            . 'and availability is per STORE: a merchant who is told nothing cannot ask about it.');

        $this->assertStringContainsString('Not available on your account yet', $theirs,
            'The other tenant was not told the feature is unavailable to them.');

        /*
         * THE ALLOWED STORE'S ID IS NOT IN WHAT THE OTHER TENANT READS -- ASSERTED OVER THE TEXT,
         * NOT OVER THE MARKUP, AND BOTH NARROWINGS WERE FORCED BY A MEASUREMENT.
         *
         * A store id is a small integer. Over the FULL RESPONSE the assertion failed on the digit
         * `2` in the chrome; over the LIST'S MARKUP it failed on `2` again, this time inside the
         * Bootstrap utility class `mb-2`. Neither failure was about a store. What the claim
         * actually is -- "the other tenant is not shown the id of the store this feature was
         * allowed for" -- is a claim about READABLE TEXT, so that is what is measured.
         *
         * `strip_tags()` IS SAFE ON THIS BLOCK AND THE PREMISE BELOW PROVES IT. CLAUDE.md records
         * `strip_tags()` silently inverting an absence assertion: the merchant layout inlines
         * scripts containing bare `<` comparisons and 80,007 bytes became 18,679, taking a whole
         * rendered block with them. This block contains no script at all -- it is a `<ul>` of
         * cards -- and the non-empty assertion is what keeps that true rather than assumed: if a
         * future edit put a script in here and `strip_tags()` ate the list, the premise fails
         * instead of the absence passing.
         */
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($theirs)));

        $this->assertStringContainsString('Faster checkout', $text,
            'Premise: stripping the tags left the readable text intact. If it did not, the '
            . 'absence below would hold whatever the screen says.');

        $this->assertStringNotContainsString((string) $itsStore->id, $text,
            'The other tenant reads the id of the store this feature was allowed for ('
            . $itsStore->id . ') in their own feature list.');
    }

    /**
     * THE OPERATOR IS SHOWN NO MERCHANT'S AVAILABILITY — AND STORE 1'S LEAST OF ALL.
     * =============================================================================================
     *
     * `getCurrentStore()` answers the **hardcoded literal `1`** for a `type === 'super admin'` with
     * no `current_store`, so `index()` resolved store 1 for the platform operator and handed
     * `forStore()` a tenant the operator does not own. `AnnouncementAudience::readerContext()`
     * refuses to resolve a store for the operator **specifically because of that literal**, and
     * `PlatformMaintenanceController` and `PlatformReleaseNotesController` both record it in their
     * docblocks — so this was the one place in the change that reasoned about the trap and then
     * walked into it.
     *
     * NO MERCHANT-VISIBLE EFFECT, which is why it is cosmetic and is fixed anyway: `/my-features` is
     * a merchant screen and the operator has no availability answer to read. What they saw was
     * accurate about STORE 1 and false about themselves, which is the worst shape a screen can have
     * — a right answer to a question nobody asked.
     *
     * THE FIXTURE MAKES THE TWO READINGS DISAGREE, which CLAUDE.md names as the thing a case has to
     * do: the feature is `limited` with an ALLOW target naming store 1 only, so store 1 reads `On`
     * and the other tenant reads `Off`. An operator shown store 1's row is therefore shown a
     * specific tenant's answer rather than a default one. THE POSITIVE CONTROL IS THE EMPTY STATE:
     * with no store resolved the list is absent entirely, so `featureBlock()` would return '' and an
     * absence assertion alone would be vacuous — the screen has to be asserted to say something.
     */
    #[Test]
    public function test_the_operator_is_not_shown_store_ones_availability(): void
    {
        /* STORE 1, BELONGING TO A MERCHANT. Created first, deliberately: it is the store the
           hardcoded literal names, and every other fixture here is past it. */
        [$storeOneMerchant, $storeOne] = $this->makeTenant();

        $this->assertSame(1, (int) $storeOne->id,
            'Premise: the first store really is store 1, or this case is not about the literal.');

        $flag = $this->flag(['state' => PlatformFeatureFlag::STATE_LIMITED, 'rollout_percentage' => 0]);
        $this->disclose($flag, 'Store one only feature');
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $storeOne->id);
        FeatureControl::forget();

        $this->assertStringContainsString('On', $this->rowFor($storeOneMerchant, 'Store one only feature'),
            'Premise: store 1 reads this feature as available, so a row showing `On` is STORE 1\'s '
            . 'answer and not a default.');

        [$other] = $this->aTenantWhoseIds();

        $this->assertStringContainsString('Off', $this->rowFor($other, 'Store one only feature'),
            'Premise: another tenant reads the same feature as unavailable. Without this the two '
            . 'readings coincide and the operator\'s row proves nothing about whose answer it is.');

        $operator = $this->operator();

        $this->assertEmpty($operator->current_store,
            'Premise: the operator has no current_store, which is the branch that returns 1.');

        $this->assertSame(1, (int) getCurrentStore($operator->id),
            'Premise: the trap is live -- getCurrentStore() really does answer the literal 1 for '
            . 'this principal. If it stops doing so, this case is measuring nothing and the three '
            . 'docblocks that cite the literal need re-reading too.');

        $body = $this->screen($operator);

        $this->assertStringContainsString('Nothing to show here yet', $body,
            'The operator\'s /my-features screen renders no empty state, so the absence below '
            . 'could be satisfied by a page that failed to render a list at all.');

        $this->assertStringNotContainsString('Store one only feature', $body,
            'The platform operator is shown STORE 1\'s feature availability on a merchant screen. '
            . 'getCurrentStore() answers the hardcoded literal 1 for a super admin with no '
            . 'current_store -- which AnnouncementAudience::readerContext() refuses a store over, '
            . 'in this same change, for this exact reason.');
    }

    /**
     * AND AN OPERATOR WHO DELIBERATELY SWITCHED INTO A STORE READS THAT STORE'S AVAILABILITY.
     * =============================================================================================
     *
     * THE CASE ABOVE AND THIS ONE ARE THE TWO HALVES OF ONE RULE, AND THE FIRST FORM OF THE HANDLER
     * ONLY HAD THE FIRST HALF. It read `isOperator($merchant) ? null : getCurrentStore(...)`, which
     * fires for ANY operator -- while the sentence in its docblock justifies exactly one operator:
     * the one `getCurrentStore()` would hand a FABRICATED literal `1` to. The code was wider than
     * its reason, which is the shape that outlives whoever wrote the reason.
     *
     * AND THE WIDER RULE IS WRONG ON THE PRODUCT, not merely unjustified. `getCurrentStore()` reads
     * `users.current_store` FIRST and only falls through to the literal when it is empty, so an
     * operator who switched into a store never reaches the fabrication at all. That switch is a
     * first-class, AUDITED product action -- `StoreController` writes the column and records
     * `operator_store_switched`, pinned by `OperatorStoreSwitchIsAuditedTest`, and its own docblock
     * says the effect is that *"the whole panel then answers for that tenant"*. A screen that
     * silently ignores it is the one panel surface that disagrees with the audit trail saying the
     * operator entered that tenant.
     *
     * NO DISCLOSURE EITHER WAY, which is why this is correctness rather than a loosened control: the
     * operator AUTHORED the merchant-facing copy and the targeting, so a store's availability is
     * their own writing read back. `J47` is about what a MERCHANT may infer.
     *
     * NO STALE-READ HAZARD IN THE NEW CLAUSE, and it is checked rather than assumed. The clause asks
     * `empty($merchant->current_store)` and the helper then asks the database again
     * (`User::find($id)`). CLAUDE.md records that a RAW write leaves Eloquent reads -- the
     * `Cachable` cache included -- serving the pre-write row; the switch writes through Eloquent
     * (`$user->update()`), which flushes, so the two reads cannot straddle it.
     */
    #[Test]
    public function test_an_operator_who_switched_into_a_store_reads_that_stores_availability(): void
    {
        [$merchant, $store] = $this->aTenantWhoseIds();

        $flag = $this->flag(['state' => PlatformFeatureFlag::STATE_LIMITED, 'rollout_percentage' => 0]);
        $this->disclose($flag, 'Switched store only feature');
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        FeatureControl::forget();

        $this->assertStringContainsString('On', $this->rowFor($merchant, 'Switched store only feature'),
            'Premise: this store reads the feature as available, so an `On` row below is THIS '
            . 'store\'s answer and not a default.');

        $operator = $this->operator();

        /* THE SWITCH, THROUGH THE SAME COLUMN THE PRODUCT'S OWN SWITCH WRITES. Not through
           `StoreController`, deliberately: that handler's gate, audit and refusals are
           `OperatorStoreSwitchIsAuditedTest`'s subject, and driving them here would make this case
           red for reasons that are not about `my-features`. */
        $operator->current_store = $store->id;
        $operator->save();
        (new User)->flushCache();
        Cache::forget('admin_details');
        $operator = User::find($operator->id);

        $this->assertSame((int) $store->id, (int) getCurrentStore($operator->id),
            'Premise: the helper resolves the SWITCHED store for this operator, so the literal `1` '
            . 'branch is not what this case is about. If it stops doing so the sibling case above '
            . 'and the three docblocks citing the literal need re-reading too.');

        $this->assertStringContainsString(
            'On',
            $this->rowFor($operator, 'Switched store only feature'),
            'An operator who deliberately switched into this store is shown no availability for it. '
            . '`users.current_store` is the discriminator every other panel screen reads, and the '
            . 'switch is audited as the operator entering that tenant -- so this screen is the one '
            . 'that disagrees with the trail. The operator clause exists for the FABRICATED literal '
            . '`1`, which `getCurrentStore()` only reaches when `current_store` is empty.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the operator's side of the disclosure
    // ---------------------------------------------------------------------------------------------

    /**
     * DISCLOSING IS AN AUDITED PLATFORM-CONTROL CHANGE, AND THE AUDIT CARRIES NO PROSE.
     *
     * `J45`'s *"Preserve … auditability"* one surface over: the question asked afterwards is *"when
     * did merchants start being told about this, and who decided that"*. The snapshot records
     * WHETHER each language is disclosed and not the words, because `platform_control_changes` is
     * append-only and must not become an uncorrectable second copy of editorial copy.
     */
    #[Test]
    public function test_disclosing_a_feature_is_recorded_without_recording_the_words(): void
    {
        $operator = $this->operator();
        $this->flag();

        $this->actingAs($operator)->post('/platform/feature-control/state', [
            'action' => 'disclose',
            'key' => 'new-checkout',
            'merchant_label_en' => 'Faster checkout nobody should find in the audit table',
        ])->assertSessionHas('success');

        $this->assertSame('Faster checkout nobody should find in the audit table',
            DB::table('platform_feature_flags')->where('key', 'new-checkout')->value('merchant_label_en'),
            'The operator\'s disclosure did not store the merchant-facing name.');

        $entries = PlatformChangeLog::forSubject(PlatformChangeLog::SUBJECT_FEATURE_FLAG, 'new-checkout');

        $this->assertNotEmpty($entries, 'Disclosing a feature left no audit entry.');

        $encoded = $entries->map(static fn ($e): string
            => json_encode(['before' => $e->before, 'after' => $e->after], JSON_UNESCAPED_UNICODE))->implode(' ');

        $this->assertStringNotContainsString('nobody should find in the audit table', $encoded,
            'The merchant-facing prose is in the append-only audit table, where it can never be '
            . 'corrected. The audit record is not a second copy of the editorial copy.');

        $this->assertStringContainsString('merchant_label_en_disclosed', $encoded,
            'The audit entry does not record WHETHER each language was disclosed, which is exactly '
            . 'what "when did merchants start being told about this" needs.');
    }

    /** UNDISCLOSING IS AN ACTION WITH ITS OWN MESSAGE, not a silent omission. */
    #[Test]
    public function test_clearing_the_copy_undiscloses_the_feature_and_says_so(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->aTenantWhoseIds();

        $flag = $this->flag();
        FeatureControl::allow('new-checkout', PlatformFeatureFlagTarget::TYPE_STORE, (string) $store->id);
        $this->disclose($flag);

        $this->assertStringContainsString('Faster checkout', $this->screen($merchant),
            'Premise: the feature is disclosed before it is undisclosed.');

        $this->actingAs($operator)->post('/platform/feature-control/state', [
            'action' => 'disclose',
            'key' => 'new-checkout',
            'merchant_label_en' => '',
            'merchant_label_ar' => '',
        ])->assertSessionHas('success', __('This feature is no longer named to merchants. It keeps working exactly as it did; merchants simply are not told about it.'));

        FeatureControl::forget();

        $this->assertStringNotContainsString('Faster checkout', $this->screen($merchant),
            'Clearing both merchant names left the feature on the merchant\'s screen.');

        $this->assertTrue(FeatureControl::decide('new-checkout', (int) $store->id)->isAllowed(),
            'Undisclosing changed the feature\'s AVAILABILITY. It must keep working exactly as it '
            . 'did; the merchant simply stops being told about it.');
    }

    /** A MERCHANT CANNOT DISCLOSE ANYTHING — the operator gate on the write, tested on the handler. */
    #[Test]
    public function test_a_merchant_cannot_disclose_a_feature(): void
    {
        $this->flag();
        [$merchant] = $this->aTenantWhoseIds();

        $this->actingAs($merchant);

        try {
            (new \App\Http\Controllers\PlatformFeatureControlController)->state(request());
            $this->fail('PlatformFeatureControlController::state() admitted a merchant when called '
                . 'directly. The route middleware would have refused them over HTTP, which is '
                . 'exactly why that test cannot see this.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        $this->assertNull(
            DB::table('platform_feature_flags')->where('key', 'new-checkout')->value('merchant_label_en'),
            'A merchant wrote merchant-facing copy.'
        );
    }
}
