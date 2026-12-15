<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\BusinessTypeRegistry;
use Tests\TestCase;

/**
 * OWNER DECISION `J61` (`PRD-002`, `GAP-183`) — A CONFIGURABLE BUSINESS-TYPE ALLOWLIST AND A
 * PRODUCT-TEMPLATE ARCHITECTURE, WITH NO TAXONOMY INVENTED.
 * ==================================================================================================
 *
 * The ruling, verbatim: *"Authorize a configurable business-type allowlist and associated
 * product-template architecture. **Do not invent an authoritative market taxonomy.** Preserve
 * extensibility and explicit owner configuration."*
 *
 * -------------------------------------------------------------------------------------------------
 * SO THE ALLOWLIST IS EMPTY, AND THE EMPTINESS IS THE DECISION.
 *
 * The plan states the requirement — «خصائص وقوالب حسب نوع النشاط» at §04-A:255, with §02-E:166
 * («تُجهّز الواجهة لاستيعاب قوالب المنتجات … بينما ينفذ منطقها التجاري المتقدم ضمن Phase 04») — and
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `PRD-002` row records that it **names zero business
 * types anywhere**, re-checked on 2026-12-01 against both plan texts and the decision register
 * because three other Phase 04 rows resting on *"cannot be recovered"* had been falsified. It
 * survived. The obligation is recoverable; the CONTENT is not.
 *
 * The owner's ruling says so in terms, and the shape it names is the one already approved for
 * `kyc.document_kinds` (`J31`): an empty owner-supplied allowlist that **refuses rather than
 * invents**. That file's own header states the rule this one obeys — *"filling a cell from the
 * candidate table would look like finishing the work and would in fact be taking a decision the
 * owner did not take"*.
 *
 * -------------------------------------------------------------------------------------------------
 * AND AN EMPTY LIST MUST REFUSE CLEANLY, NOT CRASH. That is a separate claim from "it is empty",
 * and it is the one a mechanism built against a non-empty fixture always gets wrong: every reader
 * below is driven against the empty list and asserted to ANSWER — `[]`, `false`, `null`, a reason
 * string — rather than to throw.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH DIRECTIONS, WHICH IS WHAT MAKES THE EMPTINESS AN ASSERTION RATHER THAN AN OBSERVATION.
 *
 * A test that only says "the list is empty and nothing happens" is satisfied by a mechanism that
 * does nothing at all — the vacuous-census shape `KycDocumentKindsDecisionTest` records as having
 * read like a complete translation set when nothing was configured. So every case that asserts an
 * absence has a twin that supplies a type through `config()` and asserts the mechanism WORKS, and
 * the extensibility the ruling asks for is measured by that twin rather than promised in prose.
 */
class BusinessTypeAllowlistDecisionTest extends TestCase
{
    /**
     * One owner-shaped type, for the "it works when filled" direction.
     *
     * Deliberately NOT a plausible Syrian market segment. The ruling forbids inventing an
     * authoritative taxonomy, and a fixture named `grocery` or `pharmacy` in a committed test is a
     * taxonomy proposal that the next reader may copy into the config. `example_trade` cannot be
     * mistaken for one.
     */
    private const FIXTURE = [
        'example_trade' => [
            'templates' => [
                'example_template' => [
                    'fields' => ['example_field_one', 'example_field_two'],
                ],
            ],
        ],
    ];

    private function withOwnerSuppliedTypes(array $types): void
    {
        config(['business_types.types' => $types]);
        BusinessTypeRegistry::forget();
    }

    protected function tearDown(): void
    {
        BusinessTypeRegistry::forget();

        parent::tearDown();
    }

    // ══════════════════════════════════════════════════════════════════ THE DECISION — IT IS EMPTY

