<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Security\EvaluatesServerDirectives;
use Tests\TestCase;

/**
 * J32 — THE DOCUMENT-ROOT DENY DIRECTIVES ARE ARMED, AND THE RATCHET THAT SAYS SO.
 * =================================================================================================
 *
 * The owner approved arming the written P1-SEC-40 deny rules in the repository (decision `J32`,
 * `docs/development/OWNER-DECISION-PACKAGE.md`). Before that decision the directives were held in
 * `docs/security/p1-sec-40-apache-deny.conf` and BOTH served `.htaccess` files were
 * DIRECTIVE-IDENTICAL TO `main` — deliberately, so that a merge could not arm them. That identity
 * is the thing this file watches.
 *
 * SO THERE ARE TWO HALVES AND THE SECOND IS THE ONE THAT CATCHES A REGRESSION.
 *
 *   1. The deny directives are PRESENT and ACTIVE in the served files, and they refuse the paths
 *      they exist to refuse while still serving the ones the product needs.
 *   2. The served files are NO LONGER DIRECTIVE-IDENTICAL TO THE INERT STATE `main` HELD, which is
 *      embedded here as a constant rather than read from the live ref — see `MAIN_ROOT_DIRECTIVES`
 *      for why reading the branch would invert the moment this work merges. That identity is
 *      exactly how the rules were kept inert, so a change restoring it disarms them, and does so
 *      without deleting a single line that a "contains the directive" assertion would catch:
 *      replacing the file wholesale with the pre-decision copy reads as a tidy-up.
 *
 * WHAT THIS DOES NOT CLAIM. Arming a directive in the repository is not a deployment: no live host
 * was touched by this work and none is authorised to be. Incident #120 is a separate, unresolved
 * security obligation and nothing here resolves, mitigates or reopens it. The executed evidence
 * against real servers — Apache and nginx, isolated, on a throwaway document root — is
 * `tests/Support/Security/bin/verify-document-root-deny-rules.sh`; this file is the model that
 * keeps the committed bytes from drifting between those runs.
 *
 * WHY THE PATH MATRIX AND NOT A STRING SEARCH. `Options -Indexes` and a `<FilesMatch>` answer
 * different questions, a `RedirectMatch` reads the path and a `FilesMatch` reads the basename, and
 * the negative controls are where this goes wrong: uploads are served as `/storage/uploads/<file>`
 * through the `public/storage` symlink, so a deny on `/storage/` wholesale breaks every product
 * image on the storefront. Only `/storage/{logs,framework,app}` may be refused.
 */
class DocumentRootDenyRulesAreArmedTest extends TestCase
{
    use EvaluatesServerDirectives;

    private const ROOT_HTACCESS = __DIR__ . '/../../../.htaccess';
    private const PUBLIC_HTACCESS = __DIR__ . '/../../../public/.htaccess';
    private const APACHE_CONF = __DIR__ . '/../../../docs/security/p1-sec-40-apache-deny.conf';
    private const NGINX_CONF = __DIR__ . '/../../../docs/security/p1-sec-40-nginx-deny.conf';

    /**
     * THE INERT STATE: the directive lines `main` carried while the rules were being held off,
     * verbatim and in order, as `git show main:.htaccess` printed them with comments and blank
     * lines dropped.
     *
     * EMBEDDED AND NOT READ FROM THE BRANCH, FOR A REASON THAT MATTERS MORE THAN PORTABILITY. Once
     * this work reaches `main`, `main:.htaccess` IS the armed file — so a test that compared the
     * working tree against the live `main` ref would INVERT on merge and begin failing against
     * correct code. The baseline has to be the pre-decision state itself, and that is a constant.
     * Portability is the second reason: the Unit job checks out at the default depth, so `main` is
     * not guaranteed to be a local ref and a git-only test would silently stop asking.
     *
     * `inertDirectives()` still reads git when it can, but only to check this constant is faithful
     * while `main` has not yet merged the arming. A change to the stock rewrite block below is
     * MEANT to fail this test: that block is what the front controller depends on.
     */
    private const MAIN_ROOT_DIRECTIVES = [
        '<IfModule mod_rewrite.c>',
        '<IfModule mod_negotiation.c>',
        'Options -MultiViews -Indexes',
        '</IfModule>',
        '<Files .env>',
        'Order Allow,Deny',
        'Deny from all',
        '</Files>',
        'RewriteEngine On',
        'RewriteCond %{HTTP:Authorization} .',
        'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_URI} (.+)/$',
        'RewriteRule ^ %1 [L,R=301]',
        'RewriteCond %{REQUEST_URI} !(\.css|\.js|\.png|\.jpg|\.jpeg|\.gif|robots\.txt|\.ico|\.woff|\.woff2|.ttf|\.svg)$ [NC]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_FILENAME} !-f',
        'RewriteRule ^ index.php [L]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_FILENAME} !-f',
        'RewriteCond %{REQUEST_URI} ^/packages/workdo/',
        'RewriteRule ^packages/workdo/(.*)$ packages/workdo/$1 [L,NC]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_FILENAME} !-f',
        'RewriteCond %{REQUEST_URI} !^/public/',
        'RewriteRule ^(css|assets|market_assets|images|landing|uploads|storage|installer|js|vendor)/(.*)$ public/$1/$2 [L,NC]',
        '</IfModule>',
    ];

