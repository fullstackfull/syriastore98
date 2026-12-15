<?php

namespace App\Support\Catalogue;

/**
 * MASTER PLAN `PRD-002` (`GAP-183`) — A REUSABLE PRODUCT TEMPLATE, AND THE ONLY PLACE ONE IS
 * PARSED.
 * =================================================================================================
 *
 * Plan text: «خصائص وقوالب حسب نوع النشاط.» — *attributes and templates by business type*,
 * `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`, §04-A — read with its
 * clause-mate in §02-E: «تُجهّز الواجهة لاستيعاب قوالب المنتجات … بينما ينفذ منطقها التجاري المتقدم
 * ضمن Phase 04» / *the interface is prepared to accommodate product templates, while their advanced
 * commercial logic is implemented in Phase 04.*
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION THIS CLASS RESTS ON, AND WHY IT DOES NOT TRESPASS ON THE OWNER'S
 * -------------------------------------------------------------------------------------------------
 *
 * `PRD-002` has two halves and they have different owners. The BUSINESS-TYPE half was ruled on by
 * the owner as `J61` — *"Authorize a configurable business-type allowlist and associated
 * product-template architecture. **Do not invent an authoritative market taxonomy.**"* —
 * and {@see BusinessTypeRegistry} is that allowlist, shipped deliberately EMPTY because the
 * taxonomy is content the owner has not supplied.
 *
 * The «قوالب» (templates) half does not need a taxonomy at all. A merchant who sells shoes repeats
 * the same category, the same taxes, the same brand and the same shipping method on every product
 * they add, and they can say so themselves without anybody deciding what "a shoe shop" is. So a
 * template here is **merchant-authored**: the merchant names it and states the catalogue defaults
 * it carries, and a new product spawned from it arrives on the create form already filled in.
 *
 * The two halves COMPOSE rather than compete. When the owner populates
 * `config/business_types.php`, {@see BusinessTypeRegistry::templatesFor()} supplies the template
 * NAMES a store's business type offers, and those names are offered to the merchant as starting
 * points on the same screen. Nothing here has to change for that to begin working, and nothing here
 * invents a type.
 *
 * -------------------------------------------------------------------------------------------------
 * A DEFAULT IS PRESENT ONLY WHEN THE MERCHANT SET IT. THAT IS THE WHOLE PARSING RULE.
 * -------------------------------------------------------------------------------------------------
 *
 * The same guarantee `App\Support\Commerce\ProductBundle` keeps for a bundle's bounds, for the same
 * reason and with the same trap: a template that *helpfully* filled in a brand the merchant never
 * chose would silently put that brand on every product spawned from it, and every test would still
 * be green because the template it stored was *valid* — just not the merchant's. So
 * {@see fromArray()} copies a key only when the incoming array carried it, and {@see has()} is how
 * a caller asks. There is no "default default" anywhere in this file.
 *
 * `0` AND `''` ARE DIFFERENT ANSWERS AND BOTH ARE REFUSED FOR AN ID, deliberately: a browser posts
 * `''` for an untouched select and there is no category `0`, so neither is a choice. A BOOLEAN
 * field is the opposite case — `status = 0` is "create it as a draft", a real decision — so the two
 * families are parsed by different methods rather than by one lenient one.
 *
 * -------------------------------------------------------------------------------------------------
 * NO I/O, NO CONTAINER, NO ARITHMETIC
 * -------------------------------------------------------------------------------------------------
 *
 * This file holds no query, no `config()`, no `__()` and no facade, so
 * `Tests\Unit\Catalogue\ProductTemplateTest` runs it under a bare `PHPUnit\Framework\TestCase`.
 * The I/O, the ownership predicates and the store resolution are
 * {@see \App\Services\Catalogue\ProductTemplates}'s; the labels a merchant reads are the view's.
 */
final class ProductTemplate
{
    /** The longest a merchant's template name may be. The `settings.value` document holds it. */
    public const LABEL_LIMIT = 120;

