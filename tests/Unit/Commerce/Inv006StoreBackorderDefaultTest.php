<?php

namespace Tests\Unit\Commerce;

use App\Support\Commerce\BackorderPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-006` (`GAP-182`) — THE STORE'S DEFAULT SITS **BETWEEN** THE POSTED WORD AND THE FLOOR, AND
 * EVERY FIRST-PARTY CREATE WRITER ASKS FOR IT.
 * =================================================================================================
 *
 * «الطلب المسبق الاختياري والصريح.» / *optional and explicit pre-order*, with `INV-004`
 * «منع البيع فوق المتاح افتراضياً» / *prevent selling above available by default*.
 *
 * `BackorderPolicy::forCreateInStore()` is three statements long and each of the three is a product
 * decision that could have gone the other way:
 *
 *   1. **THE POSTED WORD WINS.** A merchant choosing on the form is the most specific statement
 *     there is, and a store default that overruled it would make the form a lie.
 *   2. **THE STORE'S DEFAULT IS CONSULTED NEXT**, which is the whole of this slice. Before it, every
 *      client that posts no word at all — the shipped Flutter admin app writes this column NOWHERE,
 *      measured — landed the hard floor, so a merchant who accepts backorders shop-wide had to say
 *      so on every product one at a time.
 *   3. **AND THE FLOOR IS STILL THE FLOOR.** An unreadable store, a missing document, or a stale
 *      word the vocabulary no longer contains answers `not_allow`. `INV-004` is *by default* and
 *      `J74` is *"overselling must require explicit permission"*: a store default is an explicit
 *      act by the merchant, while the ABSENCE of one is not a permission and must never resolve
 *      into one.
 *
 * NO CONTAINER, NO DATABASE, NO `now()` — a bare `PHPUnit\Framework\TestCase`. The store default is
 * passed in as a value, so this file measures the PRECEDENCE and nothing else; the reading of the
 * stored document, the date, the tenancy predicate and the screen are
 * `tests/Feature/Commerce/BackorderPolicyScreenTest`.
 *
 * WHY `forCreate()` IS STILL HERE AND STILL TESTED ELSEWHERE: it is what
 * `J74ReaderSideOversellGuardTest` and `BackorderChoiceIsExplicitTest` name, and it was left
 * byte-identical rather than given a second parameter. A method whose meaning changes under an
 * unchanged signature is how a caller silently acquires behaviour it never asked for.
 */
class Inv006StoreBackorderDefaultTest extends TestCase
{
    use StripsSourceComments;

    /** The three create writers, by the method whose limb holds the call. */
    private const CREATE_WRITERS = [
        'app/Http/Controllers/ProductController.php' => 3,
        'app/Http/Controllers/Api/DashboardController.php' => 1,
    ];

    public function test_a_posted_choice_beats_the_stores_default(): void
    {
        foreach (BackorderPolicy::CHOICES as $posted) {
            foreach (BackorderPolicy::CHOICES as $default) {
                $this->assertSame(
                    $posted,
                    BackorderPolicy::forCreateInStore($posted, $default),
                    'a store default overruled the word the merchant chose on the form for '
                    . var_export($posted, true) . ' over ' . var_export($default, true)
                );
            }
        }
    }

    public function test_the_stores_default_is_taken_when_nobody_posted_a_choice(): void
    {
        foreach (BackorderPolicy::CHOICES as $default) {
            foreach ([null, '', 'allow_everything', '1', 0, [], false] as $posted) {
                $this->assertSame(
                    $default,
                    BackorderPolicy::forCreateInStore($posted, $default),
                    'the store default was ignored for an unstated posted value of '
                    . var_export($posted, true) . ', so the setting is stored and honoured by '
                    . 'nothing — which is the defect this slice exists to close'
                );
            }
        }
    }

    public function test_an_unstated_default_still_refuses(): void
    {
        foreach ([null, '', 'allow_everything', 'NOT_ALLOW', 'Allow', '1', 0, [], false, 'yes'] as $default) {
            $this->assertSame(
                BackorderPolicy::NOT_ALLOW,
                BackorderPolicy::forCreateInStore(null, $default),
                'an unreadable, absent or stale store default resolved into a PERMISSION for '
                . var_export($default, true) . '. J74: overselling must require explicit '
                . 'permission, and the absence of a decision is not one'
            );
        }
    }

    /**
     * A STORED WORD WITH SURROUNDING WHITESPACE IS RECOGNISED, AND A DIFFERENTLY-CASED ONE IS NOT.
     *
     * Measured rather than chosen: `BackorderPolicy::recognised()` trims and then compares with
     * `in_array(..., true)`, so `' allow'` is the permission and `'Allow'` is the floor. That is the
     * SAME resolver `forCreate()` and `forUpdate()` have always used, so the store default inherits
     * exactly the tolerance the posted word already had — which is the point of routing it through
     * the one resolver instead of comparing the document's value here.
     */
    public function test_the_stored_default_is_read_by_the_same_resolver_as_a_posted_word(): void
    {
        $this->assertSame(
            BackorderPolicy::ALLOW,
            BackorderPolicy::forCreateInStore(null, ' allow '),
            'the store default is no longer read by `recognised()`, so a second normalisation rule '
            . 'now exists for the one column that decides whether a shop can oversell'
        );

        $this->assertSame(
            BackorderPolicy::ALLOW,
            BackorderPolicy::forCreate(' allow '),
            'premise: the posted word does not tolerate whitespace either, so the sentence above '
            . 'describes a difference rather than the shared resolver'
        );

        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPolicy::forCreateInStore(null, 'Allow'));
        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPolicy::forCreate('Allow'));
    }

    /**
     * THE VOCABULARY IS NOT RE-SPELLED, so a fourth word cannot enter through this door.
     *
     * `forCreateInStore()` answers only out of `CHOICES`, whatever it is handed — which is also why
     * the screen's radio group is built from that constant rather than from three literals.
     */
    public function test_the_answer_is_always_one_of_the_three_recognised_words(): void
    {
        foreach ([null, '', 'allow', 'notify_customer', 'not_allow', 'anything', 7, [], false, '0'] as $posted) {
            foreach ([null, '', 'allow', 'notify_customer', 'not_allow', 'anything', 7, [], false, '0'] as $default) {
                $this->assertContains(
                    BackorderPolicy::forCreateInStore($posted, $default),
                    BackorderPolicy::CHOICES,
                    'a word outside the three-way vocabulary came back out of the create resolver'
                );
            }
        }
    }

    /**
     * `forCreate()` IS UNCHANGED — asserted, because the alternative to adding a method was
     * widening this one, and the existing suites that pin it would have gone on passing.
     */
    public function test_the_single_argument_resolver_is_untouched(): void
    {
        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPolicy::forCreate(null));
        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPolicy::forCreate('allow_everything'));

        foreach (BackorderPolicy::CHOICES as $choice) {
            $this->assertSame($choice, BackorderPolicy::forCreate($choice));
        }
    }

    /**
     * EVERY FIRST-PARTY CREATE WRITER ASKS FOR THE STORE'S DEFAULT — the census, and the reason this
     * file is not only a precedence table.
     *
     * A resolver nobody calls is the shape `BusinessTypeRegistry` was in before `PRD-002` gave it a
     * door: built, correct, and reachable from nothing. Here the risk is narrower and worse — a
     * create writer that kept the single-argument call would silently land the floor for a merchant
     * who had set a default and been told it was saved.
     *
     * COMMENTS ARE STRIPPED FIRST. Three of these files carry prose naming `forCreate()` while
     * explaining why the call beside it is `forCreateInStore()`, which is the census-reads-comments
     * trap CLAUDE.md §3 records being hit eight times.
     */
    public function test_no_create_writer_still_resolves_without_the_stores_default(): void
    {
        $total = 0;

        foreach (self::CREATE_WRITERS as $relative => $expected) {
            $source = $this->sourceWithoutComments($relative);

            $this->assertSame(
                $expected,
                substr_count($source, 'BackorderPolicy::forCreateInStore('),
                $relative . ' no longer asks for the store default at every create limb. The web '
                . 'form has three (the two parent limbs and the per-combination variant writer) and '
                . 'the admin API one; a limb that lost the call lands the hard floor for a merchant '
                . 'who set a default and was told it was saved'
            );

            $this->assertSame(
                0,
                substr_count($source, 'BackorderPolicy::forCreate('),
                $relative . ' has a create writer back on the single-argument resolver, which '
                . 'ignores the store default. `forCreate()` is kept for its existing callers and '
                . 'none of them is a create writer in this file'
            );

            $total += $expected;
        }

        $this->assertSame(4, $total, 'the census stopped covering all four create limbs');
    }
}
