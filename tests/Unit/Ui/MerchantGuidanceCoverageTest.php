<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `P02-D9` / `P02-I2` ("contextual field help") AND `P02-I4` ("short task-oriented instructions") —
 * HOW MANY MERCHANT SCREENS ACTUALLY CARRY GUIDANCE, MEASURED RATHER THAN REMEMBERED.
 * =================================================================================================
 *
 * **ALL THREE ROWS WERE MATERIALLY STALE WHEN THIS WAS WRITTEN (2026-12-01), AND IN THE SAME
 * DIRECTION: THE WORK HAD BEEN DONE AND NOTHING RE-COUNTED IT.** The figures in the rows were
 * measured on 2026-10-25 and the rows still carried them:
 *
 *   | row | row's measurement | measured 2026-12-01 |
 *   |---|---|---|
 *   | `P02-D9` / `P02-I2` | `x-ss.field-help` is used by *"exactly three forms"* | **21 views** |
 *   | `P02-I4` | `x-ss.choice-group` is used *"only by the product screens"* | **9 views** |
 *
 * **AND THE FIRST MEASUREMENT OF THE SECOND FIGURE WAS 14, BY THE TRAP THIS FILE WAS ALREADY
 * WRITTEN TO AVOID.** `grep -rl x-ss.choice-group resources/views` returns **14** files; **five of
 * them only MENTION the component in a comment**, and three of those comments say the view is
 * deliberately *not* on it — `users/create.blade.php` records *"`x-ss.field-help` AND NOT
 * `x-ss.choice-group`: one `<select>` is ONE control"*, and `setting/email_notify_setting.blade.php`
 * records *"the fieldset stays inline rather than becoming `x-ss.choice-group`"*. So the naive
 * census counted a view as a consumer **because a comment explained that it is not one** — the same
 * polarity failure as a regex matching *"not an owner decision"*, in a third syntax.
 *
 * And the rows' `Gap` lines name specific screens as having none. Re-measured, most of that list is
 * wrong: `P02-D9`'s *"orders, categories, attributes, staff, settings, shipping, taxes, coupons"*
 * holds for **categories, attributes and coupons** and is false for **orders** (4 views),
 * **settings** (6), **shipping** (4), **staff/users** (2) and **taxes** (`tax_opt_setting`).
 *
 * So this file exists to stop the count being a remembered number. It is a RATCHET, not a target:
 * the floors below may only be raised, and the screens named as still lacking guidance are asserted
 * to be exactly those — in BOTH directions, so a screen that gains help must be removed from the
 * list and a screen that loses it reddens.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT DECIDE, BECAUSE IT IS NOT ENGINEERING'S TO DECIDE.
 *
 * All three rows end in the same sentence — *"or obtain an explicit owner decision scoping it"*. That
 * decision is **already tracked, under another phase's row**: `SUPPORT-002`'s `Next action` is *"Put
 * the coverage question to the owner — **how many merchant screens must carry contextual help** — and
 * nothing else."* So four Phase 02 rows (`D9`, `I2`, `I4`, and `I5`, which its own text ties to
 * `I2`/`I4`) are waiting on a question a fifth row in Phase 06 already asks. A coverage FLOOR can be
 * ratcheted without that answer; a coverage TARGET cannot, and this file sets no target.
 *
 * -------------------------------------------------------------------------------------------------
 * COMMENTS ARE STRIPPED BEFORE ANYTHING IS COUNTED.
 *
 * `CLAUDE.md` §3 records eight instances of a census satisfied — or broken — by prose about the
 * thing it measures, one of them a Blade comment containing the very literal it searched for. A
 * `{{-- the help used to live here --}}` must not count as a consumer, so `{{-- --}}` goes first.
 */
class MerchantGuidanceCoverageTest extends TestCase
{
    /**
     * Views using `<x-ss.field-help>`, re-measured 2026-12-01. A FLOOR: raise it when coverage grows.
     *
     * The row said three. It was **21** when this file was written — the three it named (product
     * create, product edit, customer create) being a seventh of the real set — and it is **29**
     * since the residual four directories were closed by `ResidualFormFieldHelpTest`. (An earlier
     * draft of this sentence said 22 against a measured 21, which is the same one-figure drift the
     * whole file exists to stop; the figure that is ENFORCED is the constant below, and it is the
     * only one worth believing.)
     */
    private const FIELD_HELP_FLOOR = 29;