    /** A template key: what the stored document is keyed on, and what a URL may carry. */
    public const KEY_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /**
     * THE DEFAULTS A TEMPLATE MAY CARRY, AND NOTHING ELSE MAY BE STORED.
     *
     * Each is a field the shipped create form already posts under this exact name, so applying a
     * template is filling in that form rather than a second write path into `products`. The three
     * families are parsed differently and are listed separately for that reason.
     *
     * NOT IN THE LIST, AND EACH FOR A MEASURED REASON:
     *
     *   * `stock_order_status` — the backorder choice. `INV-004` is *«منع البيع فوق المتاح
     *     افتراضياً»* / *prevent selling above available by default*, and
     *     `BackorderChoiceIsExplicitTest::test_the_web_create_form_default_is_still_what_lands`
     *     pins the create form shipping `not_allow` checked. A template that could pre-select
     *     `allow` would be a way to make overselling the default for a whole catalogue from a
     *     screen that never says so. The merchant states it per product, which is what "explicit"
     *     means there.
     *   * `price`, `sale_price`, `cost_price` — money. A template carrying a price would be a
     *     pricing mechanism, and `ARCH-002` forbids a parallel engine.
     *   * `name`, `slug`, `sku` — identity. A template that pre-filled a name would create
     *     duplicates whose slug then collides.
     *
     * @var list<string>
     */
    public const SINGLE_IDS = ['category_id', 'brand_id', 'label_id', 'shipping_id'];

    /** @var list<string> */
    public const ID_LISTS = ['tag_ids', 'tax_ids'];

    /** @var list<string> */
    public const FLAGS = ['status', 'track_stock'];

    /** The tax-status words, which are `App\Models\Tax::Taxstatus()`'s own keys. */
    public const TAX_STATUSES = ['taxable', 'shipping_only', 'none'];

    /** @param array<string, mixed> $defaults */
    private function __construct(
        private readonly string $label,
        private readonly array $defaults,
    ) {
    }