    private const MAIN_PUBLIC_DIRECTIVES = [
        '<IfModule mod_rewrite.c>',
        '<IfModule mod_negotiation.c>',
        'Options -MultiViews -Indexes',
        '</IfModule>',
        'RewriteEngine On',
        'RewriteCond %{HTTP:Authorization} .',
        'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_URI} (.+)/$',
        'RewriteRule ^ %1 [L,R=301]',
        'RewriteCond %{REQUEST_FILENAME} !-d',
        'RewriteCond %{REQUEST_FILENAME} !-f',
        'RewriteRule ^ index.php [L]',
        '</IfModule>',
    ];

    /**
     * URL paths that MUST be refused by the ARMED served file — not by the conf, which is what the
     * older test reads. `/storage/app/...` is the identity-document root and the reason `J32` was
     * decided; the rest were already written.
     */
    public static function refusedPaths(): array
    {
        return [
            'the identity-document root'   => ['/storage/app/private/kyc/'],
            'an identity document'         => ['/storage/app/private/kyc/7/store_syria/' . str_repeat('a', 64)],
            'the private disk generally'   => ['/storage/app/anything-at-all'],
            'the framework cache'          => ['/storage/framework/sessions/abc'],
            'the application log'          => ['/storage/logs/laravel.log'],
            'version-control metadata'     => ['/.git/config'],
            'the packfile index'           => ['/.git/objects/info/packs'],
            'a dotenv file'                => ['/.env'],
            'a dump by extension'          => ['/any-name.sql'],
            'a compressed dump'            => ['/backup.sql.gz'],
            'a dependency manifest'        => ['/composer.lock'],
            // MEASURED: the nginx snippet served all three with HTTP 200 while Apache refused
            // them, because its dotfile location needs `/.git` to be followed by `/` or the end
            // of the path and its manifest list did not name them. Both halves of the pair now
            // deny them; these rows are why that cannot quietly come apart again.
            'a git dotfile'                => ['/.gitignore'],
            'an editor config'             => ['/.editorconfig'],
            'a git attributes file'        => ['/.gitattributes'],
            'an internal directory'        => ['/database/migrations/2026_01_01_x.php'],
            'the test suite'               => ['/tests/Unit/Security/DocumentRootDenyRulesAreArmedTest.php'],
            // R07: the white-label template + generator live in this repository but are not web
            // assets. Its images and fonts have extensions the front-controller rewrite would skip.
            'the white-label template'     => ['/mobile/white-label/lib/main.dart'],
            'a template image'             => ['/mobile/white-label/assets/images/logo.png'],
            'the template directory'       => ['/mobile/white-label/'],
            // 2026-12-22: the document root is the whole repository, and all of these were served.
            'the internal documents'       => ['/docs/security/P1-SEC-40-INCIDENT.md'],
            'the instructions'             => ['/CLAUDE.md'],
            'a workflow'                   => ['/.github/workflows/ci.yml'],
            'another dotenv file'          => ['/.env.production'],
            'a dotenv file in a folder'    => ['/config/.env.local'],
            'a development script'         => ['/database/seed-p2dev.php'],
            'a model'                      => ['/app/Models/User.php'],
            'a theme script'               => ['/themes/stylique/verification.php'],
            'a module script'              => ['/packages/workdo/Zid/src/Routes/web.php'],
            'a PHP file among the uploads' => ['/uploads/2/avatar.php'],
            'the same, through the disk'   => ['/storage/uploads/2/avatar.phtml'],
            'a second front controller'    => ['/packages/index.php'],
            'the update script'            => ['/deployment/deploy.sh'],
            'the list of dependencies'     => ['/vendor/composer/installed.json'],
        ];
    }

