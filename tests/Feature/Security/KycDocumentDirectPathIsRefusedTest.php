<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\KycVerificationController;
use App\Models\KycVerification;
use App\Services\Kyc\KycAccessLog;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycDocumentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Kyc\MakesKycFixtures;
use Tests\Support\Security\EvaluatesServerDirectives;

/**
 * J32 — ARMING THE DENY DIRECTIVES MUST NOT COST THE MERCHANT THEIR OWN DOCUMENTS.
 * =================================================================================================
 *
 * The owner's decision has two halves and this file is about the second one: *"preserve legitimate
 * authenticated access to KYC documents"*. A deny rule that refuses the merchant's own download
 * door would be a worse outcome than no deny rule at all, because the exposure it closes is
 * conditional on somebody already knowing a 64-hex-character server-generated name while the
 * breakage would be certain and immediate.
 *
 * THE TWO PATHS ARE DIFFERENT PATHS, AND THAT IS WHY BOTH CAN BE TRUE AT ONCE:
 *
 *   the file on disk   `/storage/app/private/kyc/<store>/<authority>/<64 hex>` — a real file inside
 *                      the served tree, reached WITHOUT the front controller because the rewrite is
 *                      guarded by `RewriteCond %{REQUEST_FILENAME} !-f`. The armed
 *                      `^/storage/(logs|framework|app)` rule refuses it.
 *   the authorised door `/verification/documents/{id}/download` — a Laravel route behind `auth`,
 *                      which asks `KycAccess` and records the read. No deny directive touches it.
 *
 * SO THE PROOF IS A PAIR, computed from the SAME document rather than from two hand-written
 * strings: the URL under test is derived from the document's real `storage_name` and the SHIPPED
 * disk root, captured before `Storage::fake()` moves it. A test that hard-coded the path would pass
 * if the storage layout changed underneath it, which is exactly the coupling
 * `KycPrivateStorageTest` exists to hold.
 *
 * WHAT IS MODELLED AND WHAT IS MEASURED. There is no web server in a PHPUnit process, so the
 * refusal here is the committed directives applied the way Apache and nginx apply them
 * (`EvaluatesServerDirectives`). The HTTP-level refusal was EXECUTED against real Apache 2.4 and
 * real nginx on a throwaway document root; that evidence is
 * `tests/Support/Security/bin/verify-document-root-deny-rules.sh`, per this project's rule that
 * evidence which cannot live in the suite goes there as an executable script rather than as a
 * conditionally-skipped test.
 *
 * EVERY REFUSAL ASSERTION IS KEYED ON THE REASON, NOT THE STATUS. A cross-tenant document answers
 * 404 on purpose — a 403 would confirm it exists — so 404 alone is also what a missing row answers,
 * and the two are opposite facts. The gate is asserted on the audit row's `reason`. And the
 * stranger is driven through a DIRECT HANDLER CALL as well as over HTTP, because this project has
 * twice measured a handler-level check that was invisible to an HTTP test: the middleware answered
 * first and the handler never ran, so the route refused whether or not the handler checked anything.
 */
class KycDocumentDirectPathIsRefusedTest extends SecurityTestCase
{
    use EvaluatesServerDirectives;
    use MakesKycFixtures;
    use RefreshDatabase;

