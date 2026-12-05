#!/usr/bin/env php
<?php

/**
 * IS THE VERBATIM COPY STILL VERBATIM? `J66` OPTION D — the credential-free half.
 * =================================================================================================
 *
 * `manifests/flutter-response-keys-read.json` is a **verbatim** copy of the `response_keys_read`
 * block the Flutter repository publishes, with no key list in the generator or the consuming test —
 * deliberately, because the authority lives in the other repository. Its own
 * `_staleness_direction` field says:
 *
 *     UNSAFE. This records what the client READS, so an out-of-date copy leaves a newly-read key
 *     unprotected and nothing in this repository can detect that. The sibling endpoint manifest
 *     went stale by three endpoints exactly this way.
 *
 * **"Nothing in this repository can detect that" is what this script changes, and only partly.**
 * `J66` measured that a CI step here cannot reach the sibling: `secrets.GITHUB_TOKEN` is scoped to
 * the repository running the workflow, all 11 `actions/checkout` uses across the three workflows
 * carry no `repository:` key, and the sibling's own CI is `contents: read` with zero references
 * back. Reaching it needs a PAT, an App token or a deploy key — a credential decision that is the
 * owner's. This script is the arrangement that needs **none**: it compares against a sibling
 * **checkout on disk**, which every developer and this container already have.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHAT IT CANNOT CATCH — THREE THINGS, AND THE MIDDLE ONE IS THE TRAP
 * ------------------------------------------------------------------------------------------------
 *
 * Stated in the tool and not only in a document, because the Flutter lane put the
 * regenerate-on-publish obligation into the block's own comment for the same reason: the person
 * who needs the limit is the one running the thing.
 *
 *  1. **DRIFT AT THE MOMENT A PULL REQUEST OPENS.** CI has one repository, so this cannot run
 *     there. It is a gate somebody chooses to run. That is the whole of what option A or B would
 *     add, and neither is foreclosed — a credentialed job would *wrap* this comparison rather than
 *     replace it.
 *
 *  2. **WHETHER THE SIBLING'S BLOCK IS ITSELF CORRECT.** This answers "does the copy match the
 *     source", NOT "does the app really read those keys". A green run here with a wrong block on
 *     the Flutter side is green and wrong. That authority is
 *     `StoreSyria_app98/test/contract/endpoint_contract_test.dart`, and **a reader who takes a
 *     green run as "the contract is satisfied" has read this instrument as answering a wider
 *     question than it does.** The Flutter lane found the same shape in its own symmetry test this
 *     week: `'Add Tax'` is absent from BOTH language maps, so the symmetry check cannot see it,
 *     because a key missing from both sides is symmetric.
 *
 *  3. **WHETHER THE SERVER RETURNS THEM.** That is `ShippedClientResponseKeysContractTest`, which
 *     is where this manifest is consumed. This script says nothing about any route.
 *
 * ------------------------------------------------------------------------------------------------
 *  TWO DESIGN DECISIONS THAT ARE NOT PREFERENCES
 * ------------------------------------------------------------------------------------------------
 *
 * **IT COMPARES THE `response_keys_read` BLOCK ALONE, NOT THE FILE.** `_generated_at` and
 * `_source_commit` change on **every** regeneration, so a `git diff --exit-code` over the whole
 * artifact would be red on every run and ignored within a week. `J66` also measured that the
 * recorded `_source_commit` is **already behind** the sibling's HEAD while the content is
 * identical — so a check keyed on the commit pointer would be red today on a correct copy.
 *
 * **IT DOES NOT RUN THE GENERATOR.** The obvious implementation is "regenerate and diff", and it
 * is wrong here: `generate-flutter-response-keys-read.php` **writes the manifest**. A verifier that
 * mutates the artifact it is checking cannot be run on a dirty tree, cannot be run twice for the
 * same answer, and would turn a read-only question into a tracked-file change. So the source block
 * is read directly and the shape validation the generator performs is repeated — a small
 * duplication, taken knowingly, because the alternative is a tool with a side effect.
 *
 * ------------------------------------------------------------------------------------------------
 *  PRECONDITIONS, AND IT FAILS LOUDLY WITHOUT THEM
 * ------------------------------------------------------------------------------------------------
 *
 * It needs a `StoreSyria_app98` checkout. **Absent one it exits NON-ZERO and says so rather than
 * passing having compared nothing** — this project's first-named failure mode, and two instruments
 * fell into it on 2026-12-01 alone. There is no "skip" outcome here: a sweep that cannot see its
 * subject reports that, never a clean bill of health.
 *
 * ------------------------------------------------------------------------------------------------
 *  MUTATION-PROVED IN SIX DIRECTIONS, 2026-12-01 — including that an identical pair exits 0
 * ------------------------------------------------------------------------------------------------
 *
 * Each driven by editing the SIBLING's block, then restoring it and proving the restore with a
 * SHA-256 (the sibling is another checkout; leaving it modified would be worse than the drift this
 * script looks for). `git status` on it is clean.
 *
 *   identical pair                              -> **exit 0**, "NO KEY DIFFERS". This is the one
 *                                                  that stops it being a scan that flags
 *                                                  everything, and it is why it is listed first.
 *   `fulfilment_packed_at` removed from
 *   `vieworder`                                 -> exit 1, "KEY REMOVED by the client, still
 *                                                  asserted here: `vieworder` ->
 *                                                  `fulfilment_packed_at`"
 *   `fulfilment_delivered_at` added             -> exit 1, "KEY ADDED by the client, UNPROTECTED
 *                                                  here" — the unsafe direction, named as such
 *   a whole endpoint `productlist` added        -> exit 1, "ENDPOINT ADDED in the sibling and
 *                                                  absent from the copy"
 *   `vieworder`'s keys REVERSED, same set       -> exit 1, and told apart: "NO KEY DIFFERS"
 *                                                  **plus** "ORDER ONLY — no longer VERBATIM"
 *   no sibling checkout / a checkout with no
 *   source file                                 -> exit 1, "PRECONDITION NOT MET", and it says it
 *                                                  has NOT compared anything
 *
 * **A SEVENTH ATTEMPT WAS A BAD MUTATION, NOT A BUG, AND IS RECORDED BECAUSE IT LOOKED LIKE ONE.**
 * The first "key removed" mutation popped the ONLY key from `orderlist`, leaving the endpoint with
 * an empty list — which the shape validation above refuses, so the run reported a precondition
 * failure instead of a key difference. The script was right and the mutation was wrong: a
 * one-key endpoint cannot demonstrate a key *removal*. Re-pointed at `vieworder`, which has four.
 *
 * **AND THE SIBLING'S HEAD MOVED TWICE DURING THIS WORK WHILE THE CONTENT STAYED IDENTICAL**
 * (`7025ef10` -> `8c743577`), with `_source_commit` still recording `f5dbcea8`. That is `J66`'s
 * commit-pointer finding re-confirming itself live: a check keyed on the pointer would have gone
 * red twice in one session on a copy that was correct throughout.
 *
 * usage:  tests/Support/ApiContract/bin/verify-flutter-response-keys-copy.php [/path/to/StoreSyria_app98]
 *
 * exit:   0 the copy is verbatim · 1 it is not, or a precondition is missing
 */