    /**
     * URL paths that MUST keep resolving. A deny that breaks these is worse than no deny: the
     * storefront's images and the merchant's own authorised document door are both in here.
     */
    public static function servedPaths(): array
    {
        return [
            'an uploaded image'            => ['/storage/uploads/profile/avatar.png'],
            'an upload through the symlink' => ['/storage/uploads/logo/brand.jpg'],
            'the design system'            => ['/css/store-syria-ds.css'],
            'a themed asset'               => ['/market_assets/img/hero.webp'],
            'a public-prefixed asset'      => ['/public/js/flipdown.js'],
            'the front controller'         => ['/index.php'],
            'the site root'                => ['/'],
            'the authorised KYC door'      => ['/verification/documents/7/download'],
            'the KYC access log door'      => ['/verification/documents/7/access-log'],
            'the operator review queue'    => ['/platform/verification'],
            // `mobile` is a path SEGMENT at the root only: these must keep working.
            'a storefront slug that starts with mobile' => ['/mobile-shop/products'],
            'a nested mobile path'         => ['/shop/mobile/product/1'],
            'a storefront route'           => ['/shop/my-store/product/42'],
            'an admin api route'           => ['/api/admin/orders'],
            'the public front controller'  => ['/public/index.php'],
            'a certificate challenge'      => ['/.well-known/acme-challenge/token'],
            'a library asset'              => ['/vendor/datatables/datatables.min.js'],
            'a module asset'               => ['/packages/workdo/SkipCart/src/resources/assets/css/style.css'],
            'a module sample file'         => ['/packages/workdo/ImportExport/src/resources/assets/sample/sample.csv'],
            'a theme asset'                => ['/themes/stylique/assets/js/tailwind.js'],
            'the service worker'           => ['/serviceWorker.js'],
            'the public documentation'     => ['/platform/docs'],
            'a store that starts with app' => ['/apple-store/products'],
        ];
    }

    /** The premise: both served files exist and carry directives at all. */
    #[Test]
    public function test_both_served_files_exist_and_carry_directives(): void
    {
        foreach ([self::ROOT_HTACCESS, self::PUBLIC_HTACCESS] as $file) {
            $this->assertFileExists($file);
            $this->assertNotEmpty(
                $this->activeDirectiveLines((string) file_get_contents($file)),
                basename(dirname($file)) . '/.htaccess has no directives at all, so every '
                . 'assertion below would be about an empty file.'
            );
        }
    }

    /**
     * HALF ONE: THE DIRECTIVES ARE THERE AND ACTIVE.
     *
     * Asserted on the ACTIVE lines, never on the file's text: both files carry long prose that
     * names these directives, and a `assertStringContainsString` against the whole body is
     * satisfied by the comment explaining them. That is this project's recorded census failure,
     * eight times over.
     */
    #[Test]
    public function test_the_root_htaccess_carries_the_armed_deny_directives(): void
    {
        $active = implode("\n", $this->activeDirectiveLines((string) file_get_contents(self::ROOT_HTACCESS)));

        foreach ([
            'the internal storage subtrees' => '#^RedirectMatch\s+404\s+"\(\?i\)\^/storage/\(logs\|framework\|app\)#m',
            'version-control metadata'      => '#^RedirectMatch\s+404\s+".*\\\\\.\(git\|#m',
            'dependency manifests'          => '#^RedirectMatch\s+404\s+".*composer\\\\\.\(json\|lock\)#m',
            'internal directories'          => '#^RedirectMatch\s+404\s+".*bootstrap/cache#m',
            'dumps and backups by extension' => '#<FilesMatch\s+"\(\?i\)\\\\\.\(sql\|dump#m',
            'the authz-core deny'           => '#^Require\s+all\s+denied$#m',
        ] as $what => $pattern) {
            $this->assertMatchesRegularExpression(
                $pattern,
                $active,
                "The root .htaccess no longer carries an ACTIVE directive for {$what}. The owner "
                . 'approved arming these (decision J32); the written rules are in '
                . 'docs/security/p1-sec-40-apache-deny.conf. A commented-out copy does not count — '
                . 'this assertion reads the active lines only.'
            );
        }
    }

