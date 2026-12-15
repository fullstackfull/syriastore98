<?php

namespace Tests\Feature\Support;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J30` — THE MEASUREMENT. "MEASURE FIRST, THEN ENFORCE", AND THIS IS THE FIRST HALF OF THAT.
 * =================================================================================================
 *
 * The owner's answer requires a number before enforcement is decided, and the point that made the
 * answer possible is that enforcement being off is **not silent**: every ungranted support login
 * already writes a `support_access_ungranted` row, so the size of the gap is countable before it is
 * enforced. Nobody had that count, because nothing read those rows.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THING THIS TEST IS REALLY FOR: THE REPORT READS THE COLUMN THAT IS ACTUALLY POPULATED
 * -------------------------------------------------------------------------------------------------
 *
 * `audit_logs.store_id` IS NULL ON EVERY `support_access_ungranted` ROW, and a report that grouped
 * by it would print "0 stores affected" beside a non-zero count — a measurement that silently
 * stopped measuring, which reads exactly like a result. The reason is `AuditAttribution::storeFor()`:
 * the subject of an ungranted row is the target `User` (there is no grant to be the subject — that
 * is the whole fact being recorded), a `User` carries no `store_id`, and the actor is the platform
 * OPERATOR, for whom the attribution deliberately answers null rather than the fabricated store 1.
 * The store ids live in `new_values.stores`, written by the door.
 *
 * So `test_the_premise_an_ungranted_row_carries_no_store_id_and_names_its_stores_in_new_values`
 * asserts both halves of that before anything reads the report, and it is the premise the whole
 * command depends on.
 *
 * -------------------------------------------------------------------------------------------------
 *  AND IT MUST CHANGE NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's answer authorises a report, not a behaviour change: *"It reports; it must not change
 * what any gate decides."* So the command is driven over a populated trail and the trail, the
 * grants and the config are asserted byte-identical afterwards.
 */
class SupportAccessGapReportTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => 'Gap Merchant ' . bin2hex(random_bytes(4)),
            'email' => 'gap-merchant-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);

        $store = Store::create([
            'name' => 'Gap Store ' . bin2hex(random_bytes(3)),
            'email' => 'gap-store-' . bin2hex(random_bytes(5)) . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'gap-store-' . bin2hex(random_bytes(5)),
            'created_by' => $merchant->id,
            'is_active' => 1,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function operator(string $label = 'A'): User
    {
        return $this->makePlatformAdmin([
            'name' => 'Gap Operator ' . $label . ' ' . bin2hex(random_bytes(4)),
            'email' => 'gap-operator-' . bin2hex(random_bytes(5)) . '@example.test',
        ]);
    }

    /**
     * An ungranted access, written exactly the way the real door writes one.
     *
     * NOT A HAND-BUILT ROW. `StoreController::LoginWithAdmin()` calls
     * `SupportAccessAudit::recordUngranted()` with the target user as the subject and the store ids
     * in the details, and a fixture that assembled the row itself would be measuring a shape the
     * product does not write — which is how a report passes against a trail it cannot read.
     */
    private function recordUngranted(User $operator, User $merchant, array $storeIds, ?Carbon $at = null): void
    {
        SupportAccessAudit::recordUngranted(
            SupportAccessAudit::UNGRANTED,
            $merchant,
            $operator,
            ['stores' => $storeIds, 'scope' => 'full', 'door' => 'impersonation']
        );

        if ($at !== null) {
            // The row's own timestamp, so a period filter has something to filter.
            DB::table('audit_logs')
                ->where('id', DB::table('audit_logs')->max('id'))
                ->update(['created_at' => $at->toDateTimeString()]);
        }
    }

    /**
     * The report's own figures, decoded.
     *
     * `--json` EXISTS SO THE TEST ASSERTS THE FIGURES RATHER THAN THE WORDING. An assertion on
     * printed prose breaks when a label is reworded and, worse, passes when a number is wrong but
     * the label is right. The human table is asserted separately, by `expectsOutputToContain`, and
     * only for the two words a reader needs to find.
     */
    private function reportJson(array $options = []): array
    {
        /*
         * `Artisan::call()` RATHER THAN `$this->artisan()`, AND THAT IS NOT A STYLE CHOICE.
         * `PendingCommand` buffers into its own output and `Artisan::output()` came back EMPTY
         * after it, so `json_decode` returned null and every figure assertion failed with "not
         * valid JSON" against a command that was printing correctly. The kernel's own `call()`
         * populates `output()`.
         */
        $exit = \Illuminate\Support\Facades\Artisan::call('support:access-gap', $options + ['--json' => true]);

        $this->assertSame(0, $exit, 'the report exited non-zero');

        $decoded = json_decode(\Illuminate\Support\Facades\Artisan::output(), true);

        $this->assertIsArray($decoded, 'the --json output is not valid JSON');

        return $decoded;
    }

    // ---------------------------------------------------------------------------------------------
    //  THE PREMISE
    // ---------------------------------------------------------------------------------------------

    public function test_the_premise_an_ungranted_row_carries_no_store_id_and_names_its_stores_in_new_values(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $this->recordUngranted($operator, $merchant, [(int) $store->id]);

        $row = DB::table('audit_logs')->where('action', SupportAccessAudit::UNGRANTED)->first();

        $this->assertNotNull($row);

        $this->assertNull(
            $row->store_id,
            'if this is ever non-null, the report may group by it — but today AuditAttribution gives '
            . 'the operator null rather than the fabricated store 1, and a User carries no store_id'
        );

        $this->assertSame(
            [(int) $store->id],
            json_decode((string) $row->new_values, true)['stores'],
            'the store ids live in new_values.stores; a report that read store_id would print zero '
            . 'stores beside a non-zero count'
        );

        $this->assertSame((int) $operator->id, (int) $row->user_id, 'the acting operator is attributed');
        $this->assertSame((int) $merchant->id, (int) $row->subject_id);
    }

    // ---------------------------------------------------------------------------------------------
    //  THE NUMBER
    // ---------------------------------------------------------------------------------------------

    public function test_it_counts_the_ungranted_rows_in_the_period_and_names_the_distinct_parties(): void
    {
        $operatorA = $this->operator('A');
        $operatorB = $this->operator('B');
        [$one, $storeOne] = $this->merchantWithStore();
        [$two, $storeTwo] = $this->merchantWithStore();

        // Three inside a 30-day window: two merchants, two operators.
        $this->recordUngranted($operatorA, $one, [(int) $storeOne->id], now()->subDays(2));
        $this->recordUngranted($operatorA, $two, [(int) $storeTwo->id], now()->subDays(5));
        $this->recordUngranted($operatorB, $one, [(int) $storeOne->id], now()->subDays(29));

        // And one OUTSIDE it, which must not be counted.
        $this->recordUngranted($operatorB, $two, [(int) $storeTwo->id], now()->subDays(80));

        $this->artisan('support:access-gap', ['--days' => 30])
            ->expectsOutputToContain('support_access_ungranted')
            ->assertExitCode(0);

        $json = $this->reportJson(['--days' => 30]);

        $this->assertSame(3, $json['ungranted']['rows'], 'the row outside the period was counted');
        $this->assertSame(2, $json['ungranted']['distinct_merchants']);
        $this->assertSame(2, $json['ungranted']['distinct_operators']);
        $this->assertSame(2, $json['ungranted']['distinct_stores']);
        $this->assertSame(['impersonation' => 3], $json['ungranted']['by_door']);
    }

    /** With an empty trail the report says zero rather than failing or printing nothing. */
    public function test_an_empty_trail_reports_zero(): void
    {
        $json = $this->reportJson(['--days' => 30]);

        $this->assertSame(0, $json['ungranted']['rows']);
        $this->assertSame(0, $json['ungranted']['distinct_merchants']);
        $this->assertSame([], $json['ungranted']['by_door']);
    }

    /**
     * THE COUNTERPART COUNTS ARE IN THE SAME REPORT, because the gap alone is not interpretable.
     *
     * "Twelve ungranted logins" means something different beside four consents than beside none —
     * the first says the consent screen is being used and support sometimes goes around it, the
     * second says nobody has consented to anything yet. The owner is choosing whether to enforce,
     * and enforcing against the first is a different decision from enforcing against the second.
     */
    public function test_it_reports_the_counterpart_actions_in_the_same_period(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $grant = SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'Investigating a reported checkout failure',
            60
        );

        SupportAccessGrants::consent($grant, $merchant);
        SupportAccessGrants::recordUse($grant->fresh(), $operator, ['door' => 'impersonation']);
        $this->recordUngranted($operator, $merchant, [(int) $store->id]);

        $json = $this->reportJson(['--days' => 30]);

        $this->assertSame(1, $json['ungranted']['rows']);
        $this->assertSame(1, $json['comparison'][SupportAccessAudit::REQUESTED]);
        $this->assertSame(1, $json['comparison'][SupportAccessAudit::CONSENTED]);
        $this->assertSame(1, $json['comparison'][SupportAccessAudit::USED]);
        $this->assertSame(
            0,
            $json['comparison'][SupportAccessAudit::REFUSED],
            'with enforcement off there can be no refusal, which is why the report prints the mode'
        );
    }

    /** The report states which enforcement mode produced the number. */
    public function test_it_states_the_enforcement_mode_the_number_was_measured_under(): void
    {
        $json = $this->reportJson(['--days' => 30]);

        $this->assertFalse($json['enforced'], 'J30 authorised measuring, not enforcing');

        $this->artisan('support:access-gap', ['--days' => 30])
            ->expectsOutputToContain('enforcement')
            ->assertExitCode(0);
    }

    /** An explicit window, so the owner can ask about a representative period rather than N days. */
    public function test_an_explicit_since_and_until_bound_the_count(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $this->recordUngranted($operator, $merchant, [(int) $store->id], Carbon::parse('2026-03-10 09:00:00'));
        $this->recordUngranted($operator, $merchant, [(int) $store->id], Carbon::parse('2026-04-10 09:00:00'));

        $json = $this->reportJson(['--since' => '2026-03-01', '--until' => '2026-03-31']);

        $this->assertSame(1, $json['ungranted']['rows']);
        $this->assertStringStartsWith('2026-03-01', $json['period']['since']);
        $this->assertStringStartsWith('2026-03-31', $json['period']['until']);
    }

    /** A window with no days in it is refused rather than reported as zero. */
    public function test_an_inverted_window_is_refused(): void
    {
        $this->artisan('support:access-gap', ['--since' => '2026-04-01', '--until' => '2026-03-01'])
            ->assertExitCode(2);
    }

    // ---------------------------------------------------------------------------------------------
    //  IT REPORTS; IT CHANGES NOTHING
    // ---------------------------------------------------------------------------------------------

    public function test_the_report_changes_no_row_and_no_gate(): void
    {
        $operator = $this->operator();
        [$merchant, $store] = $this->merchantWithStore();

        $grant = SupportAccessGrants::request(
            $operator,
            (int) $store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'Investigating a reported checkout failure',
            60
        );

        $this->recordUngranted($operator, $merchant, [(int) $store->id]);

        $auditBefore = DB::table('audit_logs')->orderBy('id')->get()->toJson();
        $grantsBefore = DB::table('support_access_grants')->orderBy('id')->get()->toJson();

        $this->artisan('support:access-gap', ['--days' => 30])->assertExitCode(0);
        $this->artisan('support:access-gap', ['--json' => true])->assertExitCode(0);

        $this->assertSame(
            $auditBefore,
            DB::table('audit_logs')->orderBy('id')->get()->toJson(),
            'the report wrote to the trail it is supposed to read'
        );
        $this->assertSame(
            $grantsBefore,
            DB::table('support_access_grants')->orderBy('id')->get()->toJson(),
            'the report changed a grant'
        );

        $this->assertFalse((bool) config('support_access.enforce'));
        $this->assertNull(DB::table('support_access_grants')->where('id', $grant->id)->value('consented_at'));
    }

    /**
     * AND IT IS READ-ONLY IN ITS CODE, not merely in its effect on these fixtures.
     *
     * A census over the comment-stripped source: a report that gained an `update()` would still
     * pass the assertions above if the fixtures happened not to match its predicate. The safe set
     * is enumerated rather than the dangerous one — CLAUDE.md: a list of dangerous spellings is
     * always short by the one nobody thought of — so every `DB::`/Eloquent verb in the file must be
     * one of the reading ones.
     */
    public function test_the_command_contains_no_write(): void
    {
        $code = $this->sourceWithoutComments('app/Console/Commands/SupportAccessGapReport.php');

        /*
         * `$this->` CALLS ARE EXCLUDED, and that does not open a hole: the methods they name are in
         * THIS file, so any builder verb inside one of them is censused by the same walk. Listing
         * the class's own private method names instead would make the list change every time a
         * method is renamed, which is a list nobody reads.
         */
        preg_match_all('/(?<!\$this)->([a-zA-Z_]+)\(/', $code, $calls);

        $reading = [
            'table', 'where', 'whereIn', 'whereBetween', 'whereNotNull', 'orderBy', 'orderByDesc',
            'select', 'selectRaw', 'count', 'get', 'first', 'value', 'pluck', 'sum', 'max', 'min',
            'distinct', 'limit', 'chunkById', 'each', 'filter', 'map', 'unique', 'values', 'all',
            'toArray', 'keys', 'sort', 'sortKeys', 'option', 'argument', 'line', 'info', 'warn',
            'error', 'newLine', 'components', 'toDateTimeString', 'toDateString', 'copy',
            'startOfDay', 'endOfDay', 'subDays', 'diffInDays', 'isAfter', 'greaterThan', 'format',
            'padEnd', 'padStart', 'toJson', 'has', 'isEmpty', 'isNotEmpty', 'push', 'add',
        ];

        $unknown = array_values(array_unique(array_diff($calls[1], $reading)));
        sort($unknown);

        $this->assertSame(
            [],
            $unknown,
            "This report must only READ. These calls are not on the reading list, so either one of\n"
            . "them writes or the list needs an addition that somebody has looked at:\n  "
            . implode("\n  ", $unknown)
        );
    }
}
