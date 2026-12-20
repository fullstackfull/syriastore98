<?php

namespace Tests\Feature\Merchant;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ExchangeDifferenceCollection;
use App\Services\OrderExchange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Ui\MeasuresDesignSystemContrast;

/**
 * `J330` — THE COLLECTION STATE A MERCHANT READS IS LEGIBLE, AND IT WAS NOT.
 * =================================================================================================
 *
 * THE LESSON THAT DID NOT TRANSFER, FOR THE SECOND TIME, ON THE SAME TWO SCREENS.
 *
 * `PHASE-04-J40-J41-J74-EXCHANGE-AND-RESTOCK.md` records that the PERMISSION lesson did not carry
 * from the exchange-recording panel on the refund-details screen to the collection control on the
 * order-detail screen — *"the lesson did not transfer to the next control, on the next screen"*.
 * The CONTRAST lesson did not transfer either, in the same partial, and it was found the same way:
 * by an instrument rather than by a test of the rail.
 *
 * `order/partials/exchange-record.blade.php` shipped on 2026-12-05 wearing four raw host utilities
 * that this repository had ALREADY measured below WCAG AA and had ALREADY built replacements for:
 *
 *     `badge bg-warning`  "Payment requested"   `.text-danger`  the hand-over hold warning
 *     `badge bg-info`     "Awaiting payment"    `badge bg-success`  "Difference paid"
 *
 * **WHY A CLASS NAME IS A CONTRAST DEFECT HERE.** The vendored theme REDEFINES those utilities with
 * both a background and a foreground, each `!important`:
 *
 *     public/assets/css/style.css   .bg-warning  { background: #f4b41a26 !important;
 *                                                 color: #f4b41a !important; }
 *     public/assets/css/style.css   .bg-success  { background: var(--theme-color) !important;
 *                                                 color: var(--bs-white) !important; }
 *     public/assets/css/style.css   .bg-info     { background: #e8f8ff !important;
 *                                                 color: #000 !important; }
 *     public/assets/css/style.css   .text-danger { color: rgba(var(--bs-danger-rgb), ...)
 *                                                         !important; }   // #ff3a6e
 *     public/css/custom.css         .text-danger { color: red !important; }  // and this one wins
 *
 * **CITED BY SELECTOR, NOT BY LINE, AND THE FIRST FORM OF THIS BLOCK IS WHY.** It read
 * `style.css:9508 / :9492 / :9498 / :3302`. Three were right; the fourth was wrong by 6,112 lines
 * — line 3302 is `.invalid-feedback`, and `.text-danger` is at 9414 in a form this block did not
 * quote, reading the colour THROUGH `--bs-danger-rgb` rather than as a literal. A reader sent to
 * 3302 to check a TRUE claim finds an unrelated rule and concludes the claim is false, which is
 * exactly the failure mode CLAUDE.md records for a stale citation: worse than a wrong one. The
 * selector cannot drift and `grep -n '^\.text-danger'` finds it, so there is nothing to re-point.
 * Everything the four assertions below read is parsed from these sheets at run time BY SELECTOR
 * for the same reason.
 *
 * Measured by `Tests\Support\Ui\MeasuresDesignSystemContrast` — the one calibrated instrument —
 * compositing the translucent fill over the real card surface (`--ss-surface`):
 *
 *                            light            dark            verdict
 *     bg-warning  "requested"   1.68:1          5.68:1         FAILS AA in light
 *     text-danger  hold         3.45:1          4.12:1         FAILS AA in BOTH
 *     bg-success  "settled"     4.50:1 at the shipped default brand and UNBOUNDED below it
 *     bg-info     "accepted"   19.30:1         19.30:1         passes
 *
 * **THE 1.68 AND THE 3.45 ARE NOT THIS FILE'S FIGURES.** `FinanceStatusBadgeContrastTest`'s own
 * docblock records `Pending 1.68 light` for the identical `.bg-warning`, and
 * `DesignSystemStylesheetScopeTest` and `docs/development/phase-6/evidence/nav-004-operator-navigation/README.md`
 * both record `#ff3a6e` at `3.45:1 light / 4.12:1 dark`. Three independent prior measurements agree
 * with this one to two decimal places, which is what makes them evidence rather than arithmetic.
 *
 * **`bg-success` IS THE WORST OF THE FOUR AND LOOKS THE BEST.** It reads `var(--theme-color)` — the
 * MERCHANT'S OWN BRAND COLOUR — with white text, so its ratio is whatever the merchant picked. At
 * the shipped default `#0d6efd` it is exactly 4.50:1, sitting ON the AA boundary; at `#f4b41a` it
 * is 1.84:1 and at `#ffd814` 1.39:1. A test that measured only the default would have passed.
 *
 * **NO CSS-ONLY ROUTE IS OPEN, and that is already settled in this repository rather than argued
 * here.** `store-syria-ds.css`'s own reasoning block above `.ss-text-danger` records it for
 * `.text-danger`: the host declares it
 * `!important`, `custom.css` and `rtl-custom.css` declare `.text-danger { color: red
 * !important }`, the layout loads `custom.css` AFTER the main sheet, and out-importanting the host
 * would repaint the class in all 70 vendored WorkDo modules and break
 * `DesignSystemStylesheetScopeTest`'s confinement property. So the MARKUP changes — exactly as
 * `FinanceMoneyFigureContrastTest` and `FinanceStatusBadgeContrastTest` concluded for the figures
 * and the pills, and exactly as the SIBLING PARTIAL on this very screen already does:
 * `order/partials/shipments.blade.php` uses `.ss-text-danger`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A RENDER TEST AND NOT A SOURCE CENSUS
 * ══════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `CLAUDE.md`: a census that reads comments can be satisfied by prose about the thing it measures —
 * and this file's own docblock names `badge bg-warning` four times. Every assertion below is taken
 * from the DELIVERED HTML of a real request, and each is scoped to the collection CELL rather than
 * to the whole page, because `bg-warning` appears elsewhere in the WorkDo chrome and a page-wide
 * `assertStringNotContainsString` would be answering a different question.
 *
 * **THE SLOT-VS-PROP TRAP IS DRIVEN, not avoided.** `components/ss/status-badge.blade.php` is
 * `@props(['tone' => 'neutral', 'label'])` and renders `{{ $label }}`; `$slot` is IGNORED. So
 * `<x-ss.status-badge tone="warning">Payment requested</x-ss.status-badge>` compiles, passes
 * `BladeViewsCompileTest`, and renders an EMPTY 6px dot with no text at all — a worse outcome than
 * the illegible badge it replaced. One case below walks every `.ss-badge` in the cell and refuses
 * an empty one, so that failure mode cannot ship silently.
 */
