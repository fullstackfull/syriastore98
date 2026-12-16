<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P06-06 — THE RECOMPOSED OPERATOR REGISTERS, MEASURED ON THE DELIVERED HTML.
 * =================================================================================================
 *
 * `tests/Unit/Ui/OperatorRegisterCompositionTest` asserts the SOURCE of these two screens. This
 * file asserts what the server actually sends, and the two are not the same question — three of the
 * assertions below cannot be made against source at all:
 *
 *   THE CARD PADDING. The defect this slice fixes is a `<div class="ss-card">` with no
 *   `.ss-card__body` inside it, which computes `padding: 0px` and prints its first child across the
 *   card's own border. On the SOURCE that is a grep. On the DELIVERED page it is a structural fact
 *   about every `.ss-card` the request produced, the layout's and the components' included, and
 *   that is what `test_every_card_the_operator_is_sent_carries_a_padded_body` measures.
 *
 *   THE ARABIC. `ArabicUiCoverageTest` proves the catalogue HOLDS a key. It cannot prove the key is
 *   REACHED: a string typed into `ar.json` and never rendered passes it, and so does a band whose
 *   labels were left in English while the keys sit unused beside them. Here the Arabic band labels
 *   are asserted on an Arabic page, which is the only instrument that distinguishes those.
 *
 *   THE LANDED PATH, NOT THE STATUS. `CLAUDE.md`: an `ActivatedModule()` gate answers
 *   `redirect()->route('dashboard')`, so a refused operator screen is **HTTP 200 on the dashboard**
 *   and a status assertion photographs the wrong screen as a pass. Every case here follows the
 *   redirect chain by hand, with a cap, and asserts the path it LANDED on.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `followingRedirects()` IS NOT USED
 * -------------------------------------------------------------------------------------------------
 *
 * It is unbounded — `while ($response->isRedirect())` — and `ThemeEditorShellRendersTest` records
 * ten minutes of hang from exactly that against a `redirect()->back()` refusal, because
 * `StartSession::storeCurrentUrl()` stores the previous URL for every GET that resolves a route
 * with no redirect check, so a refused GET can send the caller back to itself for ever. `follow()`
 * below caps the chain and FAILS on a loop instead of hanging.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FIXTURE IS THE OPERATOR, AND THE GATE IS IDENTITY
 * -------------------------------------------------------------------------------------------------
 *
 * Both routes carry `PlatformOperatorOnly` and both handlers call `refuseAnyoneButTheOperator()`
 * again. The gate is `users.type`, not a permission: `CLAUDE.md` records that `isAbleTo()` alone
 * REFUSES the platform operator because Laratrust has no super-admin bypass here, so
 * `makePlatformAdmin()` — which has no role and therefore no permission — is the correct principal
 * for these two screens and would be the wrong one for a permission-gated screen (`GAP-460`).
 *
 * `APP_DEBUG` IS OFF for every render. With it on the debug bar injects its own markup, which is
 * the control `CLAUDE.md` names for any measurement over a rendered admin page — and one of those
 * injected nodes is a `.ss-card`-shaped box in some themes, which would be counted below.
 */
final class OperatorRegisterCompositionRendersTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const HOST_CLAIMS = '/platform/host-claims';

    private const SECURITY_LOG = '/platform/security-log';

    private const INCIDENTS = '/platform/incidents';

    /**
     * Drive a screen as the platform operator and return the HTML the operator is SENT.
     *
     * The caches are both flushed: `User` is `Cachable` and several handlers read the platform
     * admin through `Cache::remember('admin_details', 3600, …)`, so a fixture without both is
     * served the pre-fixture row — which on a language fixture renders the other language and
     * reads as a missing translation.
     */
    private function render(string $uri, string $language = 'en'): string
    {
        config(['app.debug' => false]);

        $operator = $this->makePlatformAdmin(['language' => $language]);
        $this->makeStore($operator, ['default_language' => $language]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $response = $this->actingAs(User::find($operator->id))->get($uri);

        [$response, $landed] = $this->follow($response, $uri);

        $this->assertSame(
            $uri,
            $landed,
            'the operator did not land on ' . $uri . ' but on ' . $landed . '. A gate in this '
            . 'product refuses with `redirect()->route(\'dashboard\')`, which is HTTP 200 on a '
            . 'DIFFERENT screen — so the path is the assertion and the status is not.'
        );

        $this->assertSame(200, $response->getStatusCode(), $uri . ' did not render.');

        $html = (string) $response->getContent();

        $this->assertStringContainsString(
            'lang="' . $language . '"',
            $html,
            'premise: ' . $uri . ' did not declare ' . $language . ', so anything asserted about '
            . 'its words is measuring the wrong language. The locale comes from `users.language` '
            . 'through `SetLocate`, not from `app()->setLocale()`.'
        );

        return $html;
    }

    /** @return array{0: TestResponse, 1: string} the settled response and the path it landed on */
    private function follow(TestResponse $response, string $from): array
    {
        $seen = [$from];

        for ($hop = 0; $hop < 8 && $response->isRedirect(); $hop++) {
            $location = (string) $response->headers->get('Location');
            $path = parse_url($location, PHP_URL_PATH) ?: '/';

            $this->assertNotContains(
                $path,
                $seen,
                'the chain loops: ' . implode(' -> ', $seen) . ' -> ' . $path
            );

            $seen[] = $path;
            $response = $this->get($location);
        }

        $this->assertFalse(
            $response->isRedirect(),
            'still redirecting after 8 hops: ' . implode(' -> ', $seen)
        );

        return [$response, (string) end($seen)];
    }

    /** Every element whose class list holds `$class` exactly, as `DOMElement`s. */
    private function elements(string $html, string $class): array
    {
        $document = new \DOMDocument();

        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        $found = [];

        foreach ((new \DOMXPath($document))->query('//*[@class]') as $element) {
            if (in_array($class, preg_split('~\s+~', trim($element->getAttribute('class'))) ?: [], true)) {
                $found[] = $element;
            }
        }

        return $found;
    }

    /**
     * THE DEFECT, MEASURED WHERE IT HAPPENS.
     *
     * `.ss-card` declares no padding of its own; `.ss-card__body` carries it. Probed in Chromium on
     * both of these screens before this slice, every hand-written card computed
     * `padding: 0px 0px 0px 0px` with its first child inset 1px — the border — so each section's
     * heading was printed across the rule above it.
     *
     * The assertion is over the WHOLE delivered document rather than the view's own fragment,
     * deliberately: the layout, the components and any partial the chrome pulls in all contribute
     * cards to the page the operator actually receives, and a padded view inside unpadded chrome is
     * not a fixed screen.
     */
    #[Test]
    public function test_every_card_the_operator_is_sent_carries_a_padded_body(): void
    {
        $seen = 0;

        foreach ([self::HOST_CLAIMS, self::SECURITY_LOG, self::INCIDENTS] as $uri) {
            $html = $this->render($uri);

            $cards = $this->elements($html, 'ss-card');
            $seen += count($cards);

            foreach ($cards as $index => $card) {
                $bodies = 0;

                foreach ((new \DOMXPath($card->ownerDocument))->query('.//*[@class]', $card) as $descendant) {
                    $classes = preg_split('~\s+~', trim($descendant->getAttribute('class'))) ?: [];

                    if (in_array('ss-card__body', $classes, true)) {
                        $bodies++;
                    }
                }

                $this->assertGreaterThan(
                    0,
                    $bodies,
                    $uri . ': card #' . $index . ' has no `.ss-card__body`, so it computes '
                    . '`padding: 0px` and whatever it holds is printed against its own border. '
                    . 'Markup: ' . mb_substr(trim((string) $card->ownerDocument->saveHTML($card)), 0, 300)
                );
            }
        }

        /*
         * THE COUNT IS ACROSS BOTH SCREENS, NOT PER SCREEN, AND THAT IS A MEASUREMENT RATHER THAN
         * A CONVENIENCE. The security log delivers ZERO `.ss-card` by design: its one bounded
         * surface is the filter, and `.ss-filterbar` already carries a border, a radius, a
         * background and padding of its own, so wrapping it in a card drew a frame inside a frame.
         * Removing that wrapper is part of this slice. A per-screen premise would therefore have
         * to be satisfied by putting the double frame back.
         */
        $this->assertGreaterThan(
            0,
            $seen,
            'premise: no register delivered a single `.ss-card`, so this case asserted nothing. '
            . 'Either every screen left the design system or the DOM parse failed.'
        );
    }

    /** The composition itself, on the page rather than in the file. */
    #[Test]
    public function test_each_register_is_delivered_as_a_ruled_document(): void
    {
        foreach ([self::HOST_CLAIMS, self::SECURITY_LOG, self::INCIDENTS] as $uri) {
            $html = $this->render($uri);

            $this->assertStringContainsString(
                'css/store-syria-premium-operator.css',
                $html,
                $uri . ' was delivered without the premium operator stylesheet, so every '
                . 'composition class on it resolves to nothing and the page renders as a stack.'
            );

            $this->assertNotSame(
                [],
                $this->elements($html, 'ss-op-band'),
                $uri . ' was delivered with no summary band, so the state of the register is '
                . 'below the fold again.'
            );

            $this->assertNotSame(
                [],
                $this->elements($html, 'ss-op__split'),
                $uri . ' was delivered with no split, so every block on it is the same width and '
                . 'weight.'
            );

            $rails = $this->elements($html, 'ss-op__rail');

            $this->assertCount(
                1,
                $rails,
                $uri . ' was delivered with ' . count($rails) . ' margin rails; it should have one.'
            );

            $this->assertSame(
                'aside',
                $rails[0]->tagName,
                $uri . ': the rail is a `<' . $rails[0]->tagName . '>`. It must be an `<aside>` — a '
                . 'complementary landmark — or it is not reachable as a region at all.'
            );

            $this->assertNotSame(
                '',
                trim($rails[0]->getAttribute('aria-label')),
                $uri . ': the rail has no accessible name, so a screen reader announces an '
                . 'unnamed complementary region.'
            );

            $this->assertGreaterThanOrEqual(
                2,
                count($this->elements($html, 'ss-op-section__head')),
                $uri . ' was delivered with fewer than two section captions, so its sections no '
                . 'longer read as one ruled document.'
            );

            /* Every stats tile prints its period: that is what stops a bare count misleading, and
               `<x-ss.stat>` deliberately has no default for it. */
            $periods = $this->elements($html, 'ss-stat__period');
            $values = $this->elements($html, 'ss-stat__value');

            $this->assertSame(
                count($values),
                count($periods),
                $uri . ' delivered ' . count($values) . ' measures and ' . count($periods)
                . ' periods. A count with no period is the commonest way a dashboard misleads.'
            );
        }
    }

    /**
     * THE EMPTY REGISTER SAYS SO IN WORDS.
     *
     * With no claims and no readable log these screens have nothing to list, which is the state an
     * operator meets on a quiet day. Before this slice that was a bare muted paragraph; it is now
     * an `<x-ss.empty>`, and the difference is that the empty state is a composed region with an
     * icon and a sentence rather than a line of grey text under a heading.
     */
    #[Test]
    public function test_an_empty_register_renders_a_composed_empty_state(): void
    {
        $html = $this->render(self::HOST_CLAIMS);

        $this->assertNotSame(
            [],
            $this->elements($html, 'ss-empty'),
            'the host-claims register has no rows in this fixture and rendered no empty state, so '
            . 'an operator on a quiet day is shown a heading above nothing.'
        );
    }

    /**
     * THE ARABIC IS REACHED, NOT MERELY DECLARED.
     *
     * `ArabicUiCoverageTest` now covers `resources/views/superadmin/`, which proves the catalogue
     * HOLDS each key this slice added. It cannot prove the key is rendered — a string typed into
     * `ar.json` and never reached passes it. These are the band labels and the rail's own heading,
     * asserted as Arabic text on an Arabic page.
     */
    #[Test]
    public function test_the_recomposed_registers_read_in_arabic(): void
    {
        $claims = $this->render(self::HOST_CLAIMS, 'ar');

        foreach ([
            'المضيفات المحجوزة',
            'ما يحتويه هذا السجل',
            'الغرض من هذه الشاشة',
        ] as $arabic) {
            $this->assertStringContainsString(
                $arabic,
                $claims,
                'the Arabic host-claims register did not render "' . $arabic . '". A missing '
                . 'catalogue entry renders the English key with no error at all, so an Arabic page '
                . 'silently reads English.'
            );
        }

        $log = $this->render(self::SECURITY_LOG, 'ar');

        foreach ([
            'ما تمت قراءته',
            'الغرض من هذه الشاشة',
        ] as $arabic) {
            $this->assertStringContainsString(
                $arabic,
                $log,
                'the Arabic security log did not render "' . $arabic . '".'
            );
        }
    }
}
