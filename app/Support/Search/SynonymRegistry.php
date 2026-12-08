<?php

namespace App\Support\Search;

/**
 * OWNER DECISION `J38` (`CUST-003`, `GAP-190`) — THE CURATED SYNONYM DICTIONARY «مرادفات», AND THE
 * ONLY PLACE IT IS READ.
 * =================================================================================================
 *
 * `CUST-003` is «بحث ذكي ومرادفات وفلاتر ديناميكية». Two of its three clauses were already built —
 * the orthographic Arabic fold ({@see ArabicSearchText} / {@see ProductNameIndex}) and the dynamic
 * facet panel ({@see \App\Support\Storefront\ProductFacets}). This class is the third, «مرادفات»:
 * it lets a shopper's query term ALSO match products named by a curated synonym — `tv`/`television`,
 * «جوال»/«هاتف» — which the fold alone cannot unify because they are DIFFERENT WORDS, not different
 * spellings of one word.
 *
 * -------------------------------------------------------------------------------------------------
 * A REPLACEABLE WORKING DEFAULT, MODELLED ON `BusinessTypeRegistry`
 * -------------------------------------------------------------------------------------------------
 *
 * `ArabicSearchText`'s docblock records that «مرادفات»-as-a-synonym-list was NOT engineering's to
 * invent while `J38` was reserved. It has since been delegated, with the standing instruction to
 * ship *a replaceable working default* rather than an authoritative lexicon — exactly the posture of
 * business types (`J61`) and KYC document kinds (`J31`). The dictionary therefore lives in
 * `config/search_synonyms.php` (that file's header carries the provenance), and this class is the
 * one reader of it. The alternative — each caller reading `config('search_synonyms.groups')` —
 * is how a dictionary stops being validated: a caller could iterate malformed groups, expand a term
 * to itself, or trust a group of one. All are closed here.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT A GROUP MEANS, AND WHAT {@see self::expand()} RETURNS
 * -------------------------------------------------------------------------------------------------
 *
 * A group is a list of two or more terms that all mean the same thing; the relationship is symmetric
 * and transitive within the group. {@see self::expand()} takes a query term and returns the OTHER
 * members of the group(s) it belongs to — never the term itself, because the caller's main search
 * limb already matches that, and feeding it back would be a redundant `LIKE` on every search.
 *
 * THE LOOKUP IS FOLDED, so it is orthography- and case-independent: «جوّال» with a shadda and `TV`
 * in capitals both resolve. One fold implementation, shared with the rest of search through
 * {@see ProductNameIndex::normalise()}, so a future change to folding cannot make the dictionary and
 * the column disagree.
 *
 * MATCHING IS ON THE WHOLE QUERY TERM, folded. A multi-word query is not split into tokens and each
 * expanded — that is a deliberate NON-goal of this default: per-token expansion makes a search far
 * harder for a shopper to predict (a two-word query would silently fan out across several
 * dictionaries), and it is the kind of "smart" behaviour `ArabicSearchText` records as deliberately
 * absent. Recorded as a lead, not built.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY READER FAILS SAFE. An empty or malformed config yields `[]` and NOTHING throws — a search
 * with no dictionary behaves exactly as it does today. The expansion is capped
 * ({@see self::MAX_PER_TERM}) so a pathologically large group cannot turn one search into an
 * unbounded `WHERE`. There is NO request input anywhere in this file: a caller hands over the
 * shopper's own query term and receives synonym spellings, which the caller binds as `LIKE` values
 * (never interpolates) — see {@see ProductNameIndex::applyNameFilter()}.
 *
 * NO MODEL, NO MIGRATION, NO LANG FILE. A synonym is a search key, not a label — a shopper never
 * reads these words — so, unlike business types, there is no `resources/lang/{en,ar}/` entry and
 * none is needed. Nothing in `app/Models/` moves and CLAUDE.md's model-caching census is untouched.
 */