class ExchangeCollectionStateLegibilityTest extends SecurityTestCase
{
    use MeasuresDesignSystemContrast;
    use RefreshDatabase;

    /** The card, so an absent utility is never satisfied by an absent card. */
    private const CARD = 'order-exchange-record';

    /** The cell every badge assertion below is scoped to. */
    private const CELL = 'exchange-collection-cell';

    private User $merchant;
    private \App\Models\Store $store;
    private Order $order;
    private int $shopperId;
    private int $exchangeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        /* `XSS::handle()`'s updater gate would otherwise send a privileged principal to
           `LaravelUpdater::welcome` under `RefreshDatabase`, and every case below would
           photograph a 302 to /update instead of reaching the handler. */
        $this->satisfyUpdaterGate();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        foreach (['Show Order', 'Manage Order'] as $permission) {
            $this->grantPermission(User::withoutGlobalScopes()->find($this->merchant->id), $permission);
        }

        $this->merchant = User::withoutGlobalScopes()->find($this->merchant->id);

        /* A REAL SHOPPER: `ExchangeDifferenceCollection::request()` refuses
           `the_order_names_no_customer` for `customer_id = 0`, so a guest fixture would make
           every state below unreachable. Raw, because `Customer` IS in `scoped_models`. */
        $this->shopperId = (int) DB::table('customers')->insertGetId([
            'first_name' => 'Owing', 'last_name' => 'Shopper',
            'email' => 'owing-legibility-' . uniqid('', false) . '@example.test',
            'store_id' => $this->store->id,
            'password' => bcrypt('not-a-real-credential'), 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->order = $this->exchangeOwing();
    }

    protected function tearDown(): void
    {
        Auth::logout();
        Cache::flush();

        parent::tearDown();
    }

    /** @return array<int, array{0: string}> */
    public static function directions(): array
    {
        return [['en'], ['ar']];
    }

    /**
     * `requested` — 1.68:1 in light mode, the worst of the four and the state a merchant sees
     * FIRST, because it is written the moment they press "Ask the customer to pay the difference".
     *
     * BOTH DIRECTIONS. The label goes through `__()`, so the Arabic run is what shows a hardcoded
     * English string; the CLASS is what carries the contrast and must be present in both.
     */
    #[DataProvider('directions')]
    public function test_the_payment_requested_state_does_not_wear_the_host_warning_utility(string $locale): void
    {
        app()->setLocale($locale);
        $this->placeTheRequest();

        $cell = $this->collectionCell();

        $this->assertStringContainsString(
            'ss-badge--warning',
            $cell,
            'the "Payment requested" state must use the design system tone (8.83:1 light, 9.81:1 '
                . 'dark) and not the host `.bg-warning`, which the theme repaints #f4b41a on a '
                . '#f4b41a26 tint — 1.68:1 on a light card, below WCAG AA'
        );

        $this->assertStringNotContainsString(
            'bg-warning',
            $cell,
            'the collection cell still carries the host `.bg-warning` utility. style.css\'s '
                . '`.bg-warning` rule repaints it `color: #f4b41a !important` on a 15% tint of '
                . 'itself, which is 1.68:1 in '
                . 'light mode. No CSS override is open — see this file\'s docblock — so the '
                . 'markup is the fix'
        );

        $this->assertStringContainsString(
            __('Payment requested'),
            $cell,
            'the state\'s own words must be in the cell: a tone class with no label is the '
                . 'slot-vs-prop trap, an empty 6px dot'
        );
    }

    /**
     * `accepted` — the one of the three that PASSES (19.30:1), asserted anyway, and that is
     * deliberate rather than padding. `bg-info` passes only because the theme happens to paint it
     * `#000` on `#e8f8ff`; nothing in the product holds it there, and a reader comparing the three
     * states would otherwise find two migrated and one not and have to guess which was intended.
     * Consistency across one column is the second reason `FinanceStatusBadgeContrastTest` gives
     * for migrating a pill that measures fine.
     */
    #[Test]
    public function test_the_awaiting_payment_state_does_not_wear_the_host_info_utility(): void
    {
        $this->placeTheRequest();
        $this->moveTheRequestTo(ExchangeDifferenceCollection::STATE_ACCEPTED);

        $cell = $this->collectionCell();

        $this->assertStringContainsString(
            __('Awaiting payment'),
            $cell,
            'premise: the accepted state must be the branch this cell rendered, or the assertions '
                . 'below are about some other state'
        );

        $this->assertStringContainsString(
            'ss-badge--info',
            $cell,
            'the "Awaiting payment" state must use the design system tone'
        );

        $this->assertStringNotContainsString(
            'bg-info',
            $cell,
            'the collection cell still carries the host `.bg-info` utility'
        );
    }

    /**
     * `settled` — AND THIS IS THE ONE THAT LOOKED SAFE. `.bg-success` reads
     * `var(--theme-color)`, the merchant's own brand, with white text, so its ratio is whatever
     * the merchant picked in the colour picker: 4.50:1 at the shipped default, 1.84:1 at `#f4b41a`,
     * 1.39:1 at `#ffd814`. A harness that measured only the default would have reported AA.
     */
    #[Test]
    public function test_the_difference_paid_state_does_not_wear_the_host_success_utility(): void
    {
        $this->placeTheRequest();
        $this->moveTheRequestTo(ExchangeDifferenceCollection::STATE_SETTLED);

        $cell = $this->collectionCell();

        $this->assertStringContainsString(
            __('Difference paid'),
            $cell,
            'premise: the settled state must be the branch this cell rendered'
        );

        $this->assertStringContainsString(
            'ss-badge--success',
            $cell,
            'the "Difference paid" state must use the design system tone (7.10:1 light, 8.79:1 '
                . 'dark) and not the host `.bg-success`, whose foreground is white on the '
                . 'MERCHANT\'S OWN brand colour and is therefore unbounded'
        );

        $this->assertStringNotContainsString(
            'bg-success',
            $cell,
            'the collection cell still carries the host `.bg-success` utility, which paints white '
                . 'text on `var(--theme-color)`: 1.39:1 for a merchant who picks a light brand'
        );
    }

    /**
     * THE HOLD WARNING, WHICH IS THE MOST SAFETY-CRITICAL SENTENCE ON THIS SCREEN and measured
     * BELOW AA IN BOTH THEMES — 3.45:1 light, 4.12:1 dark.
     *
     * It is the sentence implementing the owner's own clause *"Do not perform irreversible
     * fulfilment or financial effects that depend on unpaid settlement"*: the platform cannot stop
     * a human handing goods over, so the whole enforcement of that clause on this surface IS this
     * sentence being read. `order/partials/shipments.blade.php`, a sibling partial on this same
     * screen, already uses `.ss-text-danger` (9.12:1 light, 7.48:1 dark) — so this is not a new
     * decision, it is the one next door.
     */
    #[DataProvider('directions')]
    public function test_the_handover_hold_warning_does_not_wear_the_host_danger_utility(string $locale): void
    {
        app()->setLocale($locale);

        $cell = $this->collectionCell();

        $this->assertStringContainsString(
            'exchange-collection-hold',
            $cell,
            'premise: the hold warning must be on the screen at all. The fixture is an unsettled '
                . '`collect_from_customer` exchange, which is exactly its condition'
        );

        $this->assertStringContainsString(
            __('Do not hand over the replacement until the difference is paid.'),
            $cell,
            'premise: and it must carry its sentence, not only its hook class'
        );

        /*
         * READ AS CLASS TOKENS, NOT AS A SUBSTRING, AND THE FIRST FORM OF THIS ASSERTION PROVED
         * WHY — it was a regex and it was WRONG IN THE DIRECTION THAT READS AS A DEFECT.
         * `/\btext-danger\b/` MATCHES INSIDE `ss-text-danger`: `-` is a non-word character, so
         * there is a word boundary between the `ss-` prefix and `text`. The repaired markup
         * therefore failed its own negative assertion and looked unfixed. A class attribute is a
         * TOKEN LIST and the only honest way to ask "does this element carry class X" is to split
         * it. The same mistake in the other direction — a census asking whether `text-danger` is
         * absent from a page — would read `ss-text-danger` as the host utility and report a defect
         * that is a fix.
         */
        $classes = $this->classTokensOf($cell, 'exchange-collection-hold');

        $this->assertContains(
            'ss-text-danger',
            $classes,
            'the hold warning must use `.ss-text-danger` (--ss-danger-fg: 9.12:1 light, 7.48:1 '
                . 'dark) rather than the host `.text-danger`, which renders #ff3a6e at 3.45:1 in '
                . 'light and 4.12:1 in dark — below AA in BOTH — and plain `red` once custom.css '
                . 'loads after the main sheet. Carried: ' . implode(' ', $classes)
        );

        $this->assertNotContains(
            'text-danger',
            $classes,
            'the hold warning still carries the bare host `.text-danger` token. Carried: '
                . implode(' ', $classes)
        );
    }

    /**
     * THE SLOT-VS-PROP TRAP, DRIVEN. `status-badge.blade.php` ignores `$slot` and renders
     * `{{ $label }}`, so passing the words as content compiles, passes `BladeViewsCompileTest`,
     * and renders a 6px dot with NO TEXT — which every assertion above would still pass, because
     * each checks the class and the words separately and the words would still be in the sibling
     * sentence beside the badge. This case is the one that cannot.
     */
    #[Test]
    public function test_every_state_badge_in_the_cell_carries_visible_text(): void
    {
        $this->placeTheRequest();

        $cell = $this->collectionCell();

        /*
         * THE DOM AND NOT A REGEX, and the first form of this case is the reason. A non-greedy
         * `(.*?)</span>` over the badge stops at the FIRST closing tag, which belongs to the
         * `aria-hidden` dot NESTED INSIDE it — so every badge read as empty and the case failed
         * against correct markup. `CLAUDE.md`'s own rule for the documentation corpus, arriving
         * here: read the renderer's output structurally.
         */
        $badges = $this->elementsCarryingClass($cell, 'ss-badge');

        $this->assertNotSame([], $badges, 'premise: the cell renders no `.ss-badge` at all, so '
            . 'this case is measuring nothing');

        foreach ($badges as $badge) {
            /* The dot is `aria-hidden` decoration; what remains must be words. */
            $text = trim((string) $badge->textContent);

            $this->assertNotSame('', $text, sprintf(
                'a `.ss-badge` in the collection cell renders no text (classes: %s). That is the '
                . 'slot-vs-prop trap — `status-badge.blade.php` renders the `label` PROP and '
                . 'ignores `$slot`, so content passed as a slot becomes an empty 6px dot.',
                (string) $badge->getAttribute('class')
            ));
        }
    }

    /**
     * THE ARITHMETIC, WITH ITS CALIBRATION CONTROL, so the figures in this file's docblock are
     * re-derived on every run rather than remembered — `CLAUDE.md`'s rule that a duplicated figure
     * is only safe if something checks it.
     *
     * It asserts the DISAGREEMENT as well as the destination: the host values must still be the
     * failing ones, because the day the vendored theme changes them this migration's REASON has
     * gone and somebody should read that rather than inherit a sentence that is no longer true.
     */
    #[Test]
    public function test_the_tones_this_cell_now_uses_clear_aa_and_the_ones_it_left_did_not(): void
    {
        $this->assertTheContrastInstrumentIsCalibrated();

        foreach (['warning' => 4.5, 'info' => 4.5, 'success' => 4.5] as $tone => $floor) {
            foreach (['light', 'dark'] as $appearance) {
                $ratio = $this->contrast(
                    $this->designSystemToken('--ss-' . $tone . '-fg', $appearance),
                    $this->designSystemToken('--ss-' . $tone . '-bg', $appearance)
                );

                $this->assertGreaterThanOrEqual($floor, round($ratio, 2), sprintf(
                    '`ss-badge--%s` measures %.2f:1 in the %s appearance, below WCAG AA. This '
                    . 'cell was migrated onto that tone BECAUSE it clears AA; if the token has '
                    . 'moved, the migration needs re-deciding rather than this floor lowering.',
                    $tone, $ratio, $appearance
                ));
            }
        }

        /* `--ss-danger-fg` on the card surface, which is what the hold warning now renders as. */
        foreach (['light', 'dark'] as $appearance) {
            $ratio = $this->contrast(
                $this->designSystemToken('--ss-danger-fg', $appearance),
                $this->designSystemToken('--ss-surface', $appearance)
            );

            $this->assertGreaterThanOrEqual(4.5, round($ratio, 2), sprintf(
                '`.ss-text-danger` measures %.2f:1 on the %s card surface, below WCAG AA.',
                $ratio, $appearance
            ));
        }

        /*
         * AND THE HOST VALUES THIS CELL LEFT BEHIND, READ OUT OF THE VENDORED SHEETS AT RUN TIME.
         *
         * **THE FIRST FORM OF THIS BLOCK HARD-CODED `#f4b41a` AND `#ff3a6e` AND SURVIVED ITS OWN
         * MUTATION** — `mutate-exchange-collection-legibility.py` arm 7 repainted `.bg-warning` in
         * `style.css` and this case stayed green, because it was arithmetic over two literals that
         * agreed with each other by construction. That is `CLAUDE.md`'s *"a duplicated figure is
         * only safe if something checks it"* arriving inside the assertion written to check one:
         * a figure ratchet that reads no source is a figure checking itself. Both colours are now
         * parsed from the sheet the browser really loads, so the arm is CAUGHT and a theme change
         * says so instead of passing.
         */
        $hostSheet = $this->vendoredCss('public/assets/css/style.css');

        $hostWarningInk = $this->ruleValue($hostSheet, '.bg-warning', 'color');
        $hostWarningFill = $this->ruleValue($hostSheet, '.bg-warning', 'background-color');

        $this->assertSame(1.68, round($this->contrast(
            $hostWarningInk,
            $this->compositeOver($hostWarningFill, $this->designSystemToken('--ss-surface', 'light'))
        ), 2), sprintf(
            'the host `.bg-warning` (%s on %s over a light card) no longer measures the 1.68:1 '
            . 'this migration was made for. Re-read style.css and this file\'s docblock before '
            . 'changing anything: the reason may have expired rather than the migration being '
            . 'wrong.', $hostWarningInk, $hostWarningFill
        ));

        /*
         * `.text-danger` TAKES TWO READS, and the second is the one that paints. `style.css` sets
         * it from `--bs-danger-rgb` (#ff3a6e), and `public/css/custom.css`'s own `.text-danger`
         * rule then declares
         * `.text-danger { color: red !important }` — loaded AFTER `#main-style-link` in
         * `layouts/app.blade.php`, two author `!important` declarations of equal specificity, so
         * the later one wins and a merchant really sees `red`. BOTH are below AA, which is why the
         * migration is right either way, and both are asserted so that neither sheet can move
         * unnoticed.
         */
        $this->assertSame('#ff3a6e', $this->rgbTriplet($hostSheet, '--bs-danger-rgb'),
            'the theme\'s danger colour has moved; the 3.45:1 figure above was measured on #ff3a6e');

        $this->assertSame(3.45, round($this->contrast(
            $this->rgbTriplet($hostSheet, '--bs-danger-rgb'),
            $this->designSystemToken('--ss-surface', 'light')
        ), 2), 'the host `.text-danger` no longer measures 3.45:1 on a light card. Three prior '
            . 'measurements in this repository agree on that figure — '
            . 'DesignSystemStylesheetScopeTest, the nav-004 evidence README and this file — so if '
            . 'it has moved, the sheets have.');

        $this->assertSame(
            'red',
            $this->ruleValue($this->vendoredCss('public/css/custom.css'), '.text-danger', 'color'),
            'custom.css no longer overrides `.text-danger` with plain `red`. That override loads '
            . 'after the main sheet and is what a merchant really saw (4.00:1 light, 3.42:1 dark '
            . 'per FinanceMoneyFigureContrastTest) — still below AA, so the migration stands, but '
            . 'the reason recorded here should be re-read.'
        );
    }

    // ══════════════════════════════════════════════════════════════════════ FIXTURES

    /**
     * The class TOKENS of the one element in `$html` carrying `$hook`.
     *
     * Asserts there is exactly one, because "the element I meant is missing" and "the element I
     * meant carries the wrong class" are opposite facts that a silent `null` would merge.
     *
     * @return array<int, string>
     */
    private function classTokensOf(string $html, string $hook): array
    {
        $found = $this->elementsCarryingClass($html, $hook);

        $this->assertCount(1, $found, sprintf(
            'expected exactly one element carrying `%s`; found %d', $hook, count($found)
        ));

        return preg_split('/\s+/', trim((string) $found[0]->getAttribute('class'))) ?: [];
    }

    /**
     * Every element of `$html` whose class attribute carries `$token` as a WHOLE token.
     *
     * `contains(@class, 'ss-badge')` in XPath would also match `ss-badge__dot`, so the token list
     * is split in PHP rather than matched as a substring — the same distinction the hold-warning
     * case above records as a measured instrument defect.
     *
     * @return array<int, \DOMElement>
     */
    private function elementsCarryingClass(string $html, string $token): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $found = [];

        foreach ((new \DOMXPath($document))->query('//*[@class]') as $element) {
            $tokens = preg_split('/\s+/', trim((string) $element->getAttribute('class'))) ?: [];

            if (in_array($token, $tokens, true)) {
                $found[] = $element;
            }
        }

        return $found;
    }

