<?php

namespace App\Services\Observability;

use App\Support\Logging\SecurityLogLevel;

/**
 * THE READER THAT NEEDS NO ADDRESS. `P01-F7`, the second limb.
 * =================================================================================================
 *
 * WHAT THIS IS FOR. `P01-F7` asks that the security-relevant log lines *"reach a channel an operator
 * reads"*. Three of the four links in that chain were already closed: the lines are enumerated
 * (`docs/security/P01-OBSERVABILITY-INVENTORY.md`, ratcheted against the source), the destination is
 * recorded and asserted against `config/logging.php`, and — since 2026-12-06 — a record provably
 * arrives in that destination, at a level no environment variable can raise above it. The remaining
 * link was the reader: **a warning that reaches a file nobody opens is not an alert.**
 *
 * NOTIFYING somebody needs a destination a human must choose — an address, a webhook, a provider
 * account — and that is owner decision `J42` (thresholds, recipients, response targets, merchant
 * visibility, retention). `PlatformIncidentPolicy::isAlertingConfigured()` returns false and
 * `IncidentStateMachineTest` pins it so alerting cannot be switched on silently, and this class does
 * not change that. **What needs no decision at all is letting the operator SEE the lines without
 * opening a file over SSH.** That is what this reads, and the screen it feeds is deliberately
 * described as a reader rather than an alert: nobody is notified by it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FOUR THINGS THIS CLASS IS CAREFUL ABOUT, EACH FOR A MEASURED REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **NO PATH EVER COMES FROM A REQUEST.** The files are derived from the log channel's own
 *    configured path, and a caller may select among the files THIS CLASS found, by their exact
 *    basename, never by a path. `CLAUDE.md` records request-supplied identifiers as the single most
 *    productive defect shape in this codebase; a log viewer is the worst possible place to repeat
 *    it, because the answer is file contents.
 *
 * 2. **THE TAIL, NOT THE FILE.** The destination now rotates at 30 days, but a single day of
 *    `debug`-level logging on a busy store can be hundreds of megabytes, and `file_get_contents` on
 *    that inside a web request is an out-of-memory 500 — on the operator's own screen, which is the
 *    one place an observability tool must not fall over. Each file is read backwards from its end in
 *    bounded chunks and stops at `TAIL_BYTES`.
 *
 * 3. **IT PARSES ONLY WHAT IT UNDERSTANDS, AND SAYS WHEN IT TRUNCATES.** A Monolog line is
 *    `[Y-m-d H:i:s] env.LEVEL: message {context}`, and anything that does not match that shape is a
 *    continuation — a stack trace, a dump, a multi-line message. Continuations are attached to the
 *    record above them up to `TRACE_LINES` and the record then carries `trace_truncated`, because a
 *    reader who cannot tell a short trace from a cut one will draw conclusions from the cut.
 *
 * 4. **IT IS PLATFORM-GLOBAL BY DESIGN AND THEREFORE OPERATOR-ONLY.** These lines name store ids,
 *    gateways, order ids and customer ids across every tenant; the file is one file. There is no
 *    per-tenant view of it that would be honest, so the surface is gated on `users.type` and the
 *    gate is repeated in the controller as well as on the route.
 */
final class SecurityLogReader
{
    /** How much of each file's tail is read. 2 MiB is ~4,000 ordinary lines. */
    public const TAIL_BYTES = 2097152;

    /** The most records handed to a screen in one read. */
    public const MAX_RECORDS = 300;

    /** Continuation lines kept per record before it is marked truncated. */
    public const TRACE_LINES = 12;

    /** The levels this reader is about: the two the observability inventory uses. */
    public const LEVELS = ['critical', 'warning'];

