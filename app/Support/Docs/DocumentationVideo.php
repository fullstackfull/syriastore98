<?php

namespace App\Support\Docs;

/**
 * `SUPPORT-001`'s VIDEO LIMB: A WALKTHROUGH ATTACHED TO AN ARTICLE, NOT A SECOND LIBRARY.
 * =================================================================================================
 *
 * THE OBLIGATION, verbatim from the plan's SUPPORT family, row 1: «التذاكر وفرق الدعم وSLA وقاعدة
 * المعرفة والفيديوهات» — *tickets, support teams, SLA, knowledge base and videos*. The traceability
 * row measured the video limb as *"no table, model or route anywhere"*, and its gap (c) asked which
 * phase owns videos and the knowledge base, because both overlap Phase 03's separately scoped
 * bilingual Documentation Centre.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BOUNDARY, DECIDED 2026-12-06 BY THE SUPPORT LANE UNDER PHASE-WIDE AUTONOMOUS DECISION
 * AUTHORITY, AND THE DECISION IS *REUSE*.
 *
 * Phase 03's Documentation Centre owns the CORPUS: `resources/docs/{en,ar}/`, its editorial
 * workflow (`DocumentationEditorialController`), its reader (`PlatformDocsController`) and its
 * publication states. Phase 06's support surfaces own the merchant's PATH to it — which is already
 * how the in-panel contextual help works (`App\Support\Help\ContextualHelp` reads that same corpus
 * and `resources/views/help/index.blade.php` carries no help prose of its own). So the knowledge
 * base limb is answered by that reuse rather than by a second corpus, and `ARCH-002`'s prohibition
 * on a parallel engine is the reason: a second store of help text is a second thing to keep
 * bilingual, a second thing to review, and a second thing to go stale.
 *
 * A VIDEO IS THEREFORE A PROPERTY OF AN ARTICLE, which is one front-matter key, no table, no model
 * and no route. The alternative — a `support_videos` table — would have put a title and a
 * description in a row that no diff reviews and no test asserts, in two languages, beside an
 * article saying the same thing. That is the mistake `DocumentationLibrary`'s own header records
 * for the corpus itself.
 *
 * -------------------------------------------------------------------------------------------------
 * NO THIRD-PARTY EMBED. THIS IS A PRIVACY DECISION AND IT IS DELIBERATE.
 *
 * An `<iframe>` pointing at a video host loads that host's player inside the merchant's panel, which
 * sends the reader's IP address, user agent and that host's cookies to a third party on every page
 * view — for a merchant who never chose it, from a screen they were sent to for help. Whether this
 * product shares its readers with a video platform is an owner decision about data, not a rendering
 * choice, and nobody has taken it. So there are exactly two accepted forms:
 *
 *   `first_party` — an absolute PATH on this application's own origin (`/storage/...`, `/video/...`)
 *                   ending in a recognised video extension. Rendered in a native `<video controls>`
 *                   with no autoplay: no third party is contacted at all.
 *   `external`    — an absolute `https://` URL. Rendered as a LINK that NAMES THE HOST, so leaving
 *                   is the reader's own act rather than something done to them. Never an embed.
 *
 * Anything else is refused: `http://` (a help page must not downgrade a reader to cleartext),
 * a protocol-relative `//host/x` (its scheme is whatever the page happens to be), and every other
 * scheme including `javascript:` and `data:`. The corpus is first-party committed content reviewed
 * in a diff, so this is not a hostile-input boundary — it is the same leniency-at-runtime,
 * strictness-in-CI pairing `DocumentationAudience` uses, and `DocumentationVideoTest` asserts the
 * refusals in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULTS LEAN THE SAME WAY AS `DocumentationAudience`'S AND FOR THE SAME REASON.
 *
 * An unreadable value yields NO VIDEO rather than hiding the article: the reader came for the text,
 * and refusing to serve working help because a URL is mistyped would be the cure being worse than
 * the disease. Nothing in the application filters a read by whether an article has a video.
 */