    #[Test]
    public function test_the_public_htaccess_carries_the_group_one_directives(): void
    {
        $active = implode("\n", $this->activeDirectiveLines((string) file_get_contents(self::PUBLIC_HTACCESS)));

        $this->assertMatchesRegularExpression(
            '#^RedirectMatch\s+404\s+".*\\\\\.\(git\|#m',
            $active,
            'public/.htaccess carries no active version-control deny. It matters only if the vhost '
            . 'is ever repointed at public/ — which is precisely the configuration in which the '
            . 'root .htaccess stops being read at all, so this copy is the defence in depth.'
        );

        $this->assertMatchesRegularExpression(
            '#<FilesMatch\s+"\(\?i\)\\\\\.\(sql\|dump#m',
            $active,
            'public/.htaccess carries no active dump/backup deny.'
        );
    }

    /**
     * HALF TWO: THE SERVED FILES ARE NO LONGER DIRECTIVE-IDENTICAL TO THE INERT STATE `main` HELD.
     *
     * This is the half that detects the regression, and the reason is historical rather than
     * theoretical: the rules were kept inert BY KEEPING THESE FILES DIRECTIVE-IDENTICAL TO `main`,
     * and `PROJECT-STATE` recorded that identity as the control. A change that restores it disarms
     * the rules without any single line looking deleted — the file just matches the pre-decision
     * copy again, which reads as a tidy-up.
     *
     * THREE ASSERTIONS, BECAUSE "NOT IDENTICAL" IS SATISFIED BY TWO OPPOSITE FACTS. Adding the deny
     * directives and dropping one of the stock `RewriteCond` lines both make the file differ from
     * the baseline, and the second would change what the front controller answers. So the diff is
     * asserted in both directions, and the baseline's own innocence is the premise.
     */
    #[Test]
    public function test_the_served_files_are_no_longer_directive_identical_to_the_inert_state(): void
    {
        foreach ([
            '.htaccess' => [self::ROOT_HTACCESS, self::MAIN_ROOT_DIRECTIVES],
            'public/.htaccess' => [self::PUBLIC_HTACCESS, self::MAIN_PUBLIC_DIRECTIVES],
        ] as $label => [$file, $embedded]) {
            $current = $this->activeDirectiveLines((string) file_get_contents($file));
            $baseline = $this->inertDirectives($label, $embedded);

            // THE PREMISE. If the baseline itself carried a deny directive, "differs from the
            // baseline" would stop meaning "armed" and the assertion below would be about nothing.
            $this->assertSame(
                [],
                array_values(array_filter(
                    $baseline,
                    static fn (string $line): bool => (bool) preg_match('/^(RedirectMatch|<FilesMatch)/', $line)
                )),
                'The embedded inert baseline for ' . $label . ' now contains a deny directive, so '
                . 'it is no longer the pre-decision state and the comparison below means nothing.'
            );

            $this->assertNotSame(
                $baseline,
                $current,
                $label . ' is DIRECTIVE-IDENTICAL to the inert state again, which is exactly how '
                . 'the P1-SEC-40 deny rules were kept off before the owner approved arming them '
                . '(J32). The directives are gone even though no single line looks deleted — the '
                . 'whole file matches the pre-decision copy. Re-apply '
                . 'docs/security/p1-sec-40-apache-deny.conf.'
            );

            $this->assertNotEmpty(
                array_diff($current, $baseline),
                $label . ' adds nothing to the inert directive set, so nothing was armed.'
            );

            $this->assertSame(
                [],
                array_values(array_diff($baseline, $current)),
                $label . ' has LOST a directive the stock configuration carries: '
                . implode(' | ', array_diff($baseline, $current)) . '. Arming the deny rules must '
                . 'add to the stock rewrite configuration, never replace part of it — dropping a '
                . 'RewriteCond here changes what the front controller answers.'
            );
        }
    }

