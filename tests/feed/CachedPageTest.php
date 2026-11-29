<?php

/**
 * PageCache tests
 */

namespace Shaarli\Feed;

/**
 * Unitary tests for cached pages
 */
class CachedPageTest extends \Shaarli\TestCase
{
    // test cache directory
    protected static $testCacheDir = 'sandbox/pagecache';
    protected static $url = 'http://shaar.li/feed/atom';
    protected static $filename;

    /**
     * Create the cache directory if needed
     */
    public static function setUpBeforeClass(): void
    {
        if (!is_dir(self::$testCacheDir)) {
            mkdir(self::$testCacheDir);
        }
        self::$filename = self::$testCacheDir . '/' . sha1(self::$url) . '.cache';
    }

    /**
     * Reset the page cache
     */
    protected function setUp(): void
    {
        foreach (glob(self::$testCacheDir . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /**
     * Create a new cached page
     */
    public function testConstruct()
    {
        new CachedPage(self::$testCacheDir, '', true, null);
        new CachedPage(self::$testCacheDir, '', false, null);
        new CachedPage(self::$testCacheDir, 'http://shaar.li/feed/rss', true, null);
        new CachedPage(self::$testCacheDir, 'http://shaar.li/feed/atom', false, null);
        $this->addToAssertionCount(1);
    }

    /**
     * Cache a page's content
     */
    public function testCache()
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null);

        $this->assertFileNotExists(self::$filename);
        $page->cache('<p>Some content</p>');
        $this->assertFileExists(self::$filename);
        $this->assertEquals(
            '<p>Some content</p>',
            file_get_contents(self::$filename)
        );
    }

    /**
     * "Cache" a page's content - the page is not to be cached
     */
    public function testShouldNotCache()
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, false, null);

