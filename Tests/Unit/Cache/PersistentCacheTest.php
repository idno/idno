<?php

declare(strict_types=1);

namespace Tests\Unit\Cache;

use Idno\Caching\PersistentCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Behavior of the cache stored in the site's one cache pool: values of every type round-trip, any string is a key, and expired entries are pruned only now and then.
 */
final class PersistentCacheTest extends TestCase
{
    /**
     * Makes a cache over a new array pool.
     *
     * @param MockClock|null $clock The clock the pool tells expiry by; the real one when null.
     * @param ArrayAdapter|null $pool Set to the pool the cache was made over.
     * @return PersistentCache The cache.
     */
    private function cache(?MockClock $clock = null, ?ArrayAdapter &$pool = null): PersistentCache
    {
        $pool = new ArrayAdapter(0, true, 0, 0, $clock);

        return new PersistentCache(static fn () => $pool);
    }

    public function testStoreLoadDeleteRoundTrip(): void
    {
        $cache = $this->cache();
        $object = new \ArrayObject(['a' => 1]);

        $this->assertTrue($cache->store('string', 'text'));
        $this->assertTrue($cache->store('array', ['a' => [1, 2]]));
        $this->assertTrue($cache->store('object', $object));

        $this->assertSame('text', $cache->load('string'));
        $this->assertSame(['a' => [1, 2]], $cache->load('array'));
        $this->assertEquals($object, $cache->load('object'));

        $this->assertTrue($cache->delete('string'));
        $this->assertNull($cache->load('string'));
    }

    public function testAMissIsNull(): void
    {
        $this->assertNull($this->cache()->load('nothing-here'));
    }

    public function testArrayAccessAndMagicAccessorsWork(): void
    {
        $cache = $this->cache();

        $cache['one'] = 1;
        $cache->two = 2;

        $this->assertSame(1, $cache['one']);
        $this->assertSame(2, $cache->two);
        $this->assertTrue(isset($cache['one']));
        $this->assertTrue(isset($cache->two));
        unset($cache['one']);
        unset($cache->two);
        $this->assertNull($cache['one']);
        $this->assertFalse(isset($cache->two));
    }

    /**
     * @return array<string, array{string}> Keys that need care: reserved characters, braces, a very long key, one that looks hashed, an empty one, spaces.
     */
    public static function awkwardKeys(): array
    {
        return [
            'a URL with reserved characters' => ['https://example.com/@a:b'],
            'braces and parentheses' => ['{a}(b)\\c'],
            'a very long key' => [str_repeat('long', 200)],
            'a key that looks like a hashed one' => ['_h_' . str_repeat('a', 64)],
            'an empty key' => [''],
            'spaces' => ['a key with spaces'],
        ];
    }

    /**
     * Any string, whatever it holds, can be stored, loaded and deleted as a key.
     *
     * @dataProvider awkwardKeys
     */
    public function testAnyStringIsAKey(string $key): void
    {
        $cache = $this->cache();

        $this->assertTrue($cache->store($key, 'value'));
        $this->assertSame('value', $cache->load($key));
        $this->assertTrue($cache->delete($key));
        $this->assertNull($cache->load($key));
    }

    public function testDistinctKeysStayDistinct(): void
    {
        $cache = $this->cache();
        $cache->store('a:b', 1);
        $cache->store('a/b', 2);
        $cache->store('a@b', 3);

        $this->assertSame([1, 2, 3], [$cache->load('a:b'), $cache->load('a/b'), $cache->load('a@b')]);
    }

    public function testASimpleKeyIsUsedAsItIs(): void
    {
        $pool = null;
        $cache = $this->cache(null, $pool);
        $cache->store('example.com', 'v');

        $this->assertTrue($pool->getItem('example.com')->isHit());
    }

    public function testAnEntryExpiresAfterItsTtl(): void
    {
        $clock = new MockClock('2026-01-01 00:00:00');
        $cache = $this->cache($clock);

        $cache->store('short', 'v', 60);
        $cache->store('forever', 'v');

        $clock->sleep(59);
        $this->assertSame('v', $cache->load('short'));
        $clock->sleep(2);
        $this->assertNull($cache->load('short'));
        $this->assertSame('v', $cache->load('forever'));
    }

    public function testThePoolIsFetchedOnlyAtFirstUse(): void
    {
        $fetched = 0;
        $cache = new PersistentCache(static function () use (&$fetched) {
            $fetched++;

            return new ArrayAdapter();
        });

        $this->assertSame(0, $fetched);
        $cache->load('x');
        $cache->store('x', 1);
        $this->assertSame(1, $fetched);
    }

    public function testFalseZeroAndTheEmptyStringComeBackAsStoredAndNullIsAMissThatCountsAsNone(): void
    {
        $cache = $this->cache();
        foreach ([false, 0, '', 0.0, '0', []] as $i => $value) {
            $cache->store('v' . $i, $value);
            $this->assertSame($value, $cache->load('v' . $i));
        }

        $cache->store('nothing', null);
        $this->assertNull($cache->load('nothing'));
        $this->assertFalse(isset($cache['nothing']));
        $this->assertFalse(isset($cache['v0']), 'isset() is false for a stored false, as before');
    }

    public function testStoringPrunesAnExpiredEntryOnlyWhenTheSeamSaysSo(): void
    {
        $pool = new class extends ArrayAdapter implements \Symfony\Component\Cache\PruneableInterface {
            public int $pruned = 0;

            /**
             * Counts how often the cache asks the pool to prune.
             */
            public function prune(): bool
            {
                $this->pruned++;

                return true;
            }
        };

        $never = new PersistentCache(static fn () => $pool, static fn (): bool => false);
        $never->store('a', 1);
        $this->assertSame(0, $pool->pruned);

        $always = new PersistentCache(static fn () => $pool, static fn (): bool => true);
        $always->store('a', 1);
        $always->store('b', 1);
        $this->assertSame(2, $pool->pruned);
    }

    public function testAPoolThatCannotPruneIsFine(): void
    {
        $cache = new PersistentCache(static fn () => new ArrayAdapter(), static fn (): bool => true);

        $this->assertTrue($cache->store('a', 1));
    }

    public function testTheDefaultDecisionIsOneInFiveHundred(): void
    {
        $pool = new class extends ArrayAdapter implements \Symfony\Component\Cache\PruneableInterface {
            public int $pruned = 0;

            /**
             * Counts how often the cache asks the pool to prune.
             */
            public function prune(): bool
            {
                $this->pruned++;

                return true;
            }
        };
        $asked = [];
        $next = 1;
        $cache = new PersistentCache(static fn () => $pool, null, static function (int $min, int $max) use (&$asked, &$next): int {
            $asked[] = [$min, $max];

            return $next;
        });

        $next = 1;
        $cache->store('a', 1);
        $next = 2;
        $cache->store('b', 1);
        $next = 500;
        $cache->store('c', 1);

        $this->assertSame(1, $pool->pruned, 'only a draw of 1 prunes');
        $this->assertSame([[1, 500], [1, 500], [1, 500]], $asked);
    }

    public function testTheRealDefaultPrunesRarely(): void
    {
        $pool = new class extends ArrayAdapter implements \Symfony\Component\Cache\PruneableInterface {
            public int $pruned = 0;

            /**
             * Counts how often the cache asks the pool to prune.
             */
            public function prune(): bool
            {
                $this->pruned++;

                return true;
            }
        };
        $cache = new PersistentCache(static fn () => $pool);
        for ($i = 0; $i < 5000; $i++) {
            $cache->store('k', $i);
        }

        $this->assertLessThan(60, $pool->pruned);
    }
}
