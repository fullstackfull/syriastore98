<?php

namespace Tests\Unit\ApiContract;

use App\Http\Controllers\Api\DashboardController;
use App\Support\Orders\FulfilmentStateMachine;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * `P04-P4-03` — THE SHIPPED APP TRANSCRIBES FIVE OF THIS MACHINE'S TABLES, AND NOTHING HERE
 * COMPARED THEM.
 * =================================================================================================
 *
 * The order payloads carry `delivered_status` and nothing about adjacency, and adding a
 * `permitted_targets` key to a shipped `api/admin` payload is a public API contract change that
 * `CLAUDE.md` §2 puts in the escalate set — `ORD-008` has had that refused once already, on the
 * grounds that `Ord008StagedOrderIsUnchangedForOldClientsContractTest` keeps the payload
 * byte-stable for clients already on merchants' phones. So the shipped Flutter admin app does not
 * ask which moves it may offer: `lib/core/model/order_status_transitions.dart` TRANSCRIBES the
 * rules, and names the five tables it copies.
 *
 * THE APP HAS ITS OWN TEST AND IT CANNOT ANSWER THIS QUESTION. `test/models/order_status_
 * transitions_test.dart` asserts all 81 pairs "against the server's matrix" — but it does not read
 * the server's code; it carries a SECOND hand-written copy in its own `_ServerRules` class. Two
 * transcriptions of one table, in the same repository, written by the same hand. A drift
 * transcribed into both passes there, and `CLAUDE.md`'s rule is flat: *a duplicated figure is only
 * safe if something checks it.*
 *
 * SO THE RATCHET BELONGS HERE, AND THE DIRECTION IS WHY. The tables CHANGE in this repository —
 * `UNWRITABLE_TARGETS` is two days younger than the app's copy of it — in a pull request this CI
 * runs. The app's suite runs elsewhere, on a different cadence, against a checkout that may not
 * have this change in it at all.
 *
 * WHAT A FAILURE MEANS, IN BOTH DIRECTIONS, because they cost different things:
 *
 *   - the server WIDENS a rule and the app does not follow: a legitimate workflow is missing from
 *     the phone. Nothing errors, nobody is told, and the merchant simply cannot do the thing. This
 *     is the direction the web surfaces are held to in terms — *"0 permitted controls lost or
 *     added"* — and it is the one `P04-P4-03` has already paid for twice, on the board and on the
 *     quick-view modal.
 *   - the server NARROWS a rule and the app does not follow: the app draws a control, the merchant
 *     taps it, waits on a round trip, and reads a refusal toast. Cheaper, visible, still wrong.
 *
 * WHAT THIS TEST IS NOT. It does not re-implement `permits()` for the app, and deliberately: the
 * ALGORITHM is separately tested on each side (`FulfilmentStateMachineTest` here,
 * `order_status_transitions_test.dart` there), and a third copy of it in this file would be the
 * very hazard the file exists to close. It compares the DATA, table against table.
 *
 * REGENERATE THE SNAPSHOT, DO NOT HAND-EDIT IT:
 *
 *     php tests/Support/ApiContract/bin/generate-flutter-order-transitions.php /path/to/StoreSyria_app98
 *
 * and when a server table moves on purpose, the Flutter change is part of the same piece of work.
 */
class FlutterOrderTransitionParityTest extends TestCase
{
    private const ARTIFACT = __DIR__ . '/../../Support/ApiContract/manifests/flutter-order-transitions.json';

    private const REGENERATE = 'Regenerate with: php tests/Support/ApiContract/bin/'
        . 'generate-flutter-order-transitions.php /path/to/StoreSyria_app98 — and if the SERVER '
        . 'table is the one that changed, the shipped app needs the same change before this is '
        . 'green, because its screens decide what to draw from its copy.';

    /** @return array<string, mixed> */
    private function artifact(): array
    {
        $this->assertFileExists(self::ARTIFACT,
            'the committed snapshot of the shipped client\'s transition rules is missing, so '
            . 'nothing in CI compares the five duplicated tables');

        $decoded = json_decode((string) file_get_contents(self::ARTIFACT), true);

        $this->assertIsArray($decoded, 'the artifact did not decode');

        return $decoded;
    }

    /** `FULFILMENT_WORD_FOR_STATUS` is private, so the door's own map is read by reflection. */
    private function serverWordForStatus(): array
    {
        $constant = (new ReflectionClass(DashboardController::class))
            ->getConstant('FULFILMENT_WORD_FOR_STATUS');

        $this->assertIsArray($constant,
            'premise: `Api\DashboardController::FULFILMENT_WORD_FOR_STATUS` still exists. It is '
            . 'the integer-to-word map the admin status door applies before asking the machine, '
            . 'and the app transcribes it to know which of its picker ids the machine governs.');

        return $constant;
    }

    // =============================================================================================
    //  PREMISES — both sides really were read
    // =============================================================================================