    /**
     * The inert baseline: the embedded constant, checked against `git show main:<path>` when that
     * ref is reachable AND still inert.
     *
     * THE "STILL INERT" CONDITION IS THE WHOLE POINT. After this work merges, `main` carries the
     * armed file, and checking the constant against it would report the constant as stale when it
     * is exactly right. So the faithfulness check runs only while `main` has no deny directive of
     * its own; the four assertions in the caller run unconditionally either way, so nothing is
     * skipped.
     *
     * @param  list<string>  $embedded
     * @return list<string>
     */
    private function inertDirectives(string $path, array $embedded): array
    {
        $root = dirname(__DIR__, 3);

        foreach (['main', 'origin/main'] as $ref) {
            $out = [];
            $status = 1;
            exec(
                'cd ' . escapeshellarg($root) . ' && git show ' . escapeshellarg($ref . ':' . $path) . ' 2>/dev/null',
                $out,
                $status
            );

            if ($status !== 0 || $out === []) {
                continue;
            }

            $fromGit = $this->activeDirectiveLines(implode("\n", $out));

            $refCarriesADeny = array_filter(
                $fromGit,
                static fn (string $line): bool => (bool) preg_match('/^(RedirectMatch|<FilesMatch)/', $line)
            ) !== [];

            if (! $refCarriesADeny) {
                $this->assertSame(
                    $fromGit,
                    $embedded,
                    'The embedded inert baseline for ' . $path . ' has gone stale against ' . $ref
                    . ', which still carries no deny directive — so the stock configuration moved. '
                    . 'Update the constant in this test in the same change that moved it.'
                );
            }

            break;
        }

        return $embedded;
    }

    /**
     * PLACEMENT. The conf says to put the rules ABOVE `<IfModule mod_rewrite.c>`, and that is not
     * cosmetic: everything inside that guard stops applying the moment mod_rewrite is unloaded,
     * which is how the stock `<Files .env>` deny fails OPEN. A deny that can fail open is not a
     * deny.
     */
    #[Test]
    public function test_the_deny_directives_sit_outside_the_mod_rewrite_guard(): void
    {
        foreach ([self::ROOT_HTACCESS, self::PUBLIC_HTACCESS] as $file) {
            $lines = $this->activeDirectiveLines((string) file_get_contents($file));

            $guardAt = null;
            $lastDenyAt = null;

            foreach ($lines as $i => $line) {
                if (preg_match('/^<IfModule\s+mod_rewrite\.c>/', $line)) {
                    $guardAt ??= $i;
                }

                if (preg_match('/^(RedirectMatch|<FilesMatch)/', $line)) {
                    $lastDenyAt = $i;
                }
            }

            $this->assertNotNull($lastDenyAt, basename(dirname($file)) . '/.htaccess has no deny directive at all.');
            $this->assertNotNull($guardAt, basename(dirname($file)) . '/.htaccess no longer has the mod_rewrite guard.');

            $this->assertLessThan(
                $guardAt,
                $lastDenyAt,
                basename(dirname($file)) . '/.htaccess now has a deny directive INSIDE '
                . '<IfModule mod_rewrite.c>. Everything in that guard stops applying if '
                . 'mod_rewrite is unloaded, so the deny would fail open — the same flaw the stock '
                . '<Files .env> block has. Keep them above the guard.'
            );
        }
    }

    #[Test]
    #[DataProvider('refusedPaths')]
    public function test_the_armed_root_htaccess_refuses_a_path_it_must(string $path): void
    {
        $this->assertTrue(
            $this->apacheRefuses($path, (string) file_get_contents(self::ROOT_HTACCESS)),
            "The armed root .htaccess would SERVE {$path}. Widen the directives rather than "
            . 'removing the case: /storage/app is the identity-document root, which is the whole '
            . 'subject of decision J32.'
        );
    }

    #[Test]
    #[DataProvider('servedPaths')]
    public function test_the_armed_root_htaccess_still_serves_a_path_it_must(string $path): void
    {
        $this->assertFalse(
            $this->apacheRefuses($path, (string) file_get_contents(self::ROOT_HTACCESS)),
            "The armed root .htaccess now REFUSES {$path}, which must keep working. Uploads reach "
            . 'the browser as /storage/uploads/<file> through the public/storage symlink, and '
            . '/verification/documents/{id}/download is the merchant\'s own authorised door to '
            . 'their identity documents — the access this decision was required to preserve.'
        );
    }