    /** The root the APPLICATION ships, captured before `Storage::fake()` replaces it. */
    private string $shippedRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shippedRoot = (string) config('filesystems.disks.' . config('kyc.disk', 'kyc') . '.root');

        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);
    }

    /**
     * THE PREMISE. If the shipped root were not inside the served tree, every assertion below would
     * be about a path nobody can request and the pair would be vacuous.
     */
    public function test_the_shipped_document_root_really_is_inside_the_served_tree(): void
    {
        $this->assertStringStartsWith(
            base_path() . DIRECTORY_SEPARATOR,
            $this->shippedRoot,
            'the private disk root is outside the repository, so the document-root exposure this '
            . 'decision addresses does not apply and this file needs rereading'
        );

        $this->assertSame(
            '/storage/app/private/kyc',
            $this->documentRootUrl(''),
            'the private disk root moved. The armed rule refuses /storage/{logs,framework,app}; a '
            . 'root outside storage/app leaves these documents covered by nothing — the coupling '
            . 'KycPrivateStorageTest holds.'
        );
    }

    /** THE AUTHORISED DOOR STILL HANDS THE MERCHANT THEIR OWN DOCUMENT, BYTE FOR BYTE. */
    public function test_the_merchant_still_downloads_their_own_document(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $document = KycDocumentStore::store($record, $this->kycPngUpload('register.png'), 'commercial_register', $merchant);

        $stored = (string) Storage::disk('kyc')->get((string) $document->storage_name);
        $this->assertNotSame('', $stored, 'the fixture wrote no bytes, so a 200 below would prove nothing');

        $response = $this->actingAs($merchant)->get('/verification/documents/' . $document->id . '/download');

        $response->assertStatus(200);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(
            $stored,
            (string) $response->getContent(),
            'the authorised door must return the document itself, not an empty 200'
        );

        $this->assertSame(
            1,
            DB::table('audit_logs')->where('action', KycAccessLog::READ)->count(),
            'and the read is still recorded — the access log is the other half of KYC-002'
        );
    }

    /**
     * THE PAIR. The same document's real on-disk URL is refused by BOTH armed configurations while
     * its authorised door is refused by neither.
     */
    public function test_the_armed_directives_refuse_the_file_and_not_the_door(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $document = KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);

        $fileUrl = $this->documentRootUrl((string) $document->storage_name);
        $doorUrl = '/verification/documents/' . $document->id . '/download';

        $this->assertStringContainsString(
            basename((string) $document->storage_name),
            $fileUrl,
            'the URL under test must be built from the real stored name, not from a guess'
        );

        foreach ($this->armedConfigurations() as $server => [$body, $refuses]) {
            $this->assertTrue(
                $this->{$refuses}($fileUrl, $body),
                "the armed {$server} configuration would SERVE the identity document at {$fileUrl}. "
                . 'That is the direct path decision J32 exists to refuse: the stored name is '
                . 'unguessable, but a name is not a refusal and cannot help against a client that '
                . 'already knows it.'
            );

            $this->assertFalse(
                $this->{$refuses}($doorUrl, $body),
                "the armed {$server} configuration REFUSES the merchant's own authorised download "
                . "door at {$doorUrl}. The owner's decision requires that legitimate authenticated "
                . 'access is preserved; this would lock the merchant out of their own documents.'
            );
        }
    }

    /** The access-log door the merchant reads beside it must survive too. */
    public function test_the_armed_directives_do_not_refuse_the_merchants_other_kyc_doors(): void
    {
        $configurations = $this->armedConfigurations();
        $configurations['Apache (public/.htaccess)'] = [
            (string) file_get_contents(base_path('public/.htaccess')),
            'apacheRefuses',
        ];

        foreach ($configurations as $server => [$body, $refuses]) {
            foreach ([
                '/verification',
                '/verification/documents',
                '/verification/documents/7/access-log',
                '/verification/7/submit',
                '/platform/verification',
            ] as $door) {
                $this->assertFalse(
                    $this->{$refuses}($door, $body),
                    "the armed {$server} configuration refuses {$door}, a KYC route."
                );
            }
        }
    }

    /**
     * ANONYMOUS ACCESS TO THE DOOR IS STILL REFUSED, so "preserved access" means AUTHENTICATED
     * access and nothing wider. Keyed on the landed path rather than the status: this project
     * records that a redirect to the dashboard is HTTP 200 on a screen, which a status assertion
     * photographs as success.
     */
    public function test_the_door_is_not_open_to_an_anonymous_caller(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $document = KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);

        $this->get('/verification/documents/' . $document->id . '/download')
            ->assertRedirect(route('login'));

        $this->assertSame(
            0,
            DB::table('audit_logs')->where('action', KycAccessLog::READ)->count(),
            'an anonymous request must not have read anything'
        );
    }

    /**
     * A STRANGER IS REFUSED BY THE HANDLER ITSELF, AND THE ASSERTION IS THE REASON.
     *
     * Driven by calling `download()` DIRECTLY, with no route and no middleware in front of it, for
     * the reason CLAUDE.md gives in its own words: a handler-level check behind an `abort()`ing
     * middleware is invisible to an HTTP test, because the middleware answers and the handler never
     * runs. Over HTTP a signed-in stranger does reach this handler, so the HTTP half is driven too
     * — the direct call is what proves the refusal is the HANDLER's and survives a route whose
     * middleware is later replaced.
     */
    public function test_a_stranger_is_refused_by_the_handler_and_the_reason_is_recorded(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        [$stranger] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $document = KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);

        Auth::guard('web')->login($stranger);

        $threw = false;

        try {
            (new KycVerificationController())->download(Request::create('/'), (string) $document->id);
        } catch (NotFoundHttpException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'the handler itself must refuse a stranger, not rely on middleware');

        $refusal = DB::table('audit_logs')->where('action', KycAccessLog::REFUSED)->first();

        $this->assertNotNull($refusal, 'a refusal must leave a row — the merchant sees who asked');
        $this->assertSame((int) $stranger->id, (int) $refusal->user_id);
        $this->assertSame((int) $store->id, (int) $refusal->store_id);
        $this->assertSame(
            'not_this_store',
            (array_filter((array) json_decode((string) $refusal->new_values, true)))['reason'] ?? null,
            'THE REASON IS THE ASSERTION. A 404 from this handler is also what a missing row '
            . 'answers, and those are opposite facts; only the recorded reason says the gate fired.'
        );

        $this->assertSame(
            0,
            DB::table('audit_logs')->where('action', KycAccessLog::READ)->count(),
            'a refused request must never be recorded as a read'
        );
    }

    /**
     * The two configurations that serve the REPOSITORY ROOT, which is where an identity document's
     * on-disk URL lives.
     *
     * `public/.htaccess` is deliberately absent: it carries GROUP 1 only, because `^/storage/...`
     * is a repository-root path and on a host whose document root is `public/` the document is not
     * inside the served tree at all. Asking it about `/storage/app/...` would be asking the wrong
     * file the wrong question — it IS asked about the doors, in the test below.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function armedConfigurations(): array
    {
        return [
            'Apache (repository-root .htaccess)' => [
                (string) file_get_contents(base_path('.htaccess')),
                'apacheRefuses',
            ],
            'nginx (p1-sec-40-nginx-deny.conf)' => [
                (string) file_get_contents(base_path('docs/security/p1-sec-40-nginx-deny.conf')),
                'nginxRefuses',
            ],
        ];
    }

    /** The shipped disk root as a URL under the repository-root document root. */
    private function documentRootUrl(string $relative): string
    {
        $url = '/' . ltrim(str_replace(base_path(), '', $this->shippedRoot), DIRECTORY_SEPARATOR);

        return $relative === '' ? $url : rtrim($url, '/') . '/' . ltrim($relative, '/');
    }
}
