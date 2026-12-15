<?php

namespace App\Support\Docs;

/**
 * `SUPPORT-001` gap (c) — THE «الفيديوهات» LIMB, AND WHAT A VIDEO IS IN A REPOSITORY WITH NO ASSETS.
 * =================================================================================================
 *
 * THE OBLIGATION, verbatim from §06-F of the recovered plan: «التذاكر وفرق الدعم وSLA وقاعدة المعرفة
 * والفيديوهات.» — *tickets, support teams, SLA, knowledge base and videos*. `SUPPORT-001`'s gap (c)
 * carried the last two as an owner question — *"the knowledge base and videos overlap Phase 03's
 * separately scoped bilingual Documentation Center, so ask which phase owns them"* — and the answer
 * to the boundary half is a measurement rather than a ruling, recorded in the row: **the
 * platform→merchant knowledge base is this corpus and already exists.** This class is the other
 * half.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION: A VIDEO IS A DECLARED REFERENCE, NEVER AN EMBED. TAKEN HERE, WITH THE REASONS.
 * -------------------------------------------------------------------------------------------------
 *
 * An embed was rejected on three separate grounds, any one of which is sufficient:
 *
 *   1. **A BROKEN PLAYER IS THE WORST POSSIBLE FAILURE MODE FOR A HELP PAGE.** An `<iframe>` or a
 *      `<video>` whose asset is missing, blocked by a corporate network, or served from a host that
 *      has gone away renders a black rectangle with a crossed-out play button. A merchant reads that
 *      as "the platform is broken", and it appears on the one page they opened *because* something
 *      was already confusing them. A declared reference cannot do that: with no asset there is
 *      nothing to break, and {@see self::hasAsset()} is what the view branches on.
 *   2. **AN EMBED REACHES AN EXTERNAL HOST AND NO TEST IN THIS REPOSITORY CAN SEE IT.** `CLAUDE.md`
 *      §3 records what a document claiming otherwise cost: this container HAS outbound egress, and a
 *      lane acting on the opposite claim sent a fabricated credential to a live payment provider. A
 *      player that silently fetches from a third party on every help page view is a privacy surface
 *      (the host learns which merchant read which article, and when) that nothing in the suite would
 *      catch. {@see DocumentationVideoWalkthroughTest} asserts the absence of `<iframe>`, `<video>`,
 *      `<embed>` and `<object>` across every rendered page, in both locales, so the decision cannot
 *      be quietly reversed.
 *   3. **THERE IS NOTHING TO EMBED, AND INVENTING ONE WOULD BE FABRICATION.** No video asset exists
 *      in this repository and none may be committed (binary media). A plausible-looking URL on a
 *      help page is exactly the class of invention the project's standing rules forbid, and it would
 *      look authoritative while resolving to nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * SO WHAT SHIPS IS THE WALKTHROUGH CARD, AND IT IS USEFUL WITH NO ASSET AT ALL.
 * -------------------------------------------------------------------------------------------------
 *
 * One front-matter key per article, holding a pipe-delimited record:
 *
 *     video: What you will see | 4:20 | A summary, in this file's own language.
 *     video: What you will see | 4:20 | A summary. | https://host/path   (once an asset exists)
 *
 * **ONE KEY AND NOT THREE, AND THAT IS A RATCHET TALKING RATHER THAN A preference.**
 * `DocumentationProcessListsItsOwnFieldsTest` compares §3.2b of the process document against the
 * record keys `DocumentationLibrary::readArticle()` builds from `$meta`, as an exact set — so three
 * front-matter keys collapsing into one record key would make the document either wrong or
 * incomplete whichever way it was written. One key, one record field, one row in that table.
 *
 * **THE SUMMARY IS PER-FILE AND THEREFORE BILINGUAL BY CONSTRUCTION.** `resources/docs/en/...` and
 * `resources/docs/ar/...` are separate files, so the Arabic card's title and summary are Arabic
 * prose and not a translation layer over an English string. Nothing here calls `__()`:
 * `DocumentationLibrary` is cached for up to an hour, and a string translated inside it would be
 * served to the next reader in the PREVIOUS reader's language — the hazard that file's own header
 * records for `status`. The view translates its own chrome; the content comes from the file.
 *
 * **THE DURATION IS A CLAIM ABOUT AN ASSET, AND NO SHIPPED DECLARATION CARRIES ONE.** That is the
 * honesty rule this limb turns on, and it is why the record is positional with an empty middle
 * field (`Title | | Summary.`) rather than two fields: a length is a property of a recording, so
 * stating `6:40` for a recording nobody has made would be inventing a fact about a thing that does
 * not exist — the same class of fabrication as an invented release number on a help page, which
 * `DocumentationLibrary`'s `version` field records refusing. A declaration therefore says what the
 * walkthrough COVERS, which is true of the written article, and says nothing about a runtime. When
 * an asset arrives the operator adds the URL and the length in one front-matter edit and the card
 * becomes a link, with no code change.
 *
 * **AND THE SURFACE IS NAMED FOR WHAT IT IS, NOT FOR WHAT IT WILL BE.** The card's badge reads
 * *Video walkthrough* only when there is something to watch and *Walkthrough* otherwise, and the
 * centre's listing is headed *Walkthroughs* with a lede saying they are filmed where a recording
 * exists and written where it does not. A section headed *Video walkthroughs* listing three things
 * that are not videos would be the misleading half of shipping this early, and it is the half that
 * costs a merchant's trust rather than a developer's time.
 *
 * **THE DURATION GRAMMAR, VALIDATED AND NOT PRINTED RAW.** `M:SS`,
 * `MM:SS` or `H:MM:SS`, seconds under 60. A malformed value empties the duration and keeps the
 * card, for the same reason `DocumentationLibrary` empties a mistyped `updated` rather than hiding
 * the article: a reader came for the help, and refusing to serve it over a typo in a label is the
 * cure being worse than the disease. Strictness lives in CI instead —
 * `DocumentationVideoWalkthroughTest` requires every shipped declaration to parse completely, in
 * both locales, with the two agreeing on whether a video exists at all.
 *
 * **AND THE URL, WHEN ONE ARRIVES, MUST BE `https`.** Not because this class renders it as a link
 * today — it does, and as a link rather than a player, which is point 1 — but because an `http`
 * reference on a page served over TLS is a mixed-content warning in the merchant's browser and an
 * invitation to tamper with the one asset they were told to trust. A non-`https` value is treated
 * as no asset: the card degrades to its honest state rather than offering a downgrade.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ABSENT STATE IS A STATEMENT AND NOT A PROMISE, WHICH IS THE WHOLE OF ITS COPY.
 * -------------------------------------------------------------------------------------------------
 *
 * The view's absent-asset line says the walkthrough is written rather than filmed and that the
 * steps below are complete. It does **not** say "coming soon", carry a date, or imply an asset is
 * on its way — a merchant who reads a promise on five help pages has been told the platform owes
 * them five videos, and nobody decided that. Saying what the page IS leaves the reader better off
 * than saying what it is not.
 */