    public function test_premise_the_artifact_names_its_source_and_the_commit_it_came_from(): void
    {
        $artifact = $this->artifact();

        $this->assertSame(
            'StoreSyria_app98/lib/core/model/order_status_transitions.dart',
            $artifact['_source'] ?? null,
            'the snapshot must say which file it is a snapshot OF. `flutter-endpoints.json` went '
            . 'stale by three endpoints with nothing recording where to look.'
        );

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) ($artifact['_source_commit'] ?? ''),
            'and which commit of the app it was taken from, so a reader can tell a stale snapshot '
            . 'from a current one');
    }

    public function test_premise_the_artifact_holds_five_tables_and_not_an_empty_shell(): void
    {
        $artifact = $this->artifact();

        foreach (['picker_status_ids', 'terminal', 'forward_only', 'unwritable_targets'] as $key) {
            $this->assertIsArray($artifact[$key] ?? null, "premise: the artifact carries `{$key}`");
            $this->assertNotSame([], $artifact[$key], "premise: `{$key}` is not empty — an empty "
                . 'table would satisfy every set comparison below against an empty server one');
        }

        $this->assertCount(9, (array) ($artifact['permitted'] ?? []),
            'premise: the app transcribes a row for each of the nine recognised states');
        $this->assertCount(6, (array) ($artifact['word_for_status'] ?? []),
            'premise: the app transcribes six integer-to-word mappings');
    }

    // =============================================================================================
    //  THE FIVE TABLES
    // =============================================================================================

    public function test_the_permitted_matrix_is_the_servers_matrix_row_for_row(): void
    {
        $client = (array) $this->artifact()['permitted'];
        $server = FulfilmentStateMachine::matrix();

        /* The SET, not the order. `PERMITTED` is declared in reading order (0, 4, 5, 6, 7, 8, then
           1 and the two terminal rows) and the artifact is key-sorted, so comparing the sequences
           would fail on a difference that is not a claim either side makes. */
        $serverStates = array_map('strval', array_keys($server));
        $clientStates = array_map('strval', array_keys($client));

        sort($serverStates);
        sort($clientStates);

        $this->assertSame($serverStates, $clientStates,
            'the app transcribes a different SET of from-states than the machine recognises. '
            . self::REGENERATE
        );

        foreach ($server as $from => $words) {
            $theirs = (array) ($client[(string) $from] ?? $client[$from] ?? null);

            sort($words);
            sort($theirs);

            $this->assertSame($words, $theirs, sprintf(
                'the moves permitted out of delivered_status %d disagree. The server permits [%s]; '
                . 'the shipped app believes [%s]. Words the app is missing are workflows a '
                . 'merchant cannot reach from the phone; extra ones are controls that will be '
                . 'refused after a round trip. %s',
                $from,
                implode(', ', $words),
                implode(', ', $theirs),
                self::REGENERATE
            ));
        }
    }

    public function test_the_three_rule_sets_are_the_servers(): void
    {
        $artifact = $this->artifact();

        $pairs = [
            'terminal' => FulfilmentStateMachine::TERMINAL,
            'forward_only' => FulfilmentStateMachine::FORWARD_ONLY,
            'unwritable_targets' => FulfilmentStateMachine::UNWRITABLE_TARGETS,
        ];

        foreach ($pairs as $key => $server) {
            $theirs = array_map('intval', (array) $artifact[$key]);
            $ours = $server;

            sort($theirs);
            sort($ours);

            $this->assertSame($ours, $theirs, sprintf(
                '`%s` disagrees: the server holds [%s], the shipped app [%s]. %s',
                $key,
                implode(', ', $ours),
                implode(', ', $theirs),
                self::REGENERATE
            ));
        }
    }

    public function test_the_integer_to_word_map_is_the_admin_doors_own(): void
    {
        $client = (array) $this->artifact()['word_for_status'];
        $server = $this->serverWordForStatus();

        $normalised = [];

        foreach ($client as $status => $word) {
            $normalised[(int) $status] = $word;
        }

        ksort($normalised);
        ksort($server);

        $this->assertSame($server, $normalised, sprintf(
            'the app maps its picker integers onto different status words than '
            . '`FULFILMENT_WORD_FOR_STATUS` does, so it is asking its own copy of the matrix about '
            . 'a word the door would never send. Server: %s. App: %s. %s',
            json_encode($server),
            json_encode($normalised),
            self::REGENERATE
        ));
    }

    public function test_every_integer_the_app_lets_a_merchant_choose_is_one_this_server_recognises(): void
    {
        $artifact = $this->artifact();
        $picker = array_map('intval', (array) $artifact['picker_status_ids']);

        foreach ($picker as $id) {
            $this->assertNotNull(FulfilmentStateMachine::stateOf($id), sprintf(
                'the app offers delivered_status %d in its picker and this server does not '
                . 'recognise it, so the machine has nothing to say about the move and the door '
                . 'would admit it ungoverned. %s',
                $id,
                self::REGENERATE
            ));
        }

        /* The echo aside, every picker id must be a word the door can map — otherwise the app is
           offering a target the door cannot ask the machine about. 0 is the exception and it is
           the one `UNWRITABLE_TARGETS` exists for: the app still DRAWS Pending as the order's own
           current status, unselectable, which is why it stays in the list. */
        $words = $this->serverWordForStatus();

        foreach ($picker as $id) {
            if ($id === FulfilmentStateMachine::PENDING) {
                $this->assertContains($id, FulfilmentStateMachine::UNWRITABLE_TARGETS,
                    'Pending is in the app\'s picker list and is not an unwritable target, so it '
                    . 'is a real choice the door would act on. If `UNWRITABLE_TARGETS` has changed '
                    . 'deliberately, the app\'s picker list is part of that change.');

                continue;
            }

            $this->assertArrayHasKey($id, $words, sprintf(
                'the app offers delivered_status %d and the admin door maps no status word to it, '
                . 'so `refusalFor()` would answer null for every from-state and the move would be '
                . 'ungoverned. %s',
                $id,
                self::REGENERATE
            ));
        }
    }
}
