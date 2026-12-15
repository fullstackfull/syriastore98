<?php

namespace App\Support\Channels;

/**
 * `P04-CH-01` OBLIGATION 2 — WHAT A SYNC OUTCOME MEANS, AND WHAT THE MERCHANT IS TOLD.
 * =================================================================================================
 *
 * §04-G's second bullet asks for sync to be «محكومة» — GOVERNED. A governed process whose failure
 * nobody can read is the silent failure the word rules out, and `ChannelOutboundSync` stops one step
 * short of a merchant: its answer is an `outcome` constant and a `missing` sentence written in
 * English for an operator reading a log line. This class is the translation layer between the two,
 * and it holds the two decisions a screen needs and the engine deliberately does not make.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * DECISION 1 — WHICH OUTCOMES ARE A **FAILURE** AND WHICH ARE A **REFUSAL**
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Not cosmetic: it is the difference between *"press it again"* and *"change something first"*, and
 * a merchant who cannot tell them apart either gives up on a working channel or presses a button
 * forever at a channel that will never accept it.
 *
 *   **FAILED** — the push reached the outside world and did not land. Exactly one outcome:
 *   {@see ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED}. Pressing again is a reasonable thing
 *   to do, because nothing in this platform's own configuration is wrong.
 *
 *   **REFUSED** — the push never left, because a precondition this platform can see is not met: the
 *   channel is not ready, the product is not published to it, the channel owns its own catalogue,
 *   no write client exists, no credential exists. Pressing again changes nothing, and the sentence
 *   names the thing to change.
 *
 * THERE IS NO `pending` AND NO `in_progress`. The push is synchronous and one attempt (`J291`), so
 * a third state could only ever be a row nobody ever cleaned up — and "it has been pending for six
 * days" is the shape of a state machine that lies. Recorded because the absence is a choice.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * DECISION 2 — THE SENTENCE IS A TRANSLATION **KEY**, RESOLVED AT RENDER TIME
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `channel_sync_states.outcome` stores the engine's constant and never a sentence. A stored sentence
 * is a sentence in ONE language, and this product ships in two: a row written while the merchant's
 * session was English would read English forever, including on the Arabic screen, which is the
 * defect this shape exists to prevent. {@see sentenceFor()} is therefore called by the view, not by
 * the writer, and `ChannelSyncLedgerTest` asserts that the two directions differ for the same row.
 *
 * **AND THE ENGINE'S `missing` FIELD IS NOT SHOWN TO THE MERCHANT.** It is stored in `detail` for an
 * operator, because it names the exact setting — *"a `shopify_access_token` setting for this store,
 * with the `write_products` scope"* — which is precise, English, and in the vocabulary of somebody
 * who reads this repository. The merchant gets a sentence in their own language that says what to
 * do. Both are kept; neither is dropped.
 *
 * **NO CREDENTIAL VALUE IS EVER IN EITHER OF THEM.** `ChannelOutboundSync`'s header states that the
 * token is handed to the transport and never logged; `missing` names WHAT is absent and never a
 * value, which is what makes it safe to store and show an operator.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE MAP IS TOTAL OVER THE ENGINE'S VOCABULARY, AND A TEST ASSERTS THAT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * A `match` with a `default` arm would silently absorb a new outcome into whichever bucket the arm
 * names — which is this project's standing census lesson in executable form: *"a list of dangerous
 * spellings is always short by the one nobody thought of"*. So {@see OUTCOMES} enumerates the SAFE
 * set explicitly, `ChannelSyncLedgerTest::test_every_engine_outcome_has_a_state_and_a_sentence`
 * drives it against every `ChannelOutboundSync` constant found by reflection, and an outcome the
 * map does not know is answered {@see UNRECOGNISED} — named as an absence rather than guessed at,
 * the same rule `Order::orderSourceLabel()` applies to an unrecorded source.
 */
final class ChannelSyncReason
{
    /** The product is in step with the channel: the provider accepted the write. */
    public const SYNCED = 'synced';

    /** It left this platform and did not land. Pressing again is reasonable. */
    public const FAILED = 'failed';

    /** It never left. Something has to change first, and the sentence names it. */
    public const REFUSED = 'refused';