final class DocumentationVideo
{
    /** The front-matter key. One spelling, used by the parser, the census and the process doc. */
    public const KEY = 'video';

    /** The field separator inside the record. */
    public const SEPARATOR = '|';

    /** A title longer than this is a paragraph in a label's place; it is cut, not refused. */
    public const TITLE_LIMIT = 120;

    /** The summary is a line, not a page. Front matter is already line-based. */
    public const SUMMARY_LIMIT = 300;

    /**
     * The walkthrough an article declares, or the undeclared record.
     *
     * @param  array<string, string>  $meta  the parsed front matter
     * @return array{declared: bool, title: string, duration: string, seconds: int, summary: string, url: string}
     */
    public static function of(array $meta): array
    {
        return self::parse((string) ($meta[self::KEY] ?? ''));
    }

    /**
     * @return array{declared: bool, title: string, duration: string, seconds: int, summary: string, url: string}
     */
    public static function parse(string $record): array
    {
        $none = [
            'declared' => false,
            'title' => '',
            'duration' => '',
            'seconds' => 0,
            'summary' => '',
            'url' => '',
        ];

        $record = trim($record);

        if ($record === '') {
            return $none;
        }

        $parts = array_map('trim', explode(self::SEPARATOR, $record));

        $title = mb_substr($parts[0] ?? '', 0, self::TITLE_LIMIT);

        /*
         * A RECORD WITH NO TITLE IS NOT DECLARED, and that is the one place this parser refuses
         * rather than degrades. Every other field has a safe empty rendering; a card with no title
         * is a box with a duration in it, which tells a reader nothing and looks like a defect.
         * Same reasoning as `readArticle()` returning null for a file with no `title`: half a
         * heading is worse than none.
         */
        if ($title === '') {
            return $none;
        }

        return [
            'declared' => true,
            'title' => $title,
            'duration' => self::duration($parts[1] ?? ''),
            'seconds' => self::seconds($parts[1] ?? ''),
            'summary' => mb_substr($parts[2] ?? '', 0, self::SUMMARY_LIMIT),
            'url' => self::url($parts[3] ?? ''),
        ];
    }