    /** A vendored stylesheet with its comments stripped, read from the repository root. */
    private function vendoredCss(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        $this->assertFileExists($path, sprintf('%s is not in this tree, so no figure computed '
            . 'from it means anything', $relative));

        return (string) preg_replace('{/\*.*?\*/}s', '', (string) file_get_contents($path));
    }

    /**
     * The value `$property` is given in the rule whose selector list is EXACTLY `$selector`.
     *
     * Exactly, and not `str_contains`, because `.bg-warning i` also contains `.bg-warning` and a
     * loose match would silently read a descendant rule — which happens to carry the same colour
     * today and is precisely the kind of coincidence this repository records as a reading that
     * survives until it does not.
     */
    private function ruleValue(string $css, string $selector, string $property): string
    {
        $this->assertNotSame(0, preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER));

        $value = null;

        foreach ($rules as $rule) {
            if (trim($rule[1]) !== $selector) {
                continue;
            }

            if (preg_match('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;}]+)/i', $rule[2], $hit) === 1) {
                $value = trim(str_ireplace('!important', '', $hit[1]));
            }
        }

        $this->assertNotNull($value, sprintf(
            'no rule with the exact selector `%s` declares `%s`', $selector, $property
        ));

        return (string) $value;
    }

    /** A `--x-rgb: r, g, b` custom property as a hex colour. */
    private function rgbTriplet(string $css, string $name): string
    {
        $this->assertSame(1, preg_match(
            '/' . preg_quote($name, '/') . '\s*:\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*;/',
            $css,
            $m
        ), sprintf('`%s` is not declared as an r, g, b triplet in this sheet', $name));

        return sprintf('#%02x%02x%02x', (int) $m[1], (int) $m[2], (int) $m[3]);
    }

    /** Composite an `#rrggbbaa` fill over an opaque backdrop. */
    private function compositeOver(string $fill, string $backdrop): string
    {
        $f = ltrim($fill, '#');
        $b = ltrim($backdrop, '#');
        $alpha = strlen($f) === 8 ? hexdec(substr($f, 6, 2)) / 255 : 1.0;

        $out = '#';

        for ($i = 0; $i < 3; $i++) {
            $out .= str_pad(dechex((int) round(
                hexdec(substr($f, $i * 2, 2)) * $alpha + hexdec(substr($b, $i * 2, 2)) * (1 - $alpha)
            )), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    /**
     * The collection cell of the delivered page, and ONLY that cell.
     *
     * A page-wide search for `bg-warning` answers a different question: the WorkDo chrome uses
     * those utilities elsewhere, so a whole-page `assertStringNotContainsString` would be red
     * whatever this partial does. `CLAUDE.md`: scope the search to the block — an assertion over a
     * whole stylesheet answered *"does this string exist anywhere"* and a mutation survived it.
     */
    private function collectionCell(): string
    {
        $html = $this->screenAsMerchant();

        $this->assertStringContainsString(
            self::CARD,
            $html,
            'premise: the exchange card must render, or every assertion below is vacuous'
        );

        $this->assertSame(
            1,
            preg_match('#<td[^>]*class="[^"]*' . self::CELL . '[^"]*"[^>]*>(.*?)</td>#s', $html, $m),
            'premise: the collection cell was not found in the delivered page'
        );

        return $m[0];
    }

    private function screenAsMerchant(): string
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($this->merchant->id));
        (new User())->flushCache();

        $response = $this->get('/order-view/' . Crypt::encrypt($this->order->id));

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'premise: the order detail screen must render. Landed: ' . $response->getStatusCode()
                . ' ' . ($response->headers->get('Location') ?? '')
        );

        return (string) $response->getContent();
    }

    /** A live payment request through the real service, so the `requested` branch is genuine. */
    private function placeTheRequest(): void
    {
        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($this->merchant->id));

        [$state] = app(ExchangeDifferenceCollection::class)
            ->request($this->order, $this->exchangeId, $this->merchant);

        Auth::logout();

        $this->assertSame(
            ExchangeDifferenceCollection::REQUESTED,
            $state,
            'premise: a live request must exist, or the badge branch renders for nobody'
        );
    }

    /**
     * Move the live request to a later state.
     *
     * **A RAW `DB::table()` WRITE IS THE NATIVE READ/WRITE SHAPE HERE, not a shortcut.**
     * `exchange_payment_requests` has NO Eloquent model — `ExchangeDifferenceCollection`'s own
     * "NO ELOQUENT MODEL" reasoning — and `governingRequestsForOrder()` reads it with
     * `DB::table()`, so there is no model cache for a raw write to go stale against. The
     * alternative for `settled` would be a genuine `ExchangeCollectionOutcome`, which by
     * construction demands a provider reference and an `order_gateway_references` capture: that is
     * the RAIL's test (`J330ExchangeDifferenceCollectionTest`), and reproducing it here to paint a
     * badge would make this file depend on the provider machinery it is not about.
     */
    private function moveTheRequestTo(string $state): void
    {
        $updated = DB::table('exchange_payment_requests')
            ->where('store_id', $this->store->id)
            ->where('order_exchange_id', $this->exchangeId)
            ->update(['state' => $state]);

        $this->assertSame(1, $updated, sprintf(
            'premise: exactly one request row must have moved to `%s`; %d did', $state, $updated
        ));
    }

    /**
     * A DELIVERED ORDER WHOSE RETURNED LINE WAS SWAPPED FOR A DEARER PRODUCT, so the exchange's
     * direction is `collect_from_customer` — the only direction whose cell renders a state badge
     * or the hold warning at all.
     */
    private function exchangeOwing(): Order
    {
        $returned = $this->makeExchangeProduct('Returned', 200);
        $replacement = $this->makeExchangeProduct('Replacement', 260);

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . strtoupper(uniqid('', false)),
            'order_date' => now(),
            'customer_id' => $this->shopperId,
            'is_guest' => 0,
            'product_json' => json_encode([[
                'product_id' => $returned->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 200, 'name' => $returned->name, 'return' => 1,
            ]]),
            'product_id' => (string) $returned->id,
            'final_price' => 200, 'product_price' => 200, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'cod',
            'payment_status' => 'Paid', 'delivered_status' => 1,
            'store_id' => $this->store->id, 'delivery_date' => now(),
        ]);
        $order->save();

        Auth::logout();
        Auth::login(User::withoutGlobalScopes()->find($this->merchant->id));

        [$state, $row, $reason] = OrderExchange::record($order, [
            'product_id' => $returned->id,
            'variant_id' => 0,
            'replacement_product_id' => $replacement->id,
            'replacement_price' => '260.00',
            'units' => 1,
        ], User::withoutGlobalScopes()->find($this->merchant->id));

        Auth::logout();

        $this->assertSame(
            OrderExchange::EXCHANGED,
            $state,
            'premise: the exchange must have been recorded. Reason: ' . $reason
        );

        /* `record()` answers `[state, the stored ROW or null, reason]` — an object, not an id.
           A `(int)` cast over it throws, which is the lucky direction: a silent 0 would have made
           every `request()` below refuse for a reason this file is not about. */
        $this->exchangeId = (int) ($row->id ?? 0);

        $this->assertGreaterThan(0, $this->exchangeId, 'premise: the exchange row must have an id');

        return $order;
    }

    private function makeExchangeProduct(string $label, float $price): Product
    {
        $product = new Product();
        $product->forceFill([
            'name' => $label . uniqid('', false),
            'track_stock' => 1, 'stock_order_status' => 'not_allow',
            'price' => $price, 'product_stock' => 50, 'variant_product' => 0,
            'store_id' => $this->store->id, 'created_by' => $this->merchant->id,
        ]);
        $product->save();

        return $product;
    }
}