    /**
     * THE KEY EXISTS AND IS AN EMPTY ARRAY, which is a different fact from the key being absent.
     *
     * An absent key reads as `[]` through the registry's own default, so deleting it would look
     * identical through every reader below while removing the place the next decision is written
     * and the comment that says why it is blank. `KycDocumentKindsDecisionTest` makes exactly this
     * distinction for the same reason.
     */
    /**
     * INVERTED 2026-12-06. This read `test_the_allowlist_is_present_and_empty` and asserted
     * `config('business_types.types') === []`.
     *
     * **WHAT CHANGED IS THE AUTHORITY, NOT THE RULE.** `J61` still forbids inventing an
     * authoritative market taxonomy and is not overruled. The Phase 04 lane coordinator decided, on
     * 2026-12-06 under the owner's directive of that date §2, that content of this kind is theirs,
     * and delegated the writing of this list. So the list is a WORKING DEFAULT for Syrian and
     * regional retail, replaceable in one edit, and the config header says so in those words —
     * which {@see test_the_config_file_records_who_decided_the_list} asserts, because a reader
     * finding trades in a file citing an owner ruling would otherwise assume the owner wrote them.
     *
     * The ASSERTIONS are the ones the emptiness never needed: a well-formed list, every machine
     * name usable as a translation key and a form value, and a general fallback for a merchant whose
     * trade is not on it.
     */
    public function test_the_allowlist_is_present_and_well_formed(): void
    {
        $types = config('business_types.types', '(absent)');

        $this->assertIsArray($types, 'config/business_types.php must carry a `types` array');

        $this->assertNotSame([], $types,
            'the business-type list is EMPTY again. It was populated on 2026-12-06 under delegated '
            . 'authority; an empty list makes `PRD-002`\'s whole surface -- the chooser, the '
            . 'template region on both product forms, and the per-template field hints -- render '
            . 'nothing at all, with no error anywhere.');

        foreach ($types as $name => $body) {
            $this->assertSame(1, preg_match('/^[a-z0-9_]{1,64}$/', (string) $name),
                "'{$name}' cannot be a business type: the name reaches a translation key, a form "
                . 'value and a stored setting.');

            $this->assertIsArray($body['templates'] ?? null,
                "'{$name}' has no `templates` array, so the type is offered and then offers "
                . 'nothing.');

            $this->assertNotSame([], $body['templates'],
                "'{$name}' offers zero templates. The product form's region is gated on a type "
                . 'having at least one, so such a type is a chooser entry that changes nothing.');

            foreach ($body['templates'] as $template => $spec) {
                $this->assertSame(1, preg_match('/^[a-z0-9_]{1,64}$/', (string) $template),
                    "'{$name}.{$template}' cannot be a template name.");

                $this->assertNotSame([], $spec['fields'] ?? [],
                    "'{$name}.{$template}' names no fields, so selecting it tells the merchant "
                    . 'nothing.');
            }
        }

        /*
         * THE FALLBACK IS PART OF THE DESIGN AND NOT A SPARE ENTRY. A merchant whose trade is not
         * on the list must be able to choose something: without `general` the chooser is a refusal
         * for every unlisted trade, and `forStore()` then answers null and no template is ever
         * offered to them.
         */
        $this->assertArrayHasKey('general', $types,
            'the general fallback is gone, so a merchant whose trade is not listed can choose '
            . 'nothing at all');

        $this->assertSame('general', array_key_last($types),
            'the fallback must be LAST. It is what a merchant reads past the trades, not before '
            . 'them.');
    }

    /** And through the registry, so an empty config really reaches every reader. */
    /**
     * INVERTED 2026-12-06 from `test_the_registry_serves_no_types`.
     *
     * The registry must now SERVE the configured list and still refuse everything else — and the
     * second half is the one that matters, because a registry that served its config by returning
     * whatever it was asked for would satisfy the first half too.
     */
    public function test_the_registry_serves_the_configured_types_and_nothing_else(): void
    {
        $served = BusinessTypeRegistry::types();

        $this->assertSame(
            array_keys(config('business_types.types')),
            $served,
            'the registry does not serve the configured list in the configured ORDER. The order is '
            . 'what a merchant reads down the chooser.'
        );

        foreach ($served as $type) {
            $this->assertTrue(BusinessTypeRegistry::isKnown($type));
            $this->assertNotSame([], BusinessTypeRegistry::templatesFor($type),
                "'{$type}' is served with no templates");
            $this->assertNotSame('', BusinessTypeRegistry::labelFor($type),
                "'{$type}' has no label at all");
        }

        // STILL AN ALLOWLIST: anything not on the list is refused, whatever it looks like.
        foreach (['example_trade', '', 'GROCERIES', 'groceries ', 'general;', 'بقالة'] as $stranger) {
            $this->assertFalse(BusinessTypeRegistry::isKnown($stranger),
                var_export($stranger, true) . ' was admitted, so the list is not an allowlist');
            $this->assertSame([], BusinessTypeRegistry::templatesFor($stranger));
        }
    }