        $this->assertFileNotExists(self::$filename);
        $page->cache('<p>Some content</p>');
        $this->assertFileNotExists(self::$filename);
    }

    /**
     * Return a page's cached content
     */
    public function testCachedVersion()
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null);

        $this->assertFileNotExists(self::$filename);
        $page->cache('<p>Some content</p>');
        $this->assertFileExists(self::$filename);
        $this->assertEquals(
            '<p>Some content</p>',
            $page->cachedVersion()
        );
    }

    /**
     * Return a page's cached content - the file does not exist
     */
    public function testCachedVersionNoFile()
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null);

        $this->assertFileNotExists(self::$filename);
        $this->assertEquals(
            null,
            $page->cachedVersion()
        );
    }

    /**
     * Return a page's cached content - the page is not to be cached
     */
    public function testNoCachedVersion()
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, false, null);

        $this->assertFileNotExists(self::$filename);
        $this->assertEquals(
            null,
            $page->cachedVersion()
        );
    }

    /**
     * Return a page's cached content within date period
     */
    public function testCachedVersionInDatePeriod()
    {
        $period = new \DatePeriod(
            new \DateTime('yesterday'),
            new \DateInterval('P1D'),
            new \DateTime('tomorrow')
        );
        $page = new CachedPage(self::$testCacheDir, self::$url, true, $period);

        $this->assertFileNotExists(self::$filename);
        $page->cache('<p>Some content</p>');
        $this->assertFileExists(self::$filename);
        $this->assertEquals(
            '<p>Some content</p>',
            $page->cachedVersion()
        );
    }

    /**
     * Return a page's cached content outside of date period
     */
    public function testCachedVersionNotInDatePeriod()
    {
        $period = new \DatePeriod(
            new \DateTime('yesterday noon'),
            new \DateInterval('P1D'),
            new \DateTime('yesterday midnight')
        );
        $page = new CachedPage(self::$testCacheDir, self::$url, true, $period);

        $this->assertFileNotExists(self::$filename);
        $page->cache('<p>Some content</p>');
        $this->assertFileExists(self::$filename);
        $this->assertNull($page->cachedVersion());
    }

    /**
     * readThrough rebuilds the page through the callback and caches it
     */
    public function testReadThroughRebuildsAndCaches(): void
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null);

        $calls = 0;
        $content = $page->readThrough(function () use (&$calls): string {
            $calls++;

            return '<p>Fresh content</p>';
        });

        static::assertSame('<p>Fresh content</p>', $content);
        static::assertSame(1, $calls);
        static::assertFileExists(self::$filename);
        static::assertSame('<p>Fresh content</p>', file_get_contents(self::$filename));

        // A second read hits the cache: the storage is not queried again.
        $content = $page->readThrough(function (): string {
            static::fail('The rebuild callback must not be called on a cache hit.');
        });
        static::assertSame('<p>Fresh content</p>', $content);
    }

    /**
     * readThrough does not cache when caching is disabled
     */
    public function testReadThroughWithoutCaching(): void
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, false, null);

        $calls = 0;
        $content = $page->readThrough(function () use (&$calls): string {
            $calls++;

            return '<p>Fresh content</p>';
        });

        static::assertSame('<p>Fresh content</p>', $content);
        static::assertSame(1, $calls);
        static::assertFileNotExists(self::$filename);
    }

    /**
     * A cache entry generated before an invalidation refuses to write its
     * outdated content back when the generation has been bumped meanwhile.
     */
    public function testCacheIgnoresStaleGeneration(): void
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null, 0);

        file_put_contents(
            self::$testCacheDir . '/' . CachedPage::GENERATION_FILE,
            '1'
        );

        $page->cache('<p>Outdated content</p>');
        static::assertFileNotExists(self::$filename);
    }

    /**
     * readThrough discards the rebuild result when the cache is invalidated
     * while the page is being generated.
     */
    public function testReadThroughDoesNotCacheAfterInvalidation(): void
    {
        $page = new CachedPage(self::$testCacheDir, self::$url, true, null, 0);

        $content = $page->readThrough(function (): string {
            // Simulate an invalidation occurring during the rebuild.
            file_put_contents(
                self::$testCacheDir . '/' . CachedPage::GENERATION_FILE,
                '1'
            );

            return '<p>Content built before invalidation</p>';
        });

        static::assertSame('<p>Content built before invalidation</p>', $content);
        static::assertFileNotExists(self::$filename);

        // The next request rebuilds the page from the current data.
        $freshPage = new CachedPage(self::$testCacheDir, self::$url, true, null, 1);
        $content = $freshPage->readThrough(function (): string {
            return '<p>Content built after invalidation</p>';
        });

        static::assertSame('<p>Content built after invalidation</p>', $content);
        static::assertSame('<p>Content built after invalidation</p>', file_get_contents(self::$filename));
    }

    /**
     * Concurrent rebuilds for the same URL are collapsed into a single one:
     * the waiting request reuses the result produced under the lock.
     */
    public function testReadThroughSingleFlightAcrossProcesses(): void
    {
        if (!function_exists('proc_open')) {
            static::markTestSkipped('proc_open is required for the single-flight test.');
        }

        $lockFile = self::$filename . '.lock';
        $readyFile = self::$testCacheDir . '/rebuild.ready';
        $releaseFile = self::$testCacheDir . '/rebuild.release';
        foreach ([$lockFile, $readyFile, $releaseFile] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        // Child process holds the rebuild lock for a short while, then writes
        // the cache entry exactly like a real in-flight generation would.
        $script = <<<'PHP'
<?php
$lockFile = $argv[1];
$cacheFile = $argv[2];
$readyFile = $argv[3];
$releaseFile = $argv[4];
$handle = fopen($lockFile, 'c');
flock($handle, LOCK_EX);
file_put_contents($readyFile, '1');
while (!file_exists($releaseFile)) {
    usleep(10000);
}
file_put_contents($cacheFile, '<p>Rebuilt once</p>');
flock($handle, LOCK_UN);
fclose($handle);
PHP;
        $process = proc_open(
            [PHP_BINARY, '--', $lockFile, self::$filename, $readyFile, $releaseFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes
        );
        static::assertIsResource($process);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);

        // Wait until the child actually owns the lock.
        for ($i = 0; $i < 100 && !file_exists($readyFile); $i++) {
            usleep(10000);
        }
        static::assertFileExists($readyFile);

        $page = new CachedPage(self::$testCacheDir, self::$url, true, null);
        $calls = 0;
        $readThrough = function () use ($page, &$calls): string {
            return $page->readThrough(function () use (&$calls): string {
                $calls++;

                return '<p>Duplicated rebuild</p>';
            });
        };

        // Let the child finish its rebuild while the parent is waiting on the lock.
        touch($releaseFile);
        $content = $readThrough();

        static::assertSame('<p>Rebuilt once</p>', $content);
        static::assertSame(0, $calls, 'Only one concurrent rebuild must happen.');

        $exitCode = proc_close($process);
        static::assertSame(0, $exitCode);
    }
}