    /**
     * The log files of the application's own default destination, newest first.
     *
     * DERIVED FROM THE CHANNEL, NOT NAMED. The destination has already moved once (`single` ->
     * `daily`, 2026-12-06) and a hard-coded `laravel.log` would have gone on reading a file nothing
     * writes to — which on a log viewer means an empty screen that looks like a quiet week.
     *
     * @return list<array{name: string, path: string, size: int, modified: int}>
     */
    public function files(): array
    {
        $configured = $this->destinationPath();

        if ($configured === null) {
            return [];
        }

        $directory = dirname($configured);
        $base = basename($configured, '.log');

        $found = [];

        foreach ([$configured, $directory . '/' . $base . '-*.log'] as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                // `is_file` excludes a directory someone named like a log; `realpath` plus the
                // prefix test excludes a symlink pointing out of the log directory.
                $real = realpath($path);

                if ($real === false || ! is_file($real) || ! str_starts_with($real, realpath($directory) . '/')) {
                    continue;
                }

                $found[$real] = [
                    'name' => basename($real),
                    'path' => $real,
                    'size' => (int) filesize($real),
                    'modified' => (int) filemtime($real),
                ];
            }
        }

        // Newest first: the operator's question is almost always "what just happened".
        usort($found, fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);

        return array_values($found);
    }

    /**
     * The security-relevant records, newest first.
     *
     * @param  string|null  $file   a basename from `files()`; null reads the newest files in turn
     * @param  string|null  $level  one of self::LEVELS; null returns both
     * @param  string|null  $search a case-insensitive substring of the message or context
     * @return array{records: list<array<string,mixed>>, scanned: list<string>, truncated: bool}
     */
    public function records(?string $file = null, ?string $level = null, ?string $search = null): array
    {
        $level = $level !== null && in_array(strtolower($level), self::LEVELS, true) ? strtolower($level) : null;
        $search = is_string($search) && trim($search) !== '' ? mb_strtolower(trim($search)) : null;

        $records = [];
        $scanned = [];
        $truncated = false;

        foreach ($this->files() as $candidate) {
            /*
             * A BASENAME IS A SELECTOR, NOT A PATH. The caller's value is compared with the names
             * THIS class produced; it is never concatenated into a path, so `../../etc/passwd`,
             * an absolute path and a symlink all simply fail to match any candidate.
             */
            if ($file !== null && $candidate['name'] !== $file) {
                continue;
            }

            $scanned[] = $candidate['name'];

            foreach ($this->parse($this->tail($candidate['path']), $candidate['name']) as $record) {
                if (! in_array($record['level'], self::LEVELS, true)) {
                    continue;
                }

                if ($level !== null && $record['level'] !== $level) {
                    continue;
                }

                /*
                 * THE SEARCH READS THE RAW CONTEXT AS WELL AS THE PRETTY ONE, and this was a
                 * measured miss rather than belt-and-braces: the displayed context is
                 * pretty-printed, so `{"store_id":7}` is shown as `"store_id": 7` and an operator
                 * pasting the fragment they copied OUT OF THE LOG FILE — the commonest way this
                 * screen is used — matched nothing. A reader that answers "no such event" to a
                 * string that is verbatim in the file is worse than no search at all.
                 */
                $haystack = mb_strtolower(implode(' ', [
                    $record['message'], $record['context'], $record['context_raw'],
                ]));

                if ($search !== null && ! str_contains($haystack, $search)) {
                    continue;
                }

                $records[] = $record;
            }

            if (count($records) >= self::MAX_RECORDS) {
                break;
            }
        }

        // Newest first across files, then capped. Sorting before the cap matters: capping first
        // would hand back the oldest records of the newest file.
        usort($records, fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

        if (count($records) > self::MAX_RECORDS) {
            $records = array_slice($records, 0, self::MAX_RECORDS);
            $truncated = true;
        }

        return ['records' => $records, 'scanned' => $scanned, 'truncated' => $truncated];
    }

    /** Is the destination configured so that these lines can arrive at all? */
    public function destinationAdmitsTheInventory(): bool
    {
        $channel = $this->destinationChannel();

        return $channel !== null
            && SecurityLogLevel::admitsTheInventory(config("logging.channels.{$channel}.level"));
    }

    /** The channel name the default stack writes files through, or null if none does. */
    public function destinationChannel(): ?string
    {
        $default = (string) config('logging.default');
        $candidates = (array) config("logging.channels.{$default}.channels", []);

        // A non-stack default IS the destination, if it writes files.
        if ($candidates === []) {
            $candidates = [$default];
        }

        foreach ($candidates as $channel) {
            if (in_array(config("logging.channels.{$channel}.driver"), ['single', 'daily'], true)) {
                return (string) $channel;
            }
        }

        return null;
    }

    public function destinationPath(): ?string
    {
        $channel = $this->destinationChannel();

        if ($channel === null) {
            return null;
        }

        $path = config("logging.channels.{$channel}.path");

        return is_string($path) && $path !== '' ? $path : null;
    }

    /** The retention the destination declares, in days; null when it does not rotate. */
    public function retentionDays(): ?int
    {
        $channel = $this->destinationChannel();
        $days = $channel === null ? null : config("logging.channels.{$channel}.days");

        return is_numeric($days) ? (int) $days : null;
    }

    /**
     * The last `TAIL_BYTES` of a file, starting at a line boundary.
     *
     * Read backwards in chunks rather than with `file_get_contents`: see the class docblock. The
     * first (partial) line is dropped, because half a Monolog record parses as a continuation and
     * would be attached to a record that does not exist.
     */
    private function tail(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            $size = (int) filesize($path);
            $from = max(0, $size - self::TAIL_BYTES);

            if ($from > 0) {
                fseek($handle, $from);
                fgets($handle);   // discard the partial line
            }

            $text = '';

            while (! feof($handle)) {
                $chunk = fread($handle, 65536);

                if ($chunk === false) {
                    break;
                }

                $text .= $chunk;
            }

            return $text;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Monolog's line format into records.
     *
     * @return list<array<string,mixed>>
     */
    private function parse(string $text, string $file): array
    {
        $records = [];
        $index = -1;

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\]\s*([A-Za-z0-9_.-]+)\.([A-Z]+):\s*(.*)$/', $line, $m) === 1) {
                [, $at, $environment, $level, $rest] = $m;

                // The context is whatever JSON trails the message. Split on the first `{` or `[`
                // that opens a JSON document rather than on a regex over the message, because a
                // message may legitimately contain a brace.
                [$message, $context, $contextRaw] = $this->splitContext($rest);

                $records[] = [
                    'at' => str_replace('T', ' ', $at),
                    'environment' => $environment,
                    'level' => strtolower($level),
                    'message' => $message,
                    'context' => $context,
                    'context_raw' => $contextRaw,
                    'file' => $file,
                    'trace' => [],
                    'trace_truncated' => false,
                ];

                $index = count($records) - 1;

                continue;
            }

            if ($index < 0 || trim($line) === '') {
                continue;   // a continuation before any record, or blank
            }

            if (count($records[$index]['trace']) >= self::TRACE_LINES) {
                $records[$index]['trace_truncated'] = true;

                continue;
            }

            $records[$index]['trace'][] = rtrim($line);
        }

        return $records;
    }

    /**
     * @return array{0: string, 1: string, 2: string} the message, its context pretty-printed, and
     *                                                the context exactly as the file holds it
     */
    private function splitContext(string $rest): array
    {
        foreach (['{', '['] as $opener) {
            $at = strpos($rest, ' ' . $opener);

            if ($at === false) {
                continue;
            }

            $candidate = substr($rest, $at + 1);
            $decoded = json_decode($candidate, true);

            if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))) {
                $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                return [
                    rtrim(substr($rest, 0, $at)),
                    is_string($pretty) ? $pretty : $candidate,
                    $candidate,
                ];
            }
        }

        return [rtrim($rest), '', ''];
    }
}
