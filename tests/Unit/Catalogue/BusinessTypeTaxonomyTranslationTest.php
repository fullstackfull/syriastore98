<?php

namespace Tests\Unit\Catalogue;

use App\Support\Catalogue\BusinessTypeRegistry;
use Tests\TestCase;

/**
 * `PRD-002` — EVERY BUSINESS TYPE, TEMPLATE AND FIELD HAS BOTH ITS WORDS, IN BOTH DIRECTIONS.
 * =================================================================================================
 *
 * «خصائص وقوالب حسب نوع النشاط.» / *attributes and templates by business type*, §04-A.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A RATCHET AND NOT A CONVENTION
 * -------------------------------------------------------------------------------------------------
 *
 * `BusinessTypeRegistry::humanisedOrTranslated()` falls back to
 * `ucwords(str_replace('_', ' ', $name))` when a key has no entry. That fallback is right — it keeps
 * a dotted key off the page — and it is also why a missing string is INVISIBLE:
 *
 *   - a type added to `config/business_types.php` with no Arabic entry renders **readable English
 *     words** on the Arabic product form: *"Auto Parts"*, not `business_type.auto_parts`;
 *   - there is no error, no exception and no log line;
 *   - and the English side looks perfect, so a reviewer checking one locale sees nothing.
 *
 * The only instrument that can see it is a census of the config against both group files, so that
 * is what this is. BOTH DIRECTIONS: a string that outlives its type is a different failure — it
 * reads as coverage and silently widens nothing, but it also means a removed trade is still
 * translated, which is how a reader concludes the trade is still offered.
 *
 * -------------------------------------------------------------------------------------------------
 * A GROUP FILE, NOT THE JSON CATALOGUE — MEASURED, NOT PREFERRED
 * -------------------------------------------------------------------------------------------------
 *
 * The keys are DOTTED (`business_type.groceries`, `business_type.field.brand`), and Laravel resolves
 * a dotted key through `resources/lang/<locale>/<group>.php`. The same string in `en.json` is never
 * read. `KycAuthority`'s `kyc.php` is the measured precedent, and
 * {@see test_the_strings_are_not_in_the_json_catalogue_where_nothing_would_read_them} asserts the
 * mistake has not been made.
 */
class BusinessTypeTaxonomyTranslationTest extends TestCase
{
    private const LOCALES = ['en', 'ar'];

    /** @return array<string, mixed> */
    private function group(string $locale): array
    {
        $path = dirname(__DIR__, 3) . '/resources/lang/' . $locale . '/business_type.php';

        $this->assertFileExists($path,
            "resources/lang/{$locale}/business_type.php is gone. Every label on the product "
            . 'template chooser then renders humanised English with no error.');

        $strings = require $path;

        $this->assertIsArray($strings);

        return $strings;
    }

    /** @return array<string, mixed> */
    private function types(): array
    {
        $types = require dirname(__DIR__, 3) . '/config/business_types.php';

        return $types['types'];
    }

    /** THE PREMISE: there is a taxonomy to translate at all. */
    public function test_there_is_a_populated_taxonomy_to_translate(): void
    {
        $this->assertNotSame([], $this->types(),
            'PREMISE: the business-type list is empty, so every assertion below is vacuous. It was '
            . 'populated on 2026-12-06 under delegated authority -- see the config header.');
    }

    public function test_every_type_template_and_field_has_a_string_in_both_locales(): void
    {
        $types = $this->types();

        $expectedTypes = array_keys($types);
        $expectedFields = [];

        foreach ($types as $body) {
            foreach ($body['templates'] as $template => $spec) {
                // TEMPLATES AND FIELDS SHARE THE `field` NAMESPACE, because the product form calls
                // `fieldLabel()` for both. See the partial.
                $expectedFields[] = (string) $template;

                foreach ($spec['fields'] as $field) {
                    $expectedFields[] = (string) $field;
                }
            }
        }

        $expectedFields = array_values(array_unique($expectedFields));

        sort($expectedTypes);
        sort($expectedFields);

        foreach (self::LOCALES as $locale) {
            $strings = $this->group($locale);

            $haveTypes = array_values(array_filter(
                array_keys($strings),
                static fn ($key) => $key !== 'field'
            ));
            $haveFields = array_keys($strings['field'] ?? []);

            sort($haveTypes);
            sort($haveFields);

            $this->assertSame($expectedTypes, $haveTypes,
                "resources/lang/{$locale}/business_type.php does not name exactly the configured "
                . 'business types. A MISSING entry renders humanised English on that locale\'s '
                . 'product form with no error at all; a LEFTOVER entry means a trade that is no '
                . 'longer offered is still translated, which reads as coverage.');

            $this->assertSame($expectedFields, $haveFields,
                "resources/lang/{$locale}/business_type.php does not name exactly the configured "
                . 'templates and fields.');

            foreach ($strings as $key => $value) {
                if ($key === 'field') {
                    continue;
                }

                $this->assertIsString($value);
                $this->assertNotSame('', trim($value), "{$locale}: '{$key}' is blank");
            }

            foreach ($strings['field'] as $key => $value) {
                $this->assertIsString($value);
                $this->assertNotSame('', trim($value), "{$locale}: field '{$key}' is blank");
            }
        }
    }

