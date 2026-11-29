<?php

/**
 * Cache tests
 */

namespace Shaarli\Render;

use Shaarli\Feed\CachedPage;
use Shaarli\Security\SessionManager;
use Shaarli\TestCase;

/**
 * Unitary tests for cached pages
 */
class PageCacheManagerTest extends TestCase
{
    // test cache directory
    protected static $testCacheDir = 'sandbox/dummycache';

    // dummy cached file names / content
    protected static $pages = ['a', 'toto', 'd7b59c'];

    /** @var PageCacheManager */
    protected $cacheManager;

    /** @var SessionManager */
    protected $sessionManager;

    /**
     * Populate the cache with dummy files
     */
    protected function setUp(): void
    {
        $this->cacheManager = new PageCacheManager(static::$testCacheDir, true);

        if (!is_dir(self::$testCacheDir)) {
            mkdir(self::$testCacheDir);
        } else {
            array_map('unlink', glob(self::$testCacheDir . '/*'));
        }

        foreach (self::$pages as $page) {
            file_put_contents(self::$testCacheDir . '/' . $page . '.cache', $page);
        }
        file_put_contents(self::$testCacheDir . '/intru.der', 'ShouldNotBeThere');
    }

    /**
     * Remove dummycache folder after each tests.
     */
    protected function tearDown(): void
    {
        array_map('unlink', glob(self::$testCacheDir . '/*'));
        rmdir(self::$testCacheDir);
    }

    /**
     * Purge cached pages
     */
    public function testPurgeCachedPages()
    {
        $this->cacheManager->purgeCachedPages();
        foreach (self::$pages as $page) {
            $this->assertFileNotExists(self::$testCacheDir . '/' . $page . '.cache');
        }

        $this->assertFileExists(self::$testCacheDir . '/intru.der');
    }

    /**
     * Purge cached pages - missing directory
     */
    public function testPurgeCachedPagesMissingDir()
    {
        $this->cacheManager = new PageCacheManager(self::$testCacheDir . '_missing', true);

        $oldlog = ini_get('error_log');
        ini_set('error_log', '/dev/null');
        $this->assertEquals(
            'Cannot purge sandbox/dummycache_missing: no directory',
            $this->cacheManager->purgeCachedPages()
        );
        ini_set('error_log', $oldlog);
    }

    /**
     * Invalidating caches bumps the invalidation generation
     */
    public function testInvalidateCachesBumpsGeneration(): void
    {
        static::assertSame(0, $this->cacheManager->readGeneration());

        $this->cacheManager->invalidateCaches();
        static::assertSame(1, $this->cacheManager->readGeneration());

        $this->cacheManager->invalidateCaches();
        static::assertSame(2, $this->cacheManager->readGeneration());
    }

    /**
     * Each invalidation keeps its own generation increment
     */
    public function testConcurrentInvalidationsDoNotLoseBumps(): void
    {
        $managerA = new PageCacheManager(self::$testCacheDir, true);
        $managerB = new PageCacheManager(self::$testCacheDir, true);

        $managerA->invalidateCaches();
        $managerB->invalidateCaches();
        $managerA->invalidateCaches();

        static::assertSame(3, $this->cacheManager->readGeneration());
    }

    /**
     * A cache entry created before an invalidation cannot write its stale
     * result back after the purge, while a new entry can be cached again.
     */
    public function testStaleGenerationCannotResurrectPurgedCache(): void
    {
        // Caching only happens for logged-out visitors.
        $cacheManager = new PageCacheManager(self::$testCacheDir, false);

        $beforeInvalidation = $cacheManager->getCachePage('http://shaar.li/feed/rss');
        $beforeInvalidation->cache('old content');

        $cacheFile = self::$testCacheDir . '/' . sha1('http://shaar.li/feed/rss') . '.cache';
        static::assertFileExists($cacheFile);

        // Bookmark saved: caches are purged and the generation is bumped.
        $cacheManager->invalidateCaches();
        static::assertFileNotExists($cacheFile);

        // The rebuild started before the invalidation finishes afterwards:
        // its outdated content must not be written back to the cache.
        $beforeInvalidation->cache('old content');
        static::assertFileNotExists($cacheFile);

        // A request issued after the invalidation gets a fresh cache entry.
        $afterInvalidation = $cacheManager->getCachePage('http://shaar.li/feed/rss');
        $afterInvalidation->cache('new content');
        static::assertFileExists($cacheFile);
        static::assertSame('new content', file_get_contents($cacheFile));
    }

    /**
     * The generation marker is not removed by cache purges
     */
    public function testPurgeKeepsGenerationMarker(): void
    {
        $this->cacheManager->invalidateCaches();
        $this->cacheManager->purgeCachedPages();

        static::assertFileExists(self::$testCacheDir . '/' . CachedPage::GENERATION_FILE);
        static::assertSame(1, $this->cacheManager->readGeneration());
    }
}