    /**
     * THE NGINX EQUIVALENT MUST SAY THE SAME THING. `.htaccess` is ignored entirely by nginx, so
     * on an nginx host every protection in the armed file disappears unless the snippet carries
     * it. The repository's convention for nginx configuration is this committed snippet — there is
     * no vhost in the tree and `deployment/` carries none — so the snippet IS the supported form,
     * and it is pinned path for path against the Apache file rather than by eye.
     */
    #[Test]
    #[DataProvider('refusedPaths')]
    public function test_the_nginx_snippet_refuses_the_same_path(string $path): void
    {
        $this->assertTrue(
            $this->nginxRefuses($path, (string) file_get_contents(self::NGINX_CONF)),
            "The nginx snippet would SERVE {$path} while the armed .htaccess refuses it. On nginx "
            . 'the .htaccess is not read at all, so a gap here is a gap in the whole protection on '
            . 'that server.'
        );
    }

    #[Test]
    #[DataProvider('servedPaths')]
    public function test_the_nginx_snippet_still_serves_the_same_path(string $path): void
    {
        $this->assertFalse(
            $this->nginxRefuses($path, (string) file_get_contents(self::NGINX_CONF)),
            "The nginx snippet now REFUSES {$path}, which must keep working."
        );
    }

    /**
     * THE ONE MEASURED DIVERGENCE BETWEEN THE TWO SUPPORTED SERVERS, pinned so it cannot be
     * discovered a second time.
     *
     * nginx's `location ~* \.(sql|...|log)$` matches the URI, and a regex location beats the
     * `location /` catch-all, so a route whose last segment ends in a denied extension is REFUSED
     * before `try_files` ever runs. Apache SERVES the same URL, because `<FilesMatch>` tests the
     * final filename and the rewrite has already made that `index.php` — measured on real Apache
     * 2.4.58 and real nginx 1.24.0 by `bin/verify-document-root-deny-rules.sh`.
     *
     * NEITHER RULE IS NARROWED TO MATCH THE OTHER: nginx is the stricter of the two and fails
     * closed, and the URL shape cannot be produced through the product — `Str::slug()` strips the
     * dot it needs. Only the nginx half is asserted here, because `apacheRefuses()` has no
     * filesystem and therefore cannot model Apache's filename mapping; its docblock says so.
     */
    #[Test]
    public function test_the_nginx_snippet_is_the_stricter_of_the_two_on_a_dotted_route(): void
    {
        $nginx = (string) file_get_contents(self::NGINX_CONF);

        foreach ([
            '/shop/my-store/product/vintage-radio.old',
            '/shop/my-store/product/travel.log',
            '/shop/my-store/product/notebook.db',
        ] as $path) {
            $this->assertTrue(
                $this->nginxRefuses($path, $nginx),
                "the nginx snippet no longer refuses {$path}. That is a LOOSENING: the measured "
                . 'behaviour is a refusal, and the extension deny is what refuses a dump by its '
                . 'name wherever it sits. If this was narrowed deliberately, re-measure with '
                . 'bin/verify-document-root-deny-rules.sh and update its divergence rows too.'
            );
        }

        $this->assertFalse(
            $this->nginxRefuses('/shop/my-store/product/ordinary-item', $nginx),
            'and an ordinary storefront route is still served, so the rule above is about the '
            . 'extension and not about storefront routes in general'
        );
    }

    /**
     * The written conf stays the reviewed source of the rules, so the served file and the conf must
     * not diverge. Asserted as OUTCOMES over the whole matrix rather than as text, because the
     * conf is grouped by destination file and a textual diff would report that grouping as drift.
     */
    #[Test]
    public function test_the_armed_file_and_the_written_conf_agree_on_every_path(): void
    {
        $this->assertFileExists(self::APACHE_CONF);

        $conf = (string) file_get_contents(self::APACHE_CONF);
        $armed = (string) file_get_contents(self::ROOT_HTACCESS);

        $disagreements = [];

        foreach ([...array_values(self::refusedPaths()), ...array_values(self::servedPaths())] as [$path]) {
            if ($this->apacheRefuses($path, $conf) !== $this->apacheRefuses($path, $armed)) {
                $disagreements[] = $path;
            }
        }

        $this->assertSame(
            [],
            $disagreements,
            'The armed root .htaccess and docs/security/p1-sec-40-apache-deny.conf now disagree '
            . 'about: ' . implode(', ', $disagreements) . '. The conf is the reviewed statement of '
            . 'these rules; change both or neither.'
        );
    }
}