    /**
     * Views using `<x-ss.choice-group>`, re-measured 2026-12-01. A FLOOR. The row said "the product
     * screens"; it was 9, and it is 10 since `AppSetting/index`'s `enable_domain` group — three
     * radios with no fieldset, no legend and no instruction — joined the component.
     */
    private const CHOICE_GROUP_FLOOR = 10;

    /**
     * Merchant form directories the rows name as carrying NO field help.
     *
     * **EMPTY SINCE 2026-12-01, AND THE EMPTINESS IS WHY THE CASE BELOW CHANGED SHAPE.** The four
     * that were here — `category`, `coupon`, `attributes`, `attribute_option` — now carry
     * associated help (`ResidualFormFieldHelpTest`, 6 cases / 196 assertions, 6 of 6 mutants
     * caught by `tests/Support/bin/mutate-p02i2-residual-field-help.py`), so the residual this
     * file was written to enumerate is closed and `orders`, `settings`, `shipping`, `staff` and
     * `taxes` were already wrong on the rows' own list before that.
     *
     * An empty list makes `assertSame([], $without)` pass against ANYTHING, which is this
     * repository's "the test cannot tell the two readings apart" — so the directories moved to
     * `CLOSED_RESIDUAL` below and are asserted POSITIVELY. Nothing is now asserted by absence.
     *
     * @var list<string>
     */
    private const STILL_WITHOUT_FIELD_HELP = [];

    /**
     * The residual that WAS open, now asserted to carry help — the same both-ways discipline as
     * `test_the_screens_the_rows_credit_with_help_really_have_it`, for the screens this phase
     * closed rather than the ones it found already closed.
     *
     * A directory here that LOSES its help fails, which is the regression this file exists to
     * report rather than let the rows become accidentally right again.
     *
     * @var list<string>
     */
    private const CLOSED_RESIDUAL = [
        'resources/views/category',
        'resources/views/coupon',
        'resources/views/attributes',
        'resources/views/attribute_option',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private function views(): array
    {
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $this->root() . '/resources/views', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $found[] = str_replace($this->root() . '/', '', $file->getPathname());
            }
        }

        sort($found);

