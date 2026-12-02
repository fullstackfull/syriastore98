<?php

namespace App\Support\Seo;

/**
 * THE ONE SITEMAP XML WRITER.  `P03-MP-01(b)` / `GAP-117`.
 * =================================================================================================
 *
 * Extracted from `SitemapController::toXml()` when the platform index and the official site's own
 * sitemap arrived, rather than copied into them. CLAUDE.md records what a second copy of a rule
 * costs here: the second copy of a brace walk was wrong AND passing, and eleven docblocks carried
 * a stale figure nothing asserted. A sitemap writer is exactly that shape — a small escaping rule
 * that is invisible until one row makes a document unparseable.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ESCAPING IS LOAD-BEARING, NOT DEFENSIVE, and it was measured rather than reasoned. From
 * `SitemapController`'s own header, kept verbatim because it is the reason this file exists:
 *
 *     route('page.product', ['amp-store', 'a&b<c>d'])
 *       => http://localhost/amp-store/product/a&b%3Cc%3Ed
 *
 * `<` and `>` come back percent-encoded. **`&` DOES NOT.** A bare `&` in XML character data is not
 * an entity reference, so one product slug containing an ampersand made the WHOLE document
 * malformed — and a crawler rejects the whole file, not the one URL. `products.slug` is a plain
 * `string` column with no constraint and more than one writer, so that is a reachable state.
 *
 * `ENT_XML1` is the flag that matters: XML's entity set, not HTML's — `&apos;` exists in XML and
 * `&nbsp;` does not. It applies to an ATTRIBUTE value (`href`, `hreflang`) exactly as it does to
 * character data, which is why the alternate links go through the same escaper as the `<loc>`.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE `xhtml` NAMESPACE IS DECLARED ONLY WHEN IT IS USED.
 *
 * An unused namespace declaration is valid but it is also a claim about the document, and a crawler
 * that sees the namespace and no annotations has been told nothing twice. `urlset()` therefore
 * declares `xmlns:xhtml` only when at least one entry carries alternates, which keeps the per-store
 * document byte-identical to its previous form in the case where nothing is annotated.
 */
final class SitemapXml
{
    private const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const XHTML_NS = 'http://www.w3.org/1999/xhtml';

    /**
     * A `<urlset>`: the pages of one site or one store.
     *
     * Each entry is `['loc' => string, 'lastmod' => ?string, 'alternates' => array<string,string>]`.
     * `alternates` is optional; where it is present every member becomes an
     * `<xhtml:link rel="alternate" hreflang="…" href="…">`, which is how the sitemaps protocol
     * carries language versions — the same information the page's own `<head>` publishes, and the
     * route by which the Arabic set is DISCOVERABLE at all, since the ruling forbids rewriting the
     * internal links a page emits.
     *
     * @param array<int,array{loc:string,lastmod?:?string,alternates?:array<string,string>}> $entries
     */
    public static function urlset(array $entries): string
    {
        $annotated = false;

        foreach ($entries as $entry) {
            if (($entry['alternates'] ?? []) !== []) {
                $annotated = true;
                break;
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="' . self::SITEMAP_NS . '"'
            . ($annotated ? ' xmlns:xhtml="' . self::XHTML_NS . '"' : '')
            . '>' . "\n";

        foreach ($entries as $entry) {
            $xml .= '  <url>' . "\n"
                . '    <loc>' . self::escape($entry['loc']) . '</loc>' . "\n";

            if (($entry['lastmod'] ?? null) !== null) {
                $xml .= '    <lastmod>' . self::escape((string) $entry['lastmod']) . '</lastmod>' . "\n";
            }

            foreach (($entry['alternates'] ?? []) as $hreflang => $href) {
                $xml .= '    <xhtml:link rel="alternate" hreflang="' . self::escape((string) $hreflang)
                    . '" href="' . self::escape((string) $href) . '"/>' . "\n";
            }

            $xml .= '  </url>' . "\n";
        }

        return $xml . '</urlset>' . "\n";
    }

    /**
     * A `<sitemapindex>`: the documents that make up this host's sitemap.
     *
     * This is the construct that lets ONE shared `robots.txt` at the origin root speak for every
     * tenant on a path-based host — see `PlatformSitemapController`'s header.
     *
     * @param array<int,string> $locations
     */
    public static function index(array $locations): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<sitemapindex xmlns="' . self::SITEMAP_NS . '">' . "\n";

        foreach ($locations as $location) {
            $xml .= '  <sitemap>' . "\n"
                . '    <loc>' . self::escape($location) . '</loc>' . "\n"
                . '  </sitemap>' . "\n";
        }

        return $xml . '</sitemapindex>' . "\n";
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
