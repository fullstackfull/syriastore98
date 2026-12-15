<?php

namespace Tests\Unit\Database;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J37` — THE HOST'S REFERRAL MIGRATIONS AND THE VENDORED ONES CANNOT DRIFT APART.
 * =================================================================================================
 *
 * The owner's `J37` authorised *"necessary development/test migrations"* so that the referral path
 * could be verified at all. Those migrations create tables the **module** owns, which creates a
 * hazard the migrations themselves cannot guard: if an upstream `ProductAffiliate` update changes a
 * column, the host and the module end up with two different ideas of the same table — the host's
 * `hasTable()` guard returns early, `migrate:status` reports "Ran", and the wrong schema becomes
 * permanent AND invisible. That is the exact failure mode Gate F's own migrations describe, in a
 * form Gate F's remedy cannot reach, because there is no production measurement of these tables to
 * compare against: they are not in the dump, since the module is not installed there either.
 *
 * SO THE VENDORED FILES ARE THE AUTHORITY AND ARE PINNED BY HASH. An upstream change FAILS THE BUILD
 * and sends a reader here, which is the same rule this project applies to a vendored view it
 * overrides: *"an override view is a verbatim copy and a test pins it equal to the vendored one...
 * so a module update FAILS the build instead of silently serving the old markup."*
 *
 * AND THE COLUMN SETS ARE COMPARED AS WELL AS HASHED, because a hash says only *something changed*.
 * The comparison says *what*, and it is the thing a reader needs when the hash fails.
 *
 * -------------------------------------------------------------------------------------------------
 * ONE DELIBERATE DIFFERENCE, ASSERTED AS A DIFFERENCE
 * -------------------------------------------------------------------------------------------------
 *
 * The vendored `customers` migration BACKFILLS a random `affiliate_code` for every existing shopper.
 * The host's does not, for three reasons set out in its own docblock — a data write does not belong
 * in a migration nobody has approved for production, the vendored uniqueness check is cross-tenant
 * and guarantees nothing without an index, and a code nobody asked for is a referral identity
 * attached to people before any merchant has switched a programme on. {@see
 * self::test_the_host_migration_does_not_backfill_a_random_code} asserts the absence in BOTH
 * directions: the vendored file DOES contain the backfill and the host's does NOT, so neither half
 * can rot without saying so.
 *
 * A PLAIN `PHPUnit\Framework\TestCase` — this reads files and boots nothing.
 */
final class ReferralSubstrateMigrationParityTest extends TestCase
{
    use StripsSourceComments;

    /**
     * vendored file => [host file, the columns the host must declare].
     *
     * The hash is NOT in this map, deliberately. A hash written here is a fifth place a figure
     * lives, and this project records a duplicated figure as safe only when something checks it;
     * {@see self::test_the_vendored_source_is_pinned} computes both sides from the files instead, so
     * there is nothing to restate and nothing to go stale.
     *
     * @var array<string, array{host: string, columns: list<string>}>
     */
    private const SUBSTRATE = [
        'packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033247_create_affiliate_settings_table.php' => [
            'host' => 'database/migrations/2026_12_02_000100_create_affiliate_settings_table.php',
            'columns' => ['percentage', 'minimum_threshold_amount', 'is_enable', 'store_id', 'created_by'],
        ],
        'packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033330_create_affiliate_transactions_table.php' => [
            'host' => 'database/migrations/2026_12_02_000200_create_affiliate_transactions_table.php',
            'columns' => ['company_id', 'order_id', 'product_order_id', 'final_price', 'commission', 'affiliate_code', 'store_id'],
        ],
        'packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033309_create_transaction_orders_table.php' => [
            'host' => 'database/migrations/2026_12_02_000300_create_transaction_orders_table.php',
            'columns' => ['req_amount', 'req_user_id', 'status', 'date', 'store_id'],
        ],
        'packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033433_add_affiliate_code_to_customers_table.php' => [
            'host' => 'database/migrations/2026_12_02_000400_add_referral_columns_to_customers_table.php',
            'columns' => ['affiliate_code', 'used_affiliate_code', 'commission_amount'],
        ],
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path, "[{$relative}] is missing, so this comparison measures nothing");

        return (string) file_get_contents($path);
    }

    /** THE PREMISE: all eight files exist and none is empty. */
    public function test_the_premise_every_file_is_readable(): void
    {
        $this->assertCount(4, self::SUBSTRATE, 'the substrate is four pieces; a fifth or a missing one is a different slice');

        foreach (self::SUBSTRATE as $vendored => $spec) {
            $this->assertNotSame('', trim($this->read($vendored)));
            $this->assertNotSame('', trim($this->read($spec['host'])));
        }
    }

    /**
     * THE VENDORED SOURCE IS PINNED. An upstream change fails here rather than silently diverging.
     *
     * THE EXPECTED HASHES ARE READ FROM A SIDECAR FILE AND NOT WRITTEN IN THIS TEST, so that
     * updating a pin is a visible, reviewable one-line change in a file whose only purpose is to
     * hold pins — and so that this test's own line numbers are not part of the pin, which is the
     * line-citation hazard this project has paid for repeatedly.
     */
    public function test_the_vendored_source_is_pinned(): void
    {
        $pinFile = $this->root() . '/tests/Support/Database/referral-substrate-hashes.json';

        $this->assertFileExists($pinFile, 'the pin file is missing, so nothing is pinned');

        $pins = json_decode((string) file_get_contents($pinFile), true);

        $this->assertIsArray($pins);

        foreach (self::SUBSTRATE as $vendored => $spec) {
            $this->assertArrayHasKey($vendored, $pins, "[{$vendored}] carries no pin");

            $this->assertSame(
                $pins[$vendored],
                hash('sha256', $this->read($vendored)),
                "The vendored migration [{$vendored}] has changed.\n\n"
                . "That is not automatically wrong -- an upstream update is allowed to change it -- "
                . "but the HOST migration beside it was written from this file, so the two may now "
                . "create different structures. Read the diff, bring "
                . "[{$spec['host']}] into line if the structure moved, then update the pin in "
                . "tests/Support/Database/referral-substrate-hashes.json in the SAME change.\n\n"
                . "Why this matters more than it looks: the host migration guards on `hasTable()`, "
                . "so where the module created the table first the host migration returns early and "
                . "reports \"Ran\". A divergence is therefore permanent AND invisible, which is the "
                . "failure mode Gate F's migrations describe and whose usual remedy -- comparing "
                . "against a measured production structure -- is unavailable here, because these "
                . "tables are not in the production dump either."
            );
        }
    }

    /** EVERY COLUMN THE VENDORED FILE DECLARES IS DECLARED BY THE HOST FILE TOO. */
    public function test_the_host_migrations_declare_the_same_columns(): void
    {
        foreach (self::SUBSTRATE as $vendored => $spec) {
            $vendoredSource = $this->read($vendored);
            $hostSource = $this->read($spec['host']);

            foreach ($spec['columns'] as $column) {
                $this->assertStringContainsString(
                    "'" . $column . "'",
                    $vendoredSource,
                    "premise: the vendored file does not name [{$column}], so this map is stale "
                    . 'rather than the host file being wrong'
                );

                $this->assertStringContainsString(
                    "'" . $column . "'",
                    $hostSource,
                    "[{$spec['host']}] does not declare [{$column}], which the vendored migration "
                    . 'creates. A host table narrower than the module\'s is a write that fails only '
                    . 'where the module is installed.'
                );
            }
        }
    }

    /**
     * THE ONE DELIBERATE DIFFERENCE, ASSERTED IN BOTH DIRECTIONS.
     *
     * Both halves, because either can rot: if upstream drops its backfill the host's docblock stops
     * describing a real difference, and if somebody copies the backfill into the host migration a
     * data write enters a migration whose production counterpart nobody has approved.
     */
    public function test_the_host_migration_does_not_backfill_a_random_code(): void
    {
        $vendored = 'packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033433_add_affiliate_code_to_customers_table.php';
        $host = self::SUBSTRATE[$vendored]['host'];

        $this->assertStringContainsString(
            'rand(100000, 999999)',
            $this->read($vendored),
            'premise: the vendored migration no longer backfills a random code, so the host '
            . "migration's docblock describes a difference that no longer exists"
        );

        /*
         * COMMENT-STRIPPED, AND THE FIRST VERSION OF THIS CASE FAILED WITHOUT IT -- on the host
         * migration's own docblock, which quotes `rand(100000, 999999)` while explaining why it is
         * NOT copied. That is the census-reads-comments trap `CLAUDE.md` records eight times over,
         * arriving in the paragraph that was written to avoid it: prose describing a defect is
         * evidence that somebody understood it, not evidence that it is in the code.
         */
        $hostSource = $this->sourceWithoutComments($host);

        foreach (['rand(', 'mt_rand(', 'random_int(', '->update(', 'DB::table'] as $write) {
            $this->assertStringNotContainsString(
                $write,
                $hostSource,
                "[{$host}] contains [{$write}]. It must add COLUMNS and write no rows: `J37` "
                . 'authorises development and test migrations, and a loop that writes a row per '
                . 'customer is the kind of thing that must not run in an environment whose '
                . 'production counterpart nobody has approved. A minted code is also a referral '
                . 'identity attached to people before any merchant has switched a programme on.'
            );
        }
    }

    /**
     * NO HOST MIGRATION DROPS A TABLE OR A COLUMN IT DOES NOT OWN.
     *
     * Gate F paid for this once: two drafts dropped a column *because* it existed and a rollback
     * destroyed 45 `cost_price` values. Here it is one column worse — `commission_amount` is money
     * owed to a person — and the table may have been created by the VENDORED migration, so a host
     * `down()` would be deleting a merchant's configured referral rule on a rollback that was about
     * something else entirely.
     */
    public function test_no_host_migration_drops_anything(): void
    {
        foreach (self::SUBSTRATE as $spec) {
            // Comment-stripped for the reason the case above records: these docblocks explain at
            // length why they drop nothing, and the explanation names the thing being searched for.
            $source = $this->sourceWithoutComments($spec['host']);

            foreach (['dropIfExists', 'dropColumn', 'drop(', 'truncate'] as $destructive) {
                $this->assertStringNotContainsString(
                    $destructive,
                    $source,
                    "[{$spec['host']}] contains [{$destructive}]. Every `down()` here is a "
                    . 'documented no-op: these tables and columns are vendored-owned, and '
                    . '`customers.commission_amount` is a referrer\'s earned balance.'
                );
            }
        }
    }
}
