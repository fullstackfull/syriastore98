<?php

namespace Tests\Unit\Ui;

use App\Support\Docs\DocumentationLibrary;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE ARTICLE SHAPE AND THE CACHE KEY ARE PINNED TOGETHER, BECAUSE NOTHING ELSE CAN SEE THE BUG.
 * =================================================================================================
 *
 * `DocumentationLibrary` caches its whole index for an hour and its own comment states the rule:
 * *"BUMPED WITH EVERY CHANGE TO THE ARTICLE ARRAY'S SHAPE, and that is not housekeeping."* A deploy
 * that adds a key without bumping it leaves up to an hour of PREVIOUS-shape rows in the cache
 * store, reaching views that read the new key — which in this corpus is a warning printed on a live
 * help page rather than a missing badge, because the article views read `$article['status']` and
 * `$article['video']` positionally rather than through `??`.
 *
 * NO TEST COULD EVER SEE THAT, which is why this file exists and why it is the shape of assertion
 * it is. Every suite starts with a cold cache (`CACHE_STORE=array`), so the stale-shape read is
 * invisible to a functional test by construction: the only moment it can be caught is the moment
 * the shape changes, in the diff. So the two facts are asserted side by side — change one and this
 * reddens naming the other.
 *
 * THE KEY IS READ BY REFLECTION rather than restated, so this file holds no second copy of it to
 * go stale. `SUPPORT-001`'s video limb is the change that prompted it: `v2` -> `v3`, one key added.
 */
class DocumentationCacheKeyTest extends TestCase
{
    /**
     * The article array as every reader of the library expects it, in declaration order.
     *
     * @var list<string>
     */
    private const SHAPE = [
        'id', 'slug', 'category', 'locale', 'title', 'summary', 'order', 'related',
        'updated', 'version', 'status', 'audience', 'video', 'body',
    ];

    private const KEY = 'platform.docs.index.v3';

    protected function setUp(): void
    {
        parent::setUp();
        DocumentationLibrary::forget();
    }

    #[Test]
    public function test_the_cache_key_names_the_shape_it_caches(): void
    {
        $article = DocumentationLibrary::article('en', 'support', 'your-customers-tickets');

        $this->assertNotNull($article,
            'PREMISE: a known shipped article did not parse, so the shape below is not being read '
            . 'from anything.');

        $this->assertSame(self::SHAPE, array_keys($article),
            'The article array\'s shape has changed. If that is deliberate, BUMP '
            . '`DocumentationLibrary::CACHE_KEY` in the same change and update this file: an '
            . 'unbumped key serves up to an hour of the PREVIOUS shape to views that read the new '
            . 'one, and no functional test can see that because every suite starts with a cold '
            . 'cache.');

        $reflected = new \ReflectionClass(DocumentationLibrary::class);

        $this->assertSame(self::KEY, $reflected->getConstant('CACHE_KEY'),
            'The cache key and the article shape are pinned together here. One of them has moved '
            . 'without the other: either the shape changed and the key was not bumped (an hour of '
            . 'stale rows after the deploy), or the key was bumped and this file was not updated '
            . '(harmless, but the pin is now measuring the wrong pair).');
    }
}