    /**
     * An outcome this map does not know — a reading, never a stored state.
     *
     * Reachable only from a row written by a future engine outcome that nobody classified here.
     * It is NOT in {@see STATES} for the same reason `Order::SOURCES` has no `unknown`: giving an
     * absence a storable name lets it be compared and filtered as though somebody had established
     * it.
     */
    public const UNRECOGNISED = 'unrecognised';

    /** The states a row may hold. `never attempted` is the ABSENCE of a row. */
    public const STATES = [self::SYNCED, self::FAILED, self::REFUSED];

    /**
     * Every outcome `ChannelOutboundSync` can answer → its state and its merchant sentence key.
     *
     * The keys are English sentences used verbatim as translation keys, which is this project's
     * convention (`resources/lang/en.json` maps each to itself and `ar.json` carries the Arabic).
     * Each one says WHAT HAPPENED and WHAT TO DO, because a refusal a merchant cannot act on is a
     * refusal that will be reported as a bug.
     *
     * @var array<string, array{state: string, sentence: string}>
     */
    public const OUTCOMES = [
        ChannelOutboundSync::PUSHED => [
            'state' => self::SYNCED,
            'sentence' => 'This product is in step with the channel.',
        ],
        ChannelOutboundSync::REFUSED_PROVIDER_CALL_FAILED => [
            'state' => self::FAILED,
            'sentence' => 'The channel was reached but did not accept the update. Nothing on your side is wrong — try again, and tell us if it keeps failing.',
        ],
        ChannelOutboundSync::REFUSED_UNAVAILABLE => [
            'state' => self::REFUSED,
            'sentence' => 'Sales channels are not installed in this environment, so nothing was sent.',
        ],
        ChannelOutboundSync::REFUSED_UNREGISTERED_CHANNEL => [
            'state' => self::REFUSED,
            'sentence' => 'This channel is no longer registered for your store, so nothing was sent.',
        ],
        ChannelOutboundSync::REFUSED_CHANNEL_NOT_READY => [
            'state' => self::REFUSED,
            'sentence' => 'This channel is switched off or not marked ready, so nothing was sent. Mark it ready once you have checked the connection works.',
        ],
        ChannelOutboundSync::REFUSED_NOT_PUBLISHED => [
            'state' => self::REFUSED,
            'sentence' => 'This product is not published to this channel, so nothing was sent. Publish it on the channel rules screen first.',
        ],
        ChannelOutboundSync::REFUSED_PLATFORM_DOES_NOT_OWN_IT => [
            'state' => self::REFUSED,
            'sentence' => 'This channel keeps its own prices and stock, so your figures were not sent. Change the data owner to this platform if you want to publish yours.',
        ],
        ChannelOutboundSync::REFUSED_NO_PROVIDER_WRITE => [
            'state' => self::REFUSED,
            'sentence' => 'This platform cannot write to that channel yet, so nothing was sent. Keep managing that channel from its own dashboard for now.',
        ],
        ChannelOutboundSync::REFUSED_NO_CREDENTIAL => [
            'state' => self::REFUSED,
            'sentence' => 'This channel has no connection key saved for your store, so nothing was sent. Connect the channel first.',
        ],
    ];

    /**
     * The state an outcome belongs to, or {@see UNRECOGNISED}.
     *
     * NO `default` ARM THAT GUESSES. An outcome nobody classified is named as unclassified, so a
     * screen shows "we do not know" instead of confidently showing "refused" — and the test that
     * drives the whole engine vocabulary turns red, which is how the omission gets fixed.
     */
    public static function stateFor(string $outcome): string
    {
        return self::OUTCOMES[trim($outcome)]['state'] ?? self::UNRECOGNISED;
    }

    /**
     * The merchant's own sentence, translated into the session's language.
     *
     * Called from the VIEW. See the header: a sentence resolved at write time would be stored in
     * whichever language the writing session happened to use.
     */
    public static function sentenceFor(string $outcome): string
    {
        $key = self::OUTCOMES[trim($outcome)]['sentence'] ?? null;

        return $key === null
            ? __('This channel answered in a way this platform does not recognise yet. Nothing was changed on your store.')
            : __($key);
    }

    /** Whether a merchant pressing the button again could plausibly change the answer. */
    public static function isWorthRetrying(string $outcome): bool
    {
        return self::stateFor($outcome) === self::FAILED;
    }
}