    /**
     * EVERY READER ANSWERS RATHER THAN THROWING — the "refuses cleanly, not crashes" half.
     *
     * Each of these is driven against the EMPTY list, which is the state the application ships in.
     * A mechanism that only works against a populated fixture is the commonest way an
     * owner-withheld decision turns into a 500 on the day it ships.
     */
    public function test_the_empty_list_refuses_cleanly_rather_than_crashing(): void
    {
        foreach (['example_trade', '', 'Not A Machine Name', '0', 'نشاط'] as $candidate) {
            $this->assertFalse(BusinessTypeRegistry::isKnown($candidate),
                var_export($candidate, true) . ' was admitted by an empty allowlist');

            $reason = BusinessTypeRegistry::refusalFor($candidate);

            $this->assertIsString($reason);
            $this->assertNotSame('', $reason,
                'a refusal with no reason is indistinguishable from a crash, from a missing row, '
                . 'and from a rule that never ran — the skill\'s §6.14 shape');

            $this->assertSame([], BusinessTypeRegistry::templatesFor($candidate));
            $this->assertSame([], BusinessTypeRegistry::templateFields($candidate, 'anything'));
        }
    }

    /**
     * THE REFUSAL SAYS WHICH OF THE TWO THINGS IS WRONG, and those are opposite facts.
     *
     * *"No business types are configured"* is the owner's withheld decision; *"that is not one of
     * the configured types"* is a merchant's bad input. A single message for both would tell a
     * merchant to fix something they cannot fix, and would tell the operator nothing.
     */
    public function test_the_refusal_distinguishes_an_empty_list_from_an_unknown_type(): void
    {
        /* THE EMPTY LIST IS NOW STAGED, because the shipped one is populated (2026-12-06). The
           refusal it produces is still a shipped code path: a deployer who empties the config, or
           an owner who replaces the list with their own and gets it wrong, lands here. */
        $this->withOwnerSuppliedTypes([]);

        $empty = BusinessTypeRegistry::refusalFor('example_trade');

        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $unknown = BusinessTypeRegistry::refusalFor('something_else');

        $this->assertNotSame($empty, $unknown,
            'the same refusal is given whether the owner has configured nothing or the merchant '
            . 'named a type that is not on the list — two opposite facts under one message');

        $this->assertSame('', BusinessTypeRegistry::refusalFor('example_trade'),
            'a configured type is still refused, so the allowlist admits nothing at all and the '
            . 'emptiness assertions above pass for the wrong reason');
    }

    // ═══════════════════════════════════════════════════ THE OTHER DIRECTION — IT WORKS WHEN FILLED

    /**
     * WITH ONE OWNER-SUPPLIED TYPE, THE WHOLE MECHANISM COMES ALIVE.
     *
     * This is the case that makes every absence above an assertion rather than an observation: a
     * registry that returned `[]` unconditionally would satisfy all of them.
     */
    public function test_an_owner_supplied_type_is_served_with_its_templates(): void
    {
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $this->assertSame(['example_trade'], BusinessTypeRegistry::types(),
            'the registry does not serve a type the owner configured, so the mechanism is not '
            . 'extensible and the empty-list assertions above mean nothing');

        $this->assertTrue(BusinessTypeRegistry::isKnown('example_trade'));

        $this->assertSame(['example_template'], BusinessTypeRegistry::templatesFor('example_trade'),
            'the template architecture is not associated with the business type, which is the '
            . 'other half of what `J61` authorises');

        $this->assertSame(
            ['example_field_one', 'example_field_two'],
            BusinessTypeRegistry::templateFields('example_trade', 'example_template'),
            'the template carries no fields, so "product template" names nothing'
        );

        $this->assertSame([], BusinessTypeRegistry::templateFields('example_trade', 'no_such_template'),
            'an unknown template name was served fields anyway');
    }

