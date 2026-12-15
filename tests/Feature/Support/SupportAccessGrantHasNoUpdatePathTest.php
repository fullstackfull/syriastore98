<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * WHAT ACTUALLY HOLDS A GRANT'S ACTIVENESS SHUT: THERE IS NO UPDATE PATH.
 * =================================================================================================
 *
 * `SUPPORT-004` / `SUPPORT-005`. This file exists because of a finding the `tenant-authz-reviewer`
 * made ON THE FIX ITSELF, and it is worth stating plainly because the fix's own docblock had
 * claimed otherwise.
 *
 * `SupportAccessGate::withinKindCeiling()`'s limb 1 bounds `expires_at` against
 * `requested_at + ceiling`, and was described as closing "the slide" -- an `expires_at` pushed
 * forward in individually legal steps. IT CLOSES THAT ONE. It cannot close the general case, and
 * the reason is mechanical rather than a matter of degree:
 *
 *     `requested_at` IS IN THE SAME `$fillable` AS `expires_at`.
 *
 * So a writer who re-stamps the PAIR -- `requested_at = now`, `expires_at = now + ceiling` --
 * satisfies limb 1 (the span is exactly the ceiling) and limb 2 (the remaining life is exactly the
 * ceiling), for ever. No bound written inside that method can close it, because BOTH of limb 1's
 * operands are writable by whoever can write either one. A tighter number does not help.
 *
 * And it is worse than it looks on the production engine, by this repository's own measurement:
 * `verify-support-access-grants-on-mysql.php` records that on MariaDB 10.11 with
 * `STRICT_TRANS_TABLES`, assigning NULL to a `TIMESTAMP NOT NULL` column STORES THE CURRENT
 * TIMESTAMP. So `update(['requested_at' => null])` would re-base the issued span to `NOW()` for
 * free, and the gate's own `requested_at === null` guard would never fire, because the engine never
 * stores a null there to be guarded.
 *
 * -------------------------------------------------------------------------------------------------
 *  SO WHY IS THERE NO HOLE
 * -------------------------------------------------------------------------------------------------
 *
 * Because NOTHING UPDATES A GRANT. Measured over `app/`: the only `SupportAccessGrant::create()` is
 * in `SupportAccessGrants::request()`, which is also where the duration bound is applied, and the
 * only other writes are three `forceFill()` calls that touch consent, revocation and use counters
 * -- columns deliberately left OUT of `$fillable` for exactly this reason. No route, no controller
 * and no service performs an `update()` or a `fill()` on one.
 *
 * THAT CONTAINMENT WAS THE WHOLE DEFENCE AND NOTHING ASSERTED IT.
 * `SupportAccessGrantStructureTest::test_the_activeness_columns_are_not_mass_assignable` asserts
 * which columns are omitted from `$fillable` -- a different claim, and the weaker one, since
 * `$fillable` only governs mass assignment and says nothing about whether an update path exists at
 * all. The first handler to accept a grant edit would widen four axes at once and redden nothing:
 *
 *   `store_id`    -- re-point a consented grant at ANOTHER TENANT'S store. `activeGrant()` matches
 *                    on `grantee_id` + `store_id` and consent is only `consented_at !== null`, so
 *                    the original merchant's consent would authorise a store they do not own.
 *   `scope`       -- `orders` -> `full`, the one scope that authorises IMPERSONATION.
 *   `grantee_id`  -- transfer a merchant's consent to a different operator.
 *   `kind`/window -- the axis limb 1 bounds, defeated by re-stamping the pair.
 *
 * Both halves are asserted here: the ABSENCE of an update path over source, and the BEHAVIOUR of
 * every write the mechanism really performs, so that a path added in future reddens this file
 * whichever way it is written.
 *
 * @see \App\Support\SupportAccess\SupportAccessGate::withinKindCeiling()
 * @see \Tests\Feature\Support\SupportAccessGrantStructureTest  the `$fillable` half
 */
class SupportAccessGrantHasNoUpdatePathTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * EVERY MUTATING WRITE THE MECHANISM IS ALLOWED TO PERFORM, by the columns it writes.
     *
     * A SAFE SET AND NOT A DANGEROUS ONE, which is `CLAUDE.md` §3's rule: a list of forbidden
     * spellings is always short by the one nobody thought of, so anything not declared here is a
     * finding by default.
     *
     * @var array<string, list<string>>
     */
    private const DECLARED_WRITES = [
        'consented_at, consented_by' => ['consented_at', 'consented_by'],
        'revoked_at, revoked_by, revoked_reason' => ['revoked_at', 'revoked_by', 'revoked_reason'],
        'first_used_at, last_used_at, uses' => ['first_used_at', 'last_used_at', 'uses'],
    ];

    /** The columns that decide whether a grant authorises anything, and when it stops. */
    private const ACTIVENESS_COLUMNS = [
        'store_id',
        'grantee_id',
        'kind',
        'scope',
        'requested_at',
        'expires_at',
    ];

    private User $operator;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();
        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        (new User)->flushCache();

        config()->set('support_access.enforce', true);
        config()->set('support_access.max_duration_minutes', 1440);

        $this->requireTable('support_access_grants');
    }

    // =============================================================================================
    //  1. THE ABSENCE, OVER SOURCE
    // =============================================================================================

    /**
     * ONE CREATION SITE, AND IT IS THE ONE THAT APPLIES THE BOUND. If a second appeared, a grant
     * could be born outside `request()`'s duration refusal and `AccessKind`/`SupportAccessScope`
     * validation, which is where every rule about what may be asked for lives.
     */
    #[Test]
    public function test_a_grant_is_created_in_exactly_one_place(): void
    {
        $sites = [];

        foreach ($this->firstPartyPhpFiles() as $relative) {
            $source = $this->sourceWithoutComments($relative);

            if (str_contains($source, 'SupportAccessGrant::create(')
                || str_contains($source, "DB::table('support_access_grants')->insert")
                || str_contains($source, "DB::table('support_access_grants')->insertGetId")
            ) {
                $sites[] = $relative;
            }
        }

        $this->assertSame(['app/Support/SupportAccess/SupportAccessGrants.php'], $sites,
            "A support access grant is created somewhere other than `SupportAccessGrants::request()`:\n  "
            . implode("\n  ", $sites)
            . "\n\n`request()` is where the duration ceiling, the kind and the scope are checked. A "
            . 'grant born elsewhere has had none of those applied to it.');
    }

    /**
     * AND NOTHING UPDATES ONE. This is the assertion the containment actually rests on.
     *
     * COMMENT-STRIPPED, and not as a formality: this very file, the gate's own docblock and the
     * config now all contain prose about `update(` and `requested_at` while explaining that there
     * is no such call, which is the trap `CLAUDE.md` §3 records eight instances of.
     */
    #[Test]
    public function test_no_first_party_code_updates_a_grant_after_it_is_created(): void
    {
        $writers = [];

        foreach ($this->firstPartyPhpFiles() as $relative) {
            $source = $this->sourceWithoutComments($relative);

            if (! str_contains($source, 'SupportAccessGrant')
                && ! str_contains($source, 'support_access_grants')
            ) {
                continue;
            }

            foreach ([
                'SupportAccessGrant::query()->update(',
                'SupportAccessGrant::where',
                "DB::table('support_access_grants')->update",
                "DB::table('support_access_grants')->where",
                '$grant->update(',
                '$grant->fill(',
                '->updateOrCreate(',
            ] as $shape) {
                if (str_contains($source, $shape)) {
                    $writers[] = $relative . ' -> ' . $shape;
                }
            }
        }

        $this->assertSame([], $writers,
            "These sites can write a grant row outside `SupportAccessGrants`:\n  "
            . implode("\n  ", $writers)
            . "\n\nThe gate's ceiling cannot defend the issued window, because `requested_at` and "
            . '`expires_at` are both `$fillable` and re-stamping the pair satisfies both limbs for '
            . 'ever. The absence of an update path IS the defence. If this write is wanted, it must '
            . 're-apply `request()`\'s bound rather than rely on the gate.');
    }

    /**
     * EVERY WRITE THE SERVICE ITSELF PERFORMS IS DECLARED, by the columns it names. A fourth
     * `forceFill()` -- or one of the three growing a key -- is a finding, because `forceFill()`
     * bypasses `$fillable` entirely and is therefore the one call in this codebase that CAN move
     * `requested_at`.
     */
    #[Test]
    public function test_every_force_filled_column_set_is_declared(): void
    {
        $source = $this->sourceWithoutComments('app/Support/SupportAccess/SupportAccessGrants.php');

        preg_match_all('/forceFill\(\[(.+?)\]\)/s', $source, $matches);

        $found = [];

        foreach ($matches[1] as $block) {
            preg_match_all("/'([a-z_]+)'\s*=>/", $block, $keys);
            $found[] = $keys[1];
        }

        $this->assertNotEmpty($found, 'premise: the service really does forceFill something, so the '
            . 'comparison below is not satisfied by two empty lists');

        $declared = array_values(self::DECLARED_WRITES);

        sort($found);
        sort($declared);

        $this->assertSame($declared, $found,
            'The columns `SupportAccessGrants` writes through `forceFill()` are not the declared '
            . "set.\n\nDeclared: " . json_encode($declared) . "\nFound:    " . json_encode($found)
            . "\n\n`forceFill()` ignores `\$fillable`, so it is the one call here that can move "
            . '`requested_at` or `expires_at` and defeat the gate\'s issued-span limb. A new key '
            . 'belongs in `DECLARED_WRITES` only once somebody has read what it does.');
    }

    /**
     * AND NONE OF THOSE SETS TOUCHES AN ACTIVENESS COLUMN -- asserted separately from the set
     * comparison above, because that one would still pass if a declared set were WIDENED here and
     * in the constant together.
     */
    #[Test]
    public function test_no_declared_write_touches_a_column_that_decides_activeness(): void
    {
        foreach (self::DECLARED_WRITES as $label => $columns) {
            foreach ($columns as $column) {
                $this->assertNotContains($column, self::ACTIVENESS_COLUMNS,
                    "The `{$label}` write touches `{$column}`, which decides whether the grant "
                    . 'authorises anything or when it stops. Consent, revocation and use counters '
                    . 'are recorded ON a grant; they may not redefine it.');
            }
        }
    }

    // =============================================================================================
    //  2. THE BEHAVIOUR, so a path added in future reddens this whichever way it is written
    // =============================================================================================

    /**
     * RECORDING A USE DOES NOT MOVE THE ISSUED WINDOW, and this is the case that matters most of
     * the three: `recordUse()` SAVES THE ROW ON EVERY SUCCESSFUL DOOR HIT, so if `requested_at`
     * ever acquired `ON UPDATE CURRENT_TIMESTAMP` -- which it would on a server with
     * `explicit_defaults_for_timestamp = OFF`, being the first `TIMESTAMP` column on the table --
     * limb 1's anchor would advance on every use and the bound would become vacuous while reading
     * as enforced.
     *
     * The engine half of that is guarded out of suite by `verify-support-access-grants-on-mysql.php`
     * against `information_schema`. This half asserts the APPLICATION does not do it either.
     */
    #[Test]
    public function test_recording_a_use_does_not_move_the_issued_window(): void
    {
        $grant = $this->liveConsentedGrant();

        $before = [
            'requested_at' => (string) $grant->fresh()->requested_at,
            'expires_at' => (string) $grant->fresh()->expires_at,
        ];

        Carbon::setTestNow(Carbon::now()->addMinutes(7));

        SupportAccessGrants::recordUse($grant, $this->operator, ['probe' => 'no-update-path']);

        Carbon::setTestNow();

        $after = $grant->fresh();

        $this->assertSame($before['requested_at'], (string) $after->requested_at,
            '`recordUse()` moved `requested_at`. That is limb 1\'s anchor, so the issued-span bound '
            . 'would re-base itself on every door hit and a grant could run for ever inside a '
            . 'ceiling that reads as enforced.');

        $this->assertSame($before['expires_at'], (string) $after->expires_at,
            '`recordUse()` moved `expires_at`, so using a grant extends it.');

        $this->assertSame(1, (int) $after->uses,
            'premise: the use really was recorded, so the two assertions above are not passing '
            . 'because nothing happened at all');
    }

    /**
     * CONSENT AND REVOCATION DO NOT MOVE IT EITHER. Consent is the one a merchant triggers, so a
     * window that grew on consent would be merchant-reachable.
     */
    #[Test]
    public function test_consent_and_revocation_do_not_move_the_issued_window(): void
    {
        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::ORDERS,
            'a no-update-path probe',
            60,
        );

        $issued = [
            'requested_at' => (string) $grant->requested_at,
            'expires_at' => (string) $grant->expires_at,
        ];

        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        $grant = SupportAccessGrants::consent($grant, $this->merchant);

        $this->assertSame($issued['requested_at'], (string) $grant->fresh()->requested_at,
            'consenting moved `requested_at`');
        $this->assertSame($issued['expires_at'], (string) $grant->fresh()->expires_at,
            'consenting extended the grant, which would make the ceiling merchant-reachable');

        Carbon::setTestNow(Carbon::now()->addMinutes(3));
        SupportAccessGrants::revoke($grant, $this->operator, 'done');
        Carbon::setTestNow();

        $this->assertSame($issued['requested_at'], (string) $grant->fresh()->requested_at,
            'revoking moved `requested_at`');
        $this->assertSame($issued['expires_at'], (string) $grant->fresh()->expires_at,
            'revoking moved `expires_at`');
    }

    /**
     * THE HOLE, DEMONSTRATED, so that the docblock's correction is grounded in a measurement rather
     * than in an argument. This drives the write no handler performs and shows the gate ADMITS it:
     * that is why the absence of an update path is the defence and the ceiling is not.
     *
     * ASSERTED AS A PRESENT FACT AND NOT AS A WISH. If a future change makes the gate refuse a
     * re-stamped pair, this test fails and should be deleted with its finding -- it is not a
     * requirement that the hole stay open.
     */
    #[Test]
    public function test_restamping_both_columns_defeats_the_ceiling_which_is_why_the_absence_matters(): void
    {
        $grant = $this->liveConsentedGrant();

        $this->assertTrue(SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'premise: the grant is live before the re-stamp');

        Carbon::setTestNow(Carbon::now()->addDays(4));

        $this->assertFalse(SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'premise: four days later it has expired on its own, so the re-stamp below is doing '
            . 'the work and not the clock');

        $ceiling = AccessKind::maxDurationMinutes(AccessKind::SUPPORT);

        $grant->forceFill([
            'requested_at' => Carbon::now(),
            'expires_at' => Carbon::now()->addMinutes($ceiling),
        ])->save();

        $this->assertTrue(SupportAccessGate::grantIsActive($grant->fresh(), SupportAccessScope::FULL),
            'THE CEILING NOW REFUSES A RE-STAMPED PAIR. If that is deliberate, this test has done '
            . 'its job and should be removed together with the finding it records; the docblock on '
            . '`withinKindCeiling()` must be corrected in the other direction at the same time.');

        Carbon::setTestNow();
    }

    // =============================================================================================
    //  HELPERS
    // =============================================================================================

    private function liveConsentedGrant(): SupportAccessGrant
    {
        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'a no-update-path probe',
            60,
        );

        return SupportAccessGrants::consent($grant, $this->merchant);
    }

    /** @return list<string> */
    private function firstPartyPhpFiles(): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = str_replace(base_path() . '/', '', $file->getPathname());
            }
        }

        sort($files);

        $this->assertNotEmpty($files, 'premise: the census read some files');

        return $files;
    }
}