final class SynonymRegistry
{
    /**
     * The most synonyms one term may expand to. A search term's expansion becomes one `LIKE` clause
     * per synonym (two when the stored fold exists), so an unbounded group would be an unbounded
     * query. A curated dictionary never approaches this; it exists only so a hostile or mistaken
     * config cannot.
     */
    public const MAX_PER_TERM = 24;

    /**
     * Resolved groups: a list of groups, each a list of raw spellings (validated, deduped by fold).
     * `null` = not yet read.
     *
     * @var list<list<string>>|null
     */
    private static ?array $groups = null;

    /**
     * The fold => group-member-raw-spellings index, built once from {@see self::$groups}.
     *
     * @var array<string, list<string>>|null
     */
    private static ?array $index = null;

    /** Drop the memoised config read. For tests, and for a persistent runtime between requests. */
    public static function forget(): void
    {
        self::$groups = null;
        self::$index = null;
    }

    /**
     * The validated groups, in config order.
     *
     * @return list<list<string>>
     */
    public static function groups(): array
    {
        if (self::$groups !== null) {
            return self::$groups;
        }

        $configured = config('search_synonyms.groups', []);

        if (! is_array($configured)) {
            return self::$groups = [];
        }

        $groups = [];

        foreach ($configured as $group) {
            $members = self::usableMembers($group);

            /* Fewer than two usable members expresses no synonym relationship. */
            if (count($members) >= 2) {
                $groups[] = $members;
            }
        }

        return self::$groups = $groups;
    }

    /**
     * The synonyms to ALSO match for a shopper's query term: the other members of every group the
     * term belongs to, deduped by fold, with the term's own fold removed, capped.
     *
     * @return list<string>
     */
    public static function expand(string $term): array
    {
        $key = ProductNameIndex::normalise(trim($term));

        if ($key === '') {
            return [];
        }

        $index = self::index();

        if (! isset($index[$key])) {
            return [];
        }

        $out = [];

        foreach ($index[$key] as $spelling) {
            /* Skip any spelling that folds to the term the caller already matches. */
            if (ProductNameIndex::normalise($spelling) === $key) {
                continue;
            }

            $out[] = $spelling;

            if (count($out) >= self::MAX_PER_TERM) {
                break;
            }
        }

        return $out;
    }

    /**
     * fold(member) => list of the raw spellings in every group that member appears in.
     *
     * A spelling can appear in more than one group; its expansions are merged. Deduped by fold so
     * two spellings of one word (`tv` and `TV`) count once.
     *
     * @return array<string, list<string>>
     */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $index = [];

        foreach (self::groups() as $group) {
            foreach ($group as $member) {
                $key = ProductNameIndex::normalise($member);

                if ($key === '') {
                    continue;
                }

                $seen = [];

                foreach (($index[$key] ?? []) as $existing) {
                    $seen[ProductNameIndex::normalise($existing)] = true;
                }

                foreach ($group as $peer) {
                    $peerFold = ProductNameIndex::normalise($peer);

                    if ($peerFold === '' || isset($seen[$peerFold])) {
                        continue;
                    }

                    $seen[$peerFold] = true;
                    $index[$key][] = $peer;
                }
            }
        }

        return self::$index = $index;
    }

    /**
     * One group reduced to its usable raw spellings: non-empty trimmed strings, deduped by fold.
     *
     * @param  mixed  $group
     * @return list<string>
     */
    private static function usableMembers($group): array
    {
        if (! is_array($group)) {
            return [];
        }

        $members = [];
        $seen = [];

        foreach ($group as $member) {
            if (! is_string($member)) {
                continue;
            }

            $member = trim($member);

            if ($member === '') {
                continue;
            }

            $fold = ProductNameIndex::normalise($member);

            if ($fold === '' || isset($seen[$fold])) {
                continue;
            }

            $seen[$fold] = true;
            $members[] = $member;
        }

        return $members;
    }
}