    /** Is there something a reader could actually watch? See point 1 of the class docblock. */
    public static function hasAsset(array $video): bool
    {
        return ($video['declared'] ?? false) && ($video['url'] ?? '') !== '';
    }

    /**
     * Has this article DECLARED a walkthrough at all — the question a listing badge and the
     * Flutter `has_video` contract key ask, which is broader than `hasAsset()`: a walkthrough
     * described with a title, a length and a summary but no first-party asset yet is still
     * "present" to a reader and still earns the «Walkthrough» badge. Keyed on `declared` so it
     * agrees with `_video.blade.php`'s own render guard rather than drifting from it.
     *
     * [p-f-storefront integration 2026-12-06] Added when this lane's metadata-record model of
     * `DocumentationVideo` superseded the integration branch's playable/external-URL model. The
     * surviving consumers of the old model — `ContextualHelp::hasVideo()` (the `has_video` key),
     * `platform/docs/category.blade.php` and `platform/docs/index.blade.php` (the listing badge)
     * — call `isPresent()`, so it is kept as a thin predicate over the new record shape.
     */
    public static function isPresent(array $video): bool
    {
        return ($video['declared'] ?? false) === true;
    }

    /** `M:SS`, `MM:SS` or `H:MM:SS` with seconds under 60, or the empty string. */
    public static function duration(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(?:(\d{1,2}):)?([0-9]{1,2}):([0-9]{2})$/', $value, $m) !== 1) {
            return '';
        }

        if ((int) $m[3] > 59) {
            return '';
        }

        /* `H:MM:SS` must have its minutes in range too; `M:SS` has no minute ceiling. */
        if ($m[1] !== '' && (int) $m[2] > 59) {
            return '';
        }

        return $value;
    }

    /**
     * The duration in seconds, or 0.
     *
     * NEEDED BY THE VIEW AND NOT BY THE READER: it is the `<time datetime="PT4M20S">` machine value
     * beside the human one, the same split `DocumentationLibrary`'s `updated` field already makes —
     * the visible text is for the reader, the attribute is the only part a parser accepts.
     */
    public static function seconds(string $value): int
    {
        if (self::duration($value) === '') {
            return 0;
        }

        $parts = array_map('intval', explode(':', trim($value)));

        if (count($parts) === 3) {
            return $parts[0] * 3600 + $parts[1] * 60 + $parts[2];
        }

        return $parts[0] * 60 + $parts[1];
    }

    /** An ISO-8601 duration for `<time datetime>`, or the empty string. */
    public static function isoDuration(array $video): string
    {
        $seconds = (int) ($video['seconds'] ?? 0);

        if ($seconds <= 0) {
            return '';
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;

        return 'PT' . ($hours > 0 ? $hours . 'H' : '') . $minutes . 'M' . $rest . 'S';
    }

    /** An `https` absolute URL, or the empty string. See the class docblock on mixed content. */
    private static function url(string $value): string
    {
        $value = trim($value);

        if ($value === '' || ! str_starts_with(strtolower($value), 'https://')) {
            return '';
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        return $value;
    }
}