    /**
     * Parse a stored or posted template, or answer null.
     *
     * NULL AND NOT AN EXCEPTION: a template is merchant data read back on a screen the merchant
     * uses every day, and one stale entry in a store's document must not take that screen down.
     * {@see \App\Services\Catalogue\ProductTemplates::forStore()} drops what does not parse for
     * exactly that reason, and the controller turns a null on the WRITE path into a refusal the
     * merchant can act on.
     *
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(mixed $raw): ?self
    {
        if (! is_array($raw)) {
            return null;
        }

        $label = self::cleanLabel($raw['label'] ?? null);

        if ($label === null) {
            return null;
        }

        $defaults = [];

        foreach (self::SINGLE_IDS as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }

            $id = self::identifier($raw[$field]);

            if ($id === null) {
                /*
                 * A PRESENT-BUT-UNPARSEABLE VALUE IS A REFUSAL, NOT A DROP.
                 *
                 * The `J62` bundle work found this exact shape as a live defect: a present but
                 * unparseable `pricing_rule_id` degraded silently to "no rule", so a merchant who
                 * had chosen a rule got a bundle priced as though they had not. Dropping the key
                 * here would mean a merchant who chose a category got a template with no category
                 * and a success message. The whole template is refused instead.
                 */
                return null;
            }

            $defaults[$field] = $id;
        }

        foreach (self::ID_LISTS as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }

            $ids = self::identifierList($raw[$field]);

            if ($ids === null) {
                return null;
            }

            /*
             * AN EMPTY LIST IS DROPPED RATHER THAN STORED, and that is not the same lenience as
             * above. `tag_ids => []` is what a multi-select posts when the merchant unticked
             * everything, i.e. "this template says nothing about tags" — which is precisely the
             * absent key. Storing `[]` would make `has('tag_ids')` true and the apply path would
             * then clear whatever the form had, which is a decision nobody made.
             */
            if ($ids !== []) {
                $defaults[$field] = $ids;
            }
        }

        foreach (self::FLAGS as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }

            $flag = self::flag($raw[$field]);

            if ($flag === null) {
                return null;
            }

            $defaults[$field] = $flag;
        }

        if (array_key_exists('tax_status', $raw)) {
            $status = $raw['tax_status'];

            if (! is_string($status) || ! in_array($status, self::TAX_STATUSES, true)) {
                return null;
            }

            $defaults['tax_status'] = $status;
        }

        return new self($label, $defaults);
    }

    /** What the merchant called this template. Never a machine key. */
    public function label(): string
    {
        return $this->label;
    }

    /** Whether the merchant stated this default at all. */
    public function has(string $field): bool
    {
        return array_key_exists($field, $this->defaults);
    }

    /** The stated default, or null when it was not stated. */
    public function value(string $field): mixed
    {
        return $this->defaults[$field] ?? null;
    }

    /**
     * Every stated default, for the apply path.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return $this->defaults;
    }

    /** How many defaults the merchant stated — what the list screen counts. */
    public function statedCount(): int
    {
        return count($this->defaults);
    }

    /**
     * EVERY CATALOGUE ROW THIS TEMPLATE NAMES, as `table => list<int>`.
     *
     * The service checks ownership against these, so the mapping from a field to the table it
     * points at lives HERE and not in the service: a field added to {@see SINGLE_IDS} with no
     * entry here would otherwise be stored with no ownership check at all, which is the quietest
     * way to open a cross-tenant reference. `ProductTemplateTest::test_every_id_field_names_a_table_and_every_table_has_a_reader`
     * fails on a field this method does not account for, in both directions.
     *
     * @return array<string, list<int>>
     */
    public function referencedRows(): array
    {
        $map = [
            'category_id' => 'categories',
            'brand_id' => 'product_brands',
            'label_id' => 'product_labels',
            'shipping_id' => 'shippings',
            'tag_ids' => 'tags',
            'tax_ids' => 'taxes',
        ];

        $out = [];

        foreach ($map as $field => $table) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->value($field);
            $ids = is_array($value) ? $value : [$value];

            $out[$table] = array_values(array_unique(array_merge($out[$table] ?? [], $ids)));
        }

        return $out;
    }

    /**
     * The storable shape — the inverse of {@see fromArray()}.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['label' => $this->label] + $this->defaults;
    }

    /**
     * A MERCHANT'S OWN WORDS, TRIMMED AND LENGTH-BOUNDED, OR NULL.
     *
     * No markup filtering happens here and that is deliberate rather than an omission: this is a
     * value object with no notion of a sink, and the label is printed through Blade `{{ }}` on the
     * one screen that shows it. Cleaning it here as well would be a second, weaker escaping layer
     * in a place no reader would think to look for one.
     *
     * Control characters ARE refused, because a newline inside a template name reaches a `<option>`
     * and an `aria-label` where it is neither visible nor removable by the merchant.
     */
    private static function cleanLabel(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $label = trim($raw);

        if ($label === '' || mb_strlen($label) > self::LABEL_LIMIT) {
            return null;
        }

        return preg_match('/[\x00-\x1F\x7F]/u', $label) === 1 ? null : $label;
    }

    /**
     * A positive row id, or null.
     *
     * `FILTER_VALIDATE_INT` and not `is_numeric`: the skill's §4 rule records that `is_numeric`
     * accepts `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`
     * comparison — so the lenient check and the engine disagree in both directions.
     */
    private static function identifier(mixed $raw): ?int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }

    /**
     * A list of row ids, or null when ANY member is unusable.
     *
     * NULL FOR ONE BAD MEMBER, not "the good ones": a template whose tax list silently lost a
     * member is a template that charges the wrong tax on every product spawned from it.
     *
     * @return list<int>|null
     */
    private static function identifierList(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $out = [];

        foreach ($raw as $member) {
            /*
             * AN EMPTY STRING MEMBER IS SKIPPED AND NOT REFUSED, which is the one lenience in this
             * file and it is about HTML rather than about data: `tag_ids[]` is posted by a
             * multi-select, and the shipped forms in this panel carry a `<option value="">Select …`
             * placeholder which posts an empty member when it is the selected one. Refusing that
             * would make an untouched control an error.
             */
            if ($member === '' || $member === null) {
                continue;
            }

            $id = self::identifier($member);

            if ($id === null) {
                return null;
            }

            $out[] = $id;
        }

        return array_values(array_unique($out));
    }

    /**
     * A stated boolean, or null.
     *
     * The create form posts these as a hidden `0` followed by a checkbox `1`, so the wire values
     * are the strings `'0'` and `'1'`. `'on'` is accepted because that is what a checkbox with no
     * explicit value posts, and a future edit to the form must not quietly turn a template's
     * "publish it" into a refusal.
     */
    private static function flag(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        return match (true) {
            $raw === 1, $raw === '1', $raw === 'on', $raw === 'true' => true,
            $raw === 0, $raw === '0', $raw === 'off', $raw === 'false' => false,
            default => null,
        };
    }
}