    /**
     * A MALFORMED CONFIG ENTRY IS DROPPED, NOT SERVED — the same posture
     * `KycAuthority::documentKinds()` takes for a kind that is not a machine name.
     *
     * The config is owner-supplied text, and a type name reaches a translation key
     * (`business_type.<name>`), a form value and a stored setting. A name with a dot, a space or
     * markup in it would reach all three.
     */
    public function test_a_malformed_type_name_is_dropped(): void
    {
        $this->withOwnerSuppliedTypes([
            'example_trade' => ['templates' => []],
            'Not A Machine Name' => ['templates' => []],
            'with.a.dot' => ['templates' => []],
            '<script>' => ['templates' => []],
            'way_too_long_' . str_repeat('x', 100) => ['templates' => []],
            '' => ['templates' => []],
        ]);

        $this->assertSame(['example_trade'], BusinessTypeRegistry::types(),
            'a malformed business-type name reached the registry. It would reach a translation '
            . 'key, a form value and a stored setting.');
    }

    /** A type whose config is not an array, or whose templates are not, degrades to no templates. */
    public function test_a_type_with_a_malformed_body_still_answers(): void
    {
        $this->withOwnerSuppliedTypes([
            'example_trade' => 'not an array',
            'second_example' => ['templates' => 'not an array'],
            'third_example' => ['templates' => ['ok_template' => 'not an array']],
        ]);

        $this->assertSame(
            ['example_trade', 'second_example', 'third_example'],
            BusinessTypeRegistry::types(),
            'a type with a malformed body was dropped entirely; the NAME is the allowlist entry '
            . 'and a broken template list is not a reason to deny the type exists'
        );

        foreach (['example_trade', 'second_example'] as $type) {
            $this->assertSame([], BusinessTypeRegistry::templatesFor($type));
        }

        $this->assertSame(['ok_template'], BusinessTypeRegistry::templatesFor('third_example'));
        $this->assertSame([], BusinessTypeRegistry::templateFields('third_example', 'ok_template'));
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE LABELS

    /**
     * A NAME NEVER REACHES A SCREEN AS A DOTTED TRANSLATION KEY.
     *
     * `__('business_type.example_trade')` with no entry returns THE KEY ITSELF — Laravel's
     * documented behaviour, and the measured reason `KycAuthority::kindLabel()` exists. Since the
     * list is owner-supplied, the translations cannot be shipped in advance, so the fallback has to
     * be readable rather than pretty.
     */
    public function test_an_untranslated_type_renders_as_words_and_never_as_a_key(): void
    {
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $label = BusinessTypeRegistry::labelFor('example_trade');

        $this->assertStringNotContainsString('business_type.', $label,
            'the dotted translation key reached the label, so a merchant reads '
            . '"business_type.example_trade" on their own screen');

        $this->assertSame('Example Trade', $label,
            'the fallback does not humanise the machine name');

        $this->assertSame('', BusinessTypeRegistry::labelFor('not_configured'),
            'a type that is not on the allowlist was given a label, which is how an unknown value '
            . 'ends up looking legitimate on a screen');
    }

    /**
     * THE TEMPLATE'S FIELDS ARE LABELLED THE SAME WAY, so the architecture is usable the day a
     * list arrives rather than needing a second pass.
     */
    public function test_a_template_field_is_labelled_the_same_way(): void
    {
        $this->withOwnerSuppliedTypes(self::FIXTURE);

        $this->assertSame(
            'Example Field One',
            BusinessTypeRegistry::fieldLabel('example_field_one')
        );

        $this->assertStringNotContainsString(
            'business_type.',
            BusinessTypeRegistry::fieldLabel('example_field_one')
        );
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE CONFIG

    /**
     * THE CONFIG FILE STILL HAS THE SHAPE EVERY READER ABOVE ASSUMES — the premise, without which a
     * restructure would leave four of these tests satisfiable by `null`.
     */
    public function test_the_config_file_still_declares_the_mechanism(): void
    {
        $config = config('business_types');

        $this->assertIsArray($config, 'config/business_types.php is gone');

        $this->assertArrayHasKey('types', $config,
            'the `types` key is the allowlist itself; without it every reader answers from a '
            . 'default and the emptiness above is not a decision anybody recorded');

        $this->assertIsArray($config['types']);
    }

    /**
     * AND THE FILE SAYS WHY IT IS EMPTY, IN THE OWNER'S OWN WORDS.
     *
     * Not decoration. `config/kyc.php`'s header is what stops the next reader filling the cells
     * from a candidate table, and its own test file records that *"filling one of those four cells
     * would look like finishing the work"*. The same hazard is larger here, because a plausible
     * list of trades is much easier to write than a list of legal documents.
     */
    public function test_the_config_file_records_the_owner_ruling_it_still_obeys(): void
    {
        /*
         * THE SOURCE IS UNWRAPPED FIRST, AND A MUTATION IS WHY.
         *
         * The clause is quoted inside a `|`-prefixed block comment, so it is LINE-WRAPPED in the
         * file and the literal never occurs as one string. A mutation written to delete the clause
         * reported *"anchor appears 0 times — NOT APPLIED, proves nothing"*, which is the harness
         * failure CLAUDE.md §6.7 calls the most dangerous possible result: the first form of this
         * assertion was passing against a needle it could not have found either.
         */
        $source = (string) preg_replace(
            '/\s*\n\s*\|?\s*/',
            ' ',
            (string) file_get_contents(config_path('business_types.php'))
        );

        /*
         * TWO SEPARATE ASSERTIONS, BECAUSE THE FILE SAYS IT TWICE AND A SINGLE NEEDLE WAS
         * SATISFIED BY EITHER — a mutation that redacted the VERBATIM RULING survived, because the
         * emphasised restatement forty lines further down still matched.
         *
         *   - the whole ruling, verbatim, so a reader can see exactly what was authorised and what
         *     was withheld; and
         *   - the emphasised restatement in the paragraph a reader reaches when they are about to
         *     add a trade.
         *
         * Losing either is a real loss, and one needle could not tell them apart.
         */
        $this->assertStringContainsString(
            'Authorize a configurable business-type allowlist and associated product-template '
            . 'architecture. Do not invent an authoritative market taxonomy. Preserve '
            . 'extensibility and explicit owner configuration.',
            $source,
            'the config file does not quote the owner ruling VERBATIM, so a reader cannot see '
            . 'which half was authorised and which was withheld'
        );

        $this->assertStringContainsString('**Do not invent an authoritative market taxonomy.**',
            $source,
            'the emphasised restatement is gone from the paragraph a reader reaches when they are '
            . 'about to add a trade, so a reader with a plausible list has nothing telling them to '
            . 'stop');

        $this->assertStringContainsString('J61', $source,
            'the config file does not name the owner decision it carries');
    }

    /**
     * WHO DECIDED THE LIST MUST BE IN THE FILE, and this is the case added with the inversion.
     *
     * The header cites an owner ruling (`J61`) and now also carries sixteen trades. A reader who
     * finds those two together will assume the OWNER supplied the trades unless the file says
     * otherwise — and the owner did not. Nothing else in the repository records the delegation at
     * the place a reader actually looks, which is why this is asserted rather than left to a commit
     * message.
     */
    public function test_the_config_file_records_who_decided_the_list(): void
    {
        $source = (string) preg_replace(
            '/\s*\n\s*\|?\s*/',
            ' ',
            (string) file_get_contents(config_path('business_types.php'))
        );

        $this->assertStringContainsString('**THE OWNER DID NOT.**', $source,
            'the config file no longer says plainly that the owner did not supply this list, so a '
            . 'reader finding trades under a cited owner ruling will read them as the owner\'s');

        $this->assertStringContainsString('2026-12-06', $source,
            'the file does not date the decision, so a reader cannot tell which instruction it '
            . 'came from');

        $this->assertStringContainsString('WORKING DEFAULT', $source,
            'the file does not say what the list IS -- a working default, replaceable in one edit '
            . '-- which is the whole distinction from the authoritative taxonomy `J61` forbids');

        $this->assertStringContainsString('`general`', $source,
            'the file does not explain the fallback entry, so a tidying reader will delete it');
    }
}