$manifest = dirname(__DIR__) . '/manifests/flutter-response-keys-read.json';
$repo = $argv[1] ?? '/home/user/StoreSyria_app98';
$source = $repo . '/test/contract/client-endpoints.json';

echo "IS THE VERBATIM COPY STILL VERBATIM? (J66 option D — no credential)\n";
echo str_repeat('=', 86) . "\n\n";

/** Exit non-zero with a precondition message. Never returns. */
function refuse(string $why): never
{
    fwrite(STDERR, "PRECONDITION NOT MET: {$why}\n\n"
        . "  This script compares the committed copy against a StoreSyria_app98 CHECKOUT.\n"
        . "  It has NOT compared anything, and it is exiting non-zero rather than passing:\n"
        . "  a sweep that cannot see its subject must say so, never report a clean result.\n\n"
        . "  usage: tests/Support/ApiContract/bin/verify-flutter-response-keys-copy.php "
        . "[/path/to/StoreSyria_app98]\n");

    exit(1);
}

if (! is_file($manifest)) {
    refuse("the committed manifest is missing at {$manifest}.");
}

if (! is_dir($repo)) {
    refuse("no StoreSyria_app98 checkout at {$repo}.");
}

if (! is_file($source)) {
    refuse("the sibling checkout at {$repo} has no test/contract/client-endpoints.json.");
}

$committed = json_decode((string) file_get_contents($manifest), true);

if (! is_array($committed) || ! array_key_exists('response_keys_read', $committed)) {
    refuse("{$manifest} is not readable JSON carrying a `response_keys_read` block.");
}

$published = json_decode((string) file_get_contents($source), true);

if (! is_array($published)) {
    refuse("{$source} is not readable JSON.");
}

if (! array_key_exists('response_keys_read', $published)) {
    refuse("{$source} carries no `response_keys_read` block.\n"
        . "  That block is what this artifact exists to copy. If the Flutter side has renamed or\n"
        . "  removed it, DO NOT invent the keys here: find out what replaced it. A hand-written\n"
        . "  list in this repository could never be checked against the app that reads them.");
}

$ours = $committed['response_keys_read'];
$theirs = $published['response_keys_read'];

/*
 * THE SAME SHAPE VALIDATION THE GENERATOR PERFORMS, repeated rather than reused because reusing it
 * would mean running the generator, which writes the manifest. An endpoint whose value is not a
 * non-empty list of non-empty strings would make the consuming test assert nothing for that
 * endpoint and say it had, so it is refused here too.
 */