        return $found;
    }

    /** A view's source with Blade comments removed, for the reason in the class docblock. */
    private function sourceWithoutBladeComments(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '',
            (string) file_get_contents($this->root() . '/' . $relative));
    }

    /** @return list<string> */
    private function consumersOf(string $component): array
    {
        $consumers = [];

        foreach ($this->views() as $view) {
            if (str_contains($this->sourceWithoutBladeComments($view), '<' . $component)) {
                $consumers[] = $view;
            }
        }

        return $consumers;
    }

    /* --------------------------------------------------------------------------------------- */

    #[Test]
    public function test_the_view_tree_was_read_at_all(): void
    {
        $views = $this->views();

        $this->assertGreaterThan(400, count($views),
            'premise: only ' . count($views) . ' Blade views were found under resources/views, so '
            . 'every count below is against a tree that was not really walked.');
    }

    #[Test]
    public function test_field_help_coverage_has_not_gone_backwards(): void
    {
        $consumers = $this->consumersOf('x-ss.field-help');

        $this->assertGreaterThanOrEqual(self::FIELD_HELP_FLOOR, count($consumers), sprintf(
            "Contextual field help reaches %d views; the measured floor is %d.\n\n"
            . "This is a RATCHET for `P02-D9` / `P02-I2`. If guidance was deliberately removed from "
            . "a screen, lower the floor in the same change and say why — the rows' own problem was "
            . "a figure nobody re-measured for five weeks.\n\nNow: %s",
            count($consumers), self::FIELD_HELP_FLOOR, implode(', ', $consumers)));
    }

    #[Test]
    public function test_choice_group_coverage_has_not_gone_backwards(): void
    {
        $consumers = $this->consumersOf('x-ss.choice-group');

        $this->assertGreaterThanOrEqual(self::CHOICE_GROUP_FLOOR, count($consumers), sprintf(
            "Task-oriented choice-group instructions reach %d views; the measured floor is %d.\n\n"
            . "This is a RATCHET for `P02-I4`. Now: %s",
            count($consumers), self::CHOICE_GROUP_FLOOR, implode(', ', $consumers)));
    }

    /**
     * THE ROWS' OWN "HAS NONE" LISTS, RE-MEASURED — and this is the direction that was wrong.
     *
     * Five of the eight directories `P02-D9` names had gained field help by the time anybody looked.
     * Asserting only the floor would let the rows keep naming them.
     */
    #[Test]
    public function test_the_screens_the_rows_credit_with_help_really_have_it(): void
    {
        $withHelp = $this->consumersOf('x-ss.field-help');

        $claims = [
            'orders' => 'resources/views/order/',
            'settings' => 'resources/views/setting/',
            'shipping' => 'resources/views/shipping',
            'staff' => 'resources/views/users/',
            'taxes' => 'resources/views/setting/tax_opt_setting.blade.php',
        ];

        foreach ($claims as $name => $prefix) {
            $matching = array_values(array_filter($withHelp,
                static fn (string $view): bool => str_starts_with($view, $prefix)));

            $this->assertNotEmpty($matching, sprintf(
                "`P02-D9` and `P02-I2` name `%s` as a merchant surface with NO contextual field "
                . "help, and on 2026-12-01 it had some. If that is no longer true, the rows became "
                . "right again by a REGRESSION rather than by being correct, and that is the thing "
                . "to report. Prefix searched: %s", $name, $prefix));
        }
    }

    /**
     * And the screens that genuinely still have none, in both directions.
     *
     * A directory on this list that GAINS help should be removed from it in the same change, so the
     * residual the rows are judged against stays the real one. That is why the assertion is `same`
     * rather than `contains`.
     *
     * THE LIST IS NOW EMPTY, so the case asserts BOTH halves and neither can pass vacuously: every
     * directory that was on it carries help (`CLOSED_RESIDUAL`, positive), and nothing else that it
     * named has slipped back off (the `same`, which an empty-versus-empty comparison alone would
     * satisfy against any implementation at all).
     */
    #[Test]
    public function test_the_residual_is_exactly_the_screens_named(): void
    {
        $withHelp = $this->consumersOf('x-ss.field-help');

        $this->assertNotEmpty(self::CLOSED_RESIDUAL,
            'premise: with both lists empty this case asserts nothing, which is how a coverage '
            . 'ratchet becomes decoration.');

        foreach (self::CLOSED_RESIDUAL as $directory) {
            $this->assertDirectoryExists($this->root() . '/' . $directory,
                "premise: {$directory} does not exist, so asserting anything about it says nothing.");

            $matching = array_values(array_filter($withHelp,
                static fn (string $view): bool => str_starts_with($view, $directory . '/')));

            $this->assertNotEmpty($matching, sprintf(
                '%s was the `P02-D9` / `P02-I2` residual and was closed on 2026-12-01 '
                . '(`ResidualFormFieldHelpTest`). It carries no `x-ss.field-help` any more, so the '
                . 'rows became right again by a REGRESSION rather than by being correct — which is '
                . 'the thing to report, not to re-declare.', $directory));
        }

        $without = [];

        foreach (self::STILL_WITHOUT_FIELD_HELP as $directory) {
            $this->assertDirectoryExists($this->root() . '/' . $directory,
                "premise: {$directory} does not exist, so naming it as lacking help says nothing.");

            $matching = array_filter($withHelp,
                static fn (string $view): bool => str_starts_with($view, $directory . '/'));

            if ($matching === []) {
                $without[] = $directory;
            }
        }

        $this->assertSame(self::STILL_WITHOUT_FIELD_HELP, $without, sprintf(
            "The residual moved. These were measured as the merchant form directories still "
            . "carrying no `x-ss.field-help`, and one of them now has some:\n  "
            . "declared: %s\n  still without: %s\n\nMove the one that gained help to "
            . "CLOSED_RESIDUAL and raise the floor in the same change.",
            implode(', ', self::STILL_WITHOUT_FIELD_HELP), implode(', ', $without)));
    }

    /**
     * THE `P02-I4` RESIDUAL, ENUMERATED THE SAFE WAY ROUND.
     *
     * `CLAUDE.md` §3: a census hunting for something dangerous is always short by the spelling
     * nobody thought of, so whitelist the SAFE set instead. Here the safe set is "a view with a
     * grouped choice that IS on `x-ss.choice-group`", and anything else is a residual **by
     * default** — including a grouping syntax this file does not know about.
     *
     * Storefront views are out of scope: `P02-I4` is a merchant-experience requirement, and
     * `front_end/` is Phase 03's surface. They are excluded by prefix and the exclusion is asserted
     * to have actually excluded something, so a silent change to the tree does not quietly widen
     * the count.
     */
    #[Test]
    public function test_the_merchant_choice_groups_not_yet_on_the_component_are_a_known_set(): void
    {
        $residual = [];
        $storefrontSkipped = 0;

        foreach ($this->views() as $view) {
            $source = $this->sourceWithoutBladeComments($view);

            $names = [];
            preg_match_all('/type=["\']radio["\'][^>]*name=["\']([^"\']+)["\']/', $source, $m);
            $names = array_merge($names, $m[1]);
            preg_match_all('/name=["\']([^"\']+)["\'][^>]*type=["\']radio["\']/', $source, $m);
            $names = array_merge($names, $m[1]);
            preg_match_all("/Form::radio\(\s*'([^']+)'/", $source, $m);
            $names = array_merge($names, $m[1]);

            $counts = array_count_values(array_map(
                static fn (string $n): string => str_replace('[]', '', $n), $names));

            $grouped = array_keys(array_filter($counts, static fn (int $n): bool => $n >= 2));

            if ($grouped === [] || str_contains($source, '<x-ss.choice-group')) {
                continue;
            }

            if (str_starts_with($view, 'resources/views/front_end/')) {
                $storefrontSkipped++;
                continue;
            }

            $residual[] = $view;
        }

        $this->assertGreaterThan(0, $storefrontSkipped,
            'premise: no storefront view was excluded, so either the exclusion stopped matching or '
            . 'the storefront stopped having grouped radios. Either way the number below is not '
            . 'the number this case means.');

        sort($residual);

        $this->assertSame([
            /* `resources/views/order/{create,edit}.blade.php` LEFT THIS LIST on 2026-12-06
               (`GAP-523`) by being DELETED — the only entries that ever have left it that way
               rather than by being fixed. They were stale copies of the coupon form posting to
               `coupon.store` / `coupon.update`, rendered by nothing; the decision and its three
               grounds are in `MerchantChoiceInstructionResidualTest`'s class docblock, which also
               keeps the census proving nothing renders them. Nothing is lost: `order.create` is a
               live ROUTE served by `OrderController::create()`, which renders `order.createOrder`.
               So this floor rises by two, and the surface that owed guidance stopped existing
               rather than acquiring any. */
            /* `resources/views/product/show.blade.php` LEFT THIS LIST on 2026-12-02 (GAP-521):
               both its stock choice sets are on `x-ss.choice-group` with translated legends and
               hints, so the floor rises by one view. It had three defects, not one -- no group of
               any kind, a `Form::label('', ...)` orphan drawing a heading that named nothing, and a
               `for` of three spaces leaving "In Stock" with no accessible name at all. */
            'resources/views/setting/brand_setting.blade.php',
            'resources/views/setting/currency_setting.blade.php',
            'resources/views/setting/storage_setting.blade.php',
            'resources/views/setting/tax_opt_setting.blade.php',
            'resources/views/theme_customize/customize.blade.php',
        ], $residual, sprintf(
            "The `P02-I4` residual moved — these are the merchant views with a grouped radio set "
            . "that are NOT on `x-ss.choice-group`. A view that joined the component should be "
            . "removed from this list and the floor raised; a NEW one means a screen shipped a "
            . "choice with no task-oriented instruction, which is the requirement.\n\nNow:\n  %s",
            implode("\n  ", $residual)));
    }
}