    /**
     * THE TWO NAMESPACES MUST NOT COLLIDE, because they are one array.
     *
     * A template called `brand` would take the field `brand`'s string, so the chooser would offer a
     * template named *"Brand"*. Nothing else would notice.
     */
    public function test_no_template_name_collides_with_a_field_name(): void
    {
        $templates = [];
        $fields = [];

        foreach ($this->types() as $body) {
            foreach ($body['templates'] as $template => $spec) {
                $templates[] = (string) $template;

                foreach ($spec['fields'] as $field) {
                    $fields[] = (string) $field;
                }
            }
        }

        $collisions = array_values(array_intersect(array_unique($templates), array_unique($fields)));

        $this->assertSame([], $collisions,
            'a template name is also a field name, and both resolve through '
            . '`business_type.field.<name>`: ' . implode(', ', $collisions));
    }

    /** THE ARABIC IS ARABIC, which is the half a copy-paste of the English file would fail. */
    public function test_the_arabic_strings_are_in_arabic_and_differ_from_the_english(): void
    {
        $en = $this->group('en');
        $ar = $this->group('ar');

        $flatten = static function (array $strings): array {
            $flat = [];

            foreach ($strings as $key => $value) {
                if ($key === 'field') {
                    foreach ($value as $inner => $string) {
                        $flat['field.' . $inner] = $string;
                    }

                    continue;
                }

                $flat[$key] = $value;
            }

            return $flat;
        };

        $enFlat = $flatten($en);
        $arFlat = $flatten($ar);

        foreach ($arFlat as $key => $string) {
            $this->assertSame(1, preg_match('/\p{Arabic}/u', $string),
                "the Arabic string for '{$key}' contains no Arabic letter at all: " . $string);

            $this->assertNotSame($enFlat[$key] ?? null, $string,
                "'{$key}' has the same string in both locales, so one of them is untranslated");
        }
    }

    public function test_the_strings_are_not_in_the_json_catalogue_where_nothing_would_read_them(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (self::LOCALES as $locale) {
            $json = json_decode((string) file_get_contents($root . '/resources/lang/' . $locale . '.json'), true);

            $this->assertIsArray($json, "resources/lang/{$locale}.json did not parse");

            $dotted = array_values(array_filter(
                array_keys($json),
                static fn ($key) => str_starts_with((string) $key, 'business_type.')
            ));

            $this->assertSame([], $dotted,
                "resources/lang/{$locale}.json carries " . count($dotted) . ' `business_type.` '
                . 'keys. Laravel resolves a DOTTED key through the group file and never reads these '
                . '-- so they are dead strings that look like coverage, and the group file is what '
                . 'the page actually shows. The measured `kyc.php` precedent.');
        }
    }

    /** AND THE REGISTRY REALLY RESOLVES THEM — the end-to-end direction, through the public API. */
    public function test_the_registry_answers_a_real_label_for_every_configured_name(): void
    {
        foreach (array_keys($this->types()) as $type) {
            $label = BusinessTypeRegistry::labelFor($type);

            $this->assertNotSame('', $label, "'{$type}' has no label");
            $this->assertStringNotContainsString('business_type.', $label,
                "'{$type}' resolved to a dotted key, which a merchant would read on the form");

            foreach (BusinessTypeRegistry::templatesFor($type) as $template) {
                $this->assertNotSame('', BusinessTypeRegistry::fieldLabel($template));

                foreach (BusinessTypeRegistry::templateFields($type, $template) as $field) {
                    $this->assertStringNotContainsString(
                        'business_type.',
                        BusinessTypeRegistry::fieldLabel($field),
                        "the field '{$field}' resolved to a dotted key"
                    );
                }
            }
        }
    }
}
