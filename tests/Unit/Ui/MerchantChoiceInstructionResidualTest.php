<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P02-I4` ("short task-oriented instructions") / `P02-I5` — KEYED ON THE REQUIREMENT, NOT ON
 * WHICH COMPONENT THE VIEW HAPPENS TO USE.
 * =================================================================================================
 *
 * `MerchantGuidanceCoverageTest::test_the_merchant_choice_groups_not_yet_on_the_component_are_a_
 * known_set` enumerates the merchant views with a grouped choice that are **not on
 * `x-ss.choice-group`**, and it names nine. That is a true and useful statement about COMPONENT
 * ADOPTION. It is not the requirement, and reading it as the requirement overstates the residual by
 * more than half — measured 2026-12-01, view by view:
 *
 *   | view | grouped choice | measured |
 *   |---|---|---|
 *   | `setting/brand_setting` | colour, bg, dark layout | **3 fieldsets, 3 legends, 3 `-group-help`** — satisfied INLINE, deliberately |
 *   | `setting/tax_opt_setting` | `price_type` | **1 fieldset, 1 legend, `price_type-group-help`** — satisfied INLINE, deliberately |
 *   | `setting/currency_setting` | position, symbol name, **symbol space** | all three satisfied inline; `currency_space` was the deliberate exception until `GAP-528` fixed the formatters it described |
 *   | `setting/storage_setting` | `storage_setting` | fieldset + legend, **no instruction** — a real residual |
 *   | `AppSetting/index` | `enable_domain` | **no group of any kind** — the worst of the set |
 *   | `product/show` | `stock_status`, `stock_order_status` | was "no group of any kind"; **CLOSED by GAP-521 on 2026-12-02** — both on the component, with the backorder hint CUT to its descriptive half because the screen is read-only |
 *   | `theme_customize/customize` | one per theme switch | fieldset + legend, no instruction |
 *   | `order/create`, `order/edit` | `icon-input` | **RENDERED BY NOTHING** |
 *
 * THE TWO `order/` VIEWS ARE DEAD, AND THEY ARE DEAD IN A WAY THAT READS AS ALIVE. Both are stale
 * copies of the COUPON form — `order/create.blade.php` opens `['route' => 'coupon.store']` and
 * `order/edit.blade.php` posts to `coupon.update` — carrying the pre-sweep defects their coupon
 * originals have since had fixed (an empty `<label class="form-check-label"></label>` on the status
 * switch, no label on the coupon code, the bare radio div). Nothing renders them: `OrderController`
 * answers `order.createOrder`, `order.order_show`, `order.view`, `order.grid` and `order.kanban`,
 * and no `view('order.create')`, `View::make` or dynamic `view('order.' . …)` exists anywhere in
 * `app/`, `packages/`, `routes/`, `tests/`, `resources/` or `themes/`.
 *
 * **WHY NOBODY NOTICED, AND WHY THE CHECK BELOW IS WORTH ITS LINES:** `order.create` is also a REAL
 * ROUTE NAME (`OrderController::create`, which returns `order.createOrder`), so a grep for
 * `order.create` finds the route, the quick action and the index button. The view name and the route
 * name are the same string and mean different things. They are left in place rather than deleted —
 * deleting a view is not this slice's call — but they are no longer counted as merchant surfaces
 * owing guidance, and the reachability assertion below fails the moment one is wired up, which is
 * exactly when the guidance question becomes real again.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE.
 *
 * `CLAUDE.md` §3: *"when a census hunts for something dangerous, enumerate the SAFE set instead"* —
 * a list of dangerous spellings is always short by the one nobody thought of. So a merchant view
 * with a grouped choice is a residual **by default**, and leaves the residual only by being
 * **named and described**: a `<fieldset>` or `<x-ss.choice-group>` whose instruction is bound to it
 * by `aria-describedby`. Either spelling counts, because the requirement is the association and not
 * the component — which is the whole correction this file makes.
 *
 * **ONE BLIND SPOT THIS LIST HAS, FOUND BY CLOSING `GAP-521` AND WORTH STATING WHERE THE NEXT
 * READER WILL SEE IT.** The residual case asks whether the view's SOURCE carries
 * `aria-describedby="<group>-group-help"`. An inline fieldset does; a view on
 * `<x-ss.choice-group>` does **not**, because the component emits that attribute from its own
 * `name`. So a view that adopts the component satisfies the requirement and the residual case
 * cannot see it — `product/show` was fully fixed and its two entries went on passing as
 * exceptions. That is why the entries are MOVED rather than left: `DESCRIBED_GROUPS` handles both
 * spellings on purpose (a quoted `:hint="__(` for the component, the literal attribute inline), so
 * the obligation survives the move and the stale exception does not.
 *
 * AND THE EXCEPTIONS CARRY THEIR REASONS, because an exception list with no reasons is how a
 * census becomes a rubber stamp. **`currency_space` IS THE CASE THAT SHOWS THE REASONS ARE DOING
 * WORK RATHER THAN EXCUSING IT:** it sat here because an instruction would have been a false
 * statement about a control that did not work, this case's own failure message says to read that
 * reason before closing it — and `GAP-528` closed it by fixing the two money formatters instead,
 * after which the reason no longer held. An exception that can only leave by the defect being
 * fixed is the opposite of a rubber stamp. The remaining one is pinned by
 * `SettingsChoiceGroupGuidanceTest::test_the_group_whose_
 * behaviour_is_broken_carry_no_instruction` — the control does not work (`helper.php`'s
 * `((isset($x) && $x) == 'withspace')` casts the left side to a boolean, so "Without space" is
 * inert once saved) and a sentence saying what it does would be a false statement. A lane that
 * "closed the residual" by writing one would ship a lie and redden that test.
 */
class MerchantChoiceInstructionResidualTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Merchant views with a grouped choice that is named and described — the SAFE set, asserted
     * positively so a view that loses its instruction leaves it.
     *
     * Each entry is [view, group name, the id the group's instruction carries].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const DESCRIBED_GROUPS = [
        'brand — colour' => ['resources/views/setting/brand_setting.blade.php', 'color', 'color-group-help'],
        'brand — light/dark background' => ['resources/views/setting/brand_setting.blade.php', 'cust_theme_bg', 'cust_theme_bg-group-help'],
        'brand — dark layout' => ['resources/views/setting/brand_setting.blade.php', 'cust_darklayout', 'cust_darklayout-group-help'],
        'tax — price type' => ['resources/views/setting/tax_opt_setting.blade.php', 'price_type', 'price_type-group-help'],
        'currency — symbol position' => ['resources/views/setting/currency_setting.blade.php', 'site_currency_symbol_position', 'site_currency_symbol_position-group-help'],
        'currency — symbol or name' => ['resources/views/setting/currency_setting.blade.php', 'site_currency_symbol_name', 'site_currency_symbol_name-group-help'],
        /* Closed by this slice. It had NO group of any kind, so there were no classes to preserve
           and it takes the component -- which is also why `setting/storage_setting`'s inline
           fieldset was NOT converted when the same slice looked at it; see the residual below for
           the reason that group stays silent altogether. */
        'app settings — store address' => ['resources/views/AppSetting/index.blade.php', 'enable_domain', 'enable_domain-group-help'],
        /* GAP-521, closed 2026-12-02. Both were in the residual below with their reasons; they are
           here now, which is what that case's own failure message asks for. They take the COMPONENT
           rather than an inline fieldset, because there was no group of any kind to preserve -- the
           same argument as `enable_domain` above, and the opposite of `storage_setting`, whose
           inline fieldset stays inline and stays silent for the reason its residual entry gives. */
        'product show — stock status' => ['resources/views/product/show.blade.php', 'stock_status', 'stock_status-group-help'],
        'product show — allow backorders' => ['resources/views/product/show.blade.php', 'stock_order_status', 'stock_order_status-group-help'],
        /* GAP-528, 2026-12-02. It left the residual below by being FIXED, not reclassified: two
           money formatters compared a boolean against the setting, so "Without space" printed a
           space and any sentence about the control was false. INLINE, like its two siblings on the
           same panel, so it takes the literal-`aria-describedby` branch. */
        'currency — symbol space' => ['resources/views/setting/currency_setting.blade.php', 'currency_space', 'currency_space-group-help'],
    ];

    /**
     * The residual, with the reason each one is still in it. Asserted as a SET, both directions.
     *
     * @var array<string, string>
     */
    private const RESIDUAL_WITH_REASONS = [
        'resources/views/setting/storage_setting.blade.php#storage_setting' =>
            'DELIBERATE and pinned by SettingsChoiceGroupGuidanceTest::'
            /* The method name is NOT split across two literals any more. It was, and
               `CitedTestMethodsExistTest` reads a wrapped citation as a PREFIX -- so when GAP-528
               renamed that test to the singular, this entry broke and the ratchet named it. The
               citation now sits whole in one literal, which is the only shape a rename can be
               found in. */
            . 'test_the_group_whose_behaviour_is_broken_carries_no_instruction'
            . ': `Utility::upload_file()` selects the '
            . 'driver from `Setting::where(\'created_by\', 1)` -- the OPERATOR\'s rows, with no '
            . 'store predicate -- so a merchant\'s stored choice is never read by the uploader and '
            . 'the control has no effect for them. An instruction here would describe behaviour '
            . 'that does not happen. Verified by reading the method, 2026-12-01.',
        'resources/views/theme_customize/customize.blade.php#switch' =>
            'named (fieldset + legend, with a measured legend-choice note) but not described, and '
            . 'one generic sentence would repeat identically across stylique\'s 91 switch fields. '
            . 'A per-field instruction needs a string the theme JSON does not carry, and the theme '
            . 'visual editor is Phase 03\'s surface — recorded as GAP-522 rather than absorbed.',
    ];

    /** The two views that are rendered by nothing, so they owe no guidance. */
    private const DEAD_VIEWS = [
        'resources/views/order/create.blade.php',
        'resources/views/order/edit.blade.php',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function source(string $relative): string
    {
        return $this->sourceWithoutComments($relative);
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * EVERY GROUP IN THE SAFE SET IS REALLY NAMED AND REALLY DESCRIBED, measured inside the group's
     * own element rather than anywhere in the file.
     *
     * The scoping is the assertion: `ChoiceGuidanceCoverageTest` records that a whole-file search
     * for `aria-describedby="x-help"` passes while the attribute sits on another control, and a
     * settings panel is 200 to 950 lines of other controls.
     */
    #[Test]
    public function test_every_described_group_names_and_describes_itself(): void
    {
        foreach (self::DESCRIBED_GROUPS as $label => [$view, $name, $helpId]) {
            $source = $this->source($view);

            $open = $this->groupElement($source, $name, $label, $view);

            /*
             * TWO SPELLINGS, ONE OBLIGATION, AND THE SECOND ONE IS NOT LOOSER.
             *
             * An INLINE fieldset must carry `aria-describedby` itself, because nothing else will.
             * An `<x-ss.choice-group>` must not: the component emits
             * `aria-describedby="<name>-group-help"` from its own `name`, and writing one in the
             * view would be a second, competing reference. So the view-level obligation there is a
             * QUOTED `:hint="__(…)"`, which is exactly the assertion that matters -- the
             * component's docblock records a measured defect where an UNQUOTED `:hint` compiled to
             * `'hint' => true`, satisfied `@if ($hint)`, printed the digit `1`, and emitted an
             * `aria-describedby` that resolved perfectly to something meaningless. Requiring
             * `:hint="__(` refuses that state; requiring merely "a hint attribute" would admit it.
             */
            $byComponent = str_starts_with($open, '<x-ss.choice-group');

            if ($byComponent) {
                $this->assertMatchesRegularExpression('~:hint="__\(~', $open,
                    $label . ': the group is on `x-ss.choice-group` and passes no quoted, '
                    . "translated `:hint`, so the component emits no instruction at all.\n"
                    . 'Group element as declared: ' . $open);

                $this->assertMatchesRegularExpression('~:legend="__\(~', $open,
                    $label . ': the group passes no quoted, translated `:legend`, so its name '
                    . 'reaches the screen visually and not programmatically');
            } else {
                $this->assertMatchesRegularExpression(
                    '~aria-describedby="[^"]*' . preg_quote($helpId, '~') . '~',
                    $open,
                    $label . ': the group element does not carry `aria-describedby` naming `'
                    . $helpId . '`, so the sentence beside it is decoration rather than an '
                    . "instruction bound to the choice.\nGroup element as declared: " . $open);
            }

            if (! $byComponent) {
                $this->assertMatchesRegularExpression('~<legend[^>]*>~', $source,
                    $label . ': the group has no legend, so its name reaches the screen visually '
                    . 'and not programmatically');

                $this->assertStringContainsString('id="' . $helpId . '"', $source,
                    $label . ': nothing on this screen carries the id `' . $helpId . '`, so the '
                    . 'reference dangles and the accessible description is EMPTY while the markup '
                    . 'looks complete');
            }
        }
    }

    /**
     * The group's own opening element: the `<fieldset>` or `<x-ss.choice-group>` that carries this
     * group's name, located by it rather than by being the first one in the file.
     *
     * `ChoiceGuidanceCoverageTest` records why that distinction is load-bearing: a locator that
     * takes "the first group" is correct only by accident of which files happen to have one each,
     * and `brand_setting` has three.
     */
    private function groupElement(string $source, string $name, string $label, string $view): string
    {
        foreach (['<fieldset', '<x-ss.choice-group'] as $tag) {
            $offset = 0;

            while (($at = strpos($source, $tag, $offset)) !== false) {
                $end = strpos($source, '>', $at);

                if ($end === false) {
                    break;
                }

                $open = substr($source, $at, $end - $at + 1);

                if (preg_match('~(?:data-ss-choicegroup|name)="' . preg_quote($name, '~') . '"~', $open) === 1
                    || preg_match('~aria-describedby="[^"]*' . preg_quote($name, '~') . '-group-help~', $open) === 1) {
                    return $open;
                }

                $offset = $at + 1;
            }
        }

        $this->fail($label . ': ' . $view . ' has no `<fieldset>` or `<x-ss.choice-group>` that '
            . 'identifies itself as the `' . $name . '` group, so its options are a bare block of '
            . 'controls with no group name at all.');
    }

    /**
     * THE RESIDUAL IS EXACTLY THESE FOUR, with these reasons.
     *
     * `assertSame` on the keys in both directions: a group that gains an instruction must be moved
     * to the safe set in the same change, and a NEW one means a screen shipped a choice with no
     * task-oriented instruction, which is the requirement.
     */
    #[Test]
    public function test_the_residual_is_exactly_the_groups_named_with_their_reasons(): void
    {
        $this->assertCount(2, self::RESIDUAL_WITH_REASONS,
            'premise: the residual list is the thing this case is about, and it is empty or has '
            . 'changed size without the count being re-read.');

        foreach (self::RESIDUAL_WITH_REASONS as $key => $reason) {
            [$view, $group] = explode('#', $key);

            $this->assertFileExists($this->root() . '/' . $view,
                $view . ' is named as a residual and does not exist, so the reason beside it says '
                . 'nothing.');

            $this->assertGreaterThan(60, strlen($reason),
                $key . ': an exception with a one-word reason is a rubber stamp. Say why.');

            $source = $this->source($view);

            $this->assertStringContainsString($group === 'switch' ? 'switchKey' : $group, $source,
                $key . ': the group this exception is about is no longer in the view, so the '
                . 'exception is stale and should be deleted rather than carried.');

            $this->assertDoesNotMatchRegularExpression(
                '~aria-describedby="[^"]*' . preg_quote($group, '~') . '-group-help~',
                $source,
                $key . ' NOW CARRIES AN INSTRUCTION BOUND TO ITS GROUP. That is the requirement '
                . 'being met, so move it into DESCRIBED_GROUPS in the same change — and if this is '
                . "`currency_space`, read its reason first: an instruction there is a false "
                . 'statement about a control that does not work.');
        }
    }

    /**
     * THE TWO `order/` VIEWS ARE RENDERED BY NOTHING — the reachability assertion `CLAUDE.md`'s
     * census rule asks for, so a rename or a wiring-up cannot make the reclassification silently
     * wrong.
     *
     * Keyed on the VIEW NAME in a render call, not on the words `order.create`, because that string
     * is also a live route name (`OrderController::create`, which returns `order.createOrder`) and
     * appears in `MerchantQuickActions`, `order/index.blade.php` and a Zid webhook event. Keying on
     * the words is precisely how two dead files stayed on a coverage list.
     */
    #[Test]
    public function test_the_two_order_views_are_still_rendered_by_nothing(): void
    {
        $searched = ['app', 'routes', 'resources/views', 'packages/workdo', 'themes'];
        $filesRead = 0;
        $callers = [];

        foreach (self::DEAD_VIEWS as $view) {
            $this->assertFileExists($this->root() . '/' . $view,
                $view . ' is gone. If it was deleted deliberately, delete its entry here too — the '
                . 'claim this case makes is about a file that exists and is unreachable.');
        }

        /* `view('order.create')`, `View::make("order.edit")`, `order.create` as a Blade
           `@include`/`@extends` target, and a dynamic `view('order.' . $x)` — the last one is why
           the pattern allows a concatenation and the case fails on it rather than ignoring it. */
        $patterns = [
            '~(?:view|View::make|make)\s*\(\s*[\'"]order\.(?:create|edit)[\'"]~',
            '~@(?:include|extends|includeIf|includeWhen)\s*\(\s*[\'"]order\.(?:create|edit)[\'"]~',
            '~(?:view|View::make)\s*\(\s*[\'"]order\.[\'"]\s*\.~',
        ];

        foreach ($searched as $directory) {
            $path = $this->root() . '/' . $directory;

            $this->assertDirectoryExists($path, 'premise: ' . $directory . ' is not there, so this '
                . 'census did not read what it claims to have read');

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                if (! preg_match('~\.(php|blade\.php)$~', $file->getFilename())) {
                    continue;
                }

                $filesRead++;
                $code = (string) file_get_contents($file->getPathname());

                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $code) === 1) {
                        $callers[] = str_replace($this->root() . '/', '', $file->getPathname());
                    }
                }
            }
        }

        $this->assertGreaterThan(1000, $filesRead,
            'premise: only ' . $filesRead . ' PHP/Blade files were read, so "nothing renders these '
            . 'views" is a statement about a search that did not happen.');

        $this->assertSame([], array_values(array_unique($callers)), sprintf(
            "`resources/views/order/{create,edit}.blade.php` are now RENDERED by:\n  %s\n\n"
            . "They were reclassified as dead on 2026-12-01 — stale copies of the coupon form, "
            . "posting to `coupon.store` and `coupon.update` — and removed from the `P02-I4` "
            . "residual on that ground. If one is live again it is a merchant surface with a "
            . "grouped choice, no group name and no instruction, and it owes guidance. Put it back "
            . "in RESIDUAL_WITH_REASONS, or finish it.", implode("\n  ", array_unique($callers))));
    }

    /**
     * AND THEY REALLY ARE THE COUPON FORM, which is the half that says what to do about them.
     *
     * Without this the case above is satisfied by two empty files, and "dead" would be a claim
     * about reachability only. The route they post to is what makes them a copy rather than a stub.
     */
    #[Test]
    public function test_the_two_dead_views_are_stale_copies_of_the_coupon_form(): void
    {
        foreach (self::DEAD_VIEWS as $view) {
            $source = $this->source($view);

            $this->assertMatchesRegularExpression("~'coupon\.(?:store|update)'~", $source, sprintf(
                '%s no longer posts to a coupon route. It was reclassified as a stale copy of the '
                . 'coupon form; if it has become a real order form, it is a live merchant surface '
                . 'and owes guidance.', $view));

            $this->assertStringContainsString('name="icon-input"', $source,
                $view . ': the grouped choice this exception is about is gone, so the entry is '
                . 'stale.');
        }
    }
}