final class DocumentationVideo
{
    /** The front-matter key carrying the address. */
    public const KEY = 'video';

    /** The front-matter key carrying what the video shows. Optional. */
    public const LABEL_KEY = 'video_label';

    /** Served from this application's own origin, so it can be played in place. */
    public const KIND_FIRST_PARTY = 'first_party';

    /** Somewhere else, so it is offered as a named link and never embedded. */
    public const KIND_EXTERNAL = 'external';

    /**
     * The label is printed into a caption, so an unbounded value is a wall of text where a line
     * belongs — the same cap, for the same reason, as `version`'s in `DocumentationLibrary`.
     */
    public const LABEL_LIMIT = 120;

    /** Extensions a browser can play from a `<video>` element without a plugin or a library. */
    public const PLAYABLE_EXTENSIONS = ['mp4', 'webm', 'ogv'];

    /**
     * The video an article declares, or `[]` for none and for anything unusable.
     *
     * @param  array<string, string>  $meta  front matter as `DocumentationLibrary` parsed it
     * @return array{url: string, kind: string, label: string, host: string}|array{}
     */
    public static function of(array $meta): array
    {
        $raw = trim((string) ($meta[self::KEY] ?? ''));

        if ($raw === '') {
            return [];
        }

        /* A control character or whitespace inside the address is never a real one, and it is how a
           copy-and-paste accident becomes an attribute that breaks out of its quotes. */
        if (preg_match('/[\s\x00-\x1F\x7F"\'<>]/u', $raw) === 1) {
            return [];
        }

        $label = mb_substr(trim((string) ($meta[self::LABEL_KEY] ?? '')), 0, self::LABEL_LIMIT);

        /* FIRST PARTY: one leading slash and not two. `//host/x` is protocol-relative -- its scheme
           is whatever the page happens to be, so it is an EXTERNAL address wearing a path's
           clothes, and treating it as a local file would render another origin's bytes as ours. */
        if (str_starts_with($raw, '/') && ! str_starts_with($raw, '//')) {
            if (str_contains($raw, '..') || ! self::hasPlayableExtension($raw)) {
                return [];
            }

            return ['url' => $raw, 'kind' => self::KIND_FIRST_PARTY, 'label' => $label, 'host' => ''];
        }

        if (! str_starts_with(strtolower($raw), 'https://')) {
            return [];
        }

        $host = strtolower((string) parse_url($raw, PHP_URL_HOST));

        /* A host with no dot is a single label -- `https://localhost/x`, or a typo -- and naming it
           to a reader as "watch on localhost" is worse than offering nothing. */
        if ($host === '' || ! str_contains($host, '.')) {
            return [];
        }

        return ['url' => $raw, 'kind' => self::KIND_EXTERNAL, 'label' => $label, 'host' => $host];
    }

    /** True only for a video this application can play in place, which is the no-third-party case. */
    public static function isPlayable(array $video): bool
    {
        return ($video['kind'] ?? '') === self::KIND_FIRST_PARTY;
    }

    /** True when an article has a usable video at all — what a listing badge is keyed on. */
    public static function isPresent(array $video): bool
    {
        return ($video['url'] ?? '') !== '';
    }

    /** The MIME type a `<source>` declares, so the browser need not sniff the bytes. */
    public static function mimeTypeOf(array $video): string
    {
        return match (self::extensionOf((string) ($video['url'] ?? ''))) {
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'ogv'  => 'video/ogg',
            default => '',
        };
    }

    private static function hasPlayableExtension(string $url): bool
    {
        return in_array(self::extensionOf($url), self::PLAYABLE_EXTENSIONS, true);
    }

    private static function extensionOf(string $url): string
    {
        /* The query string is not part of the file name: `/v/a.mp4?t=1` is still an mp4, and
           `pathinfo` on the whole address would read the extension as `mp4?t=1`. */
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');

        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }
}