foreach (['committed copy' => $ours, 'sibling source' => $theirs] as $label => $block) {
    if (! is_array($block) || $block === []) {
        refuse("the {$label}'s `response_keys_read` is empty or is not an object.");
    }

    foreach ($block as $endpoint => $fields) {
        if (! is_string($endpoint) || trim($endpoint) === '') {
            refuse("the {$label} has an endpoint whose name is not a string.");
        }

        if (! is_array($fields) || $fields === []) {
            refuse("the {$label}'s `{$endpoint}` lists no keys.");
        }

        foreach ($fields as $field) {
            if (! is_string($field) || trim($field) === '') {
                refuse("the {$label}'s `{$endpoint}` holds a key that is not a string.");
            }
        }
    }
}

$commit = trim((string) @shell_exec('cd ' . escapeshellarg($repo) . ' && git rev-parse HEAD 2>/dev/null'));

echo "committed copy : {$manifest}\n";
echo "sibling source : {$source}\n";
echo "sibling HEAD   : " . ($commit === '' ? '(not a git checkout)' : $commit) . "\n";
echo "recorded commit: " . ($committed['_source_commit'] ?? '(none)') . "\n";
echo "generated at   : " . ($committed['_generated_at'] ?? '(none)') . "\n";
echo "endpoints      : " . count($ours) . " here, " . count($theirs) . " there\n\n";

// =================================================================================================
// THE COMPARISON — endpoint by endpoint, key by key, and every difference named
// =================================================================================================

$findings = [];

$hereEndpoints = array_keys($ours);
$thereEndpoints = array_keys($theirs);

foreach (array_diff($thereEndpoints, $hereEndpoints) as $endpoint) {
    $findings[] = sprintf('ENDPOINT ADDED in the sibling and absent from the copy: `%s` (%s)',
        $endpoint, implode(', ', $theirs[$endpoint]));
}

foreach (array_diff($hereEndpoints, $thereEndpoints) as $endpoint) {
    $findings[] = sprintf('ENDPOINT REMOVED in the sibling but still in the copy: `%s` (%s)',
        $endpoint, implode(', ', $ours[$endpoint]));
}

$orderOnly = [];

foreach (array_intersect($hereEndpoints, $thereEndpoints) as $endpoint) {
    $here = $ours[$endpoint];
    $there = $theirs[$endpoint];

    $added = array_values(array_diff($there, $here));
    $removed = array_values(array_diff($here, $there));

    foreach ($added as $key) {
        /*
         * THE UNSAFE DIRECTION, AND WHY IT IS NAMED THAT WAY. A key the client has STARTED reading
         * and the copy does not carry is a field no test in this repository protects, so the server
         * may drop it with everything green and blank a tile on an installed phone.
         */
        $findings[] = sprintf('KEY ADDED by the client, UNPROTECTED here: `%s` -> `%s`', $endpoint, $key);
    }

    foreach ($removed as $key) {
        $findings[] = sprintf('KEY REMOVED by the client, still asserted here: `%s` -> `%s`', $endpoint, $key);
    }

    /*
     * EQUAL AS SETS BUT NOT AS LISTS. Not a contract change -- the consuming test asserts presence,
     * not order -- but the artifact calls itself VERBATIM, so an order change means it is no longer
     * a verbatim copy and regenerating it will produce a real diff. Reported separately so it
     * cannot be mistaken for a key change, and so it cannot be ignored either.
     */
    if ($added === [] && $removed === [] && $here !== $there) {
        $orderOnly[] = $endpoint;
    }
}

if ($findings === []) {
    echo "NO KEY DIFFERS. The copy carries exactly the keys the sibling publishes.\n";
} else {
    printf("%d DIFFERENCE(S):\n\n", count($findings));

    foreach ($findings as $finding) {
        echo "  {$finding}\n";
    }

    echo "\n  Regenerate with:\n"
        . "    php tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php "
        . escapeshellarg($repo) . "\n"
        . "  and read what the regenerated block changed before committing it. A key ADDED by the\n"
        . "  client is the unsafe direction: until the copy carries it, nothing here protects it.\n";
}

if ($orderOnly !== []) {
    echo "\nORDER ONLY — no key differs, but the copy is no longer VERBATIM for:\n";

    foreach ($orderOnly as $endpoint) {
        echo "  `{$endpoint}`\n";
    }

    echo "  Not a contract change. Regenerating will still produce a diff, so do it.\n";
}

echo "\n" . str_repeat('-', 86) . "\n";
echo "WHAT THIS DOES NOT ANSWER, so a green run is not read as more than it is:\n";
echo "  1. drift at the moment a pull request opens — CI has one repository, so this cannot run\n";
echo "     there. It is a gate somebody chooses to run.\n";
echo "  2. whether the SIBLING's block is correct. This compares the copy to the source; whether\n";
echo "     the app really reads those keys is endpoint_contract_test.dart's question, in the other\n";
echo "     repository. A green run here with a wrong block there is green and wrong.\n";
echo "  3. whether the SERVER returns them. That is ShippedClientResponseKeysContractTest.\n";

$ok = $findings === [] && $orderOnly === [];

exit($ok ? 0 : 1);
