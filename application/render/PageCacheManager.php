<?php

namespace Shaarli\Render;

use DatePeriod;
use Shaarli\Feed\CachedPage;

/**
 * Cache utilities
 */
class PageCacheManager
{
    /** @var string Cache directory */
    protected $pageCacheDir;

    /** @var bool */
    protected $isLoggedIn;

    public function __construct(string $pageCacheDir, bool $isLoggedIn)
    {
        $this->pageCacheDir = $pageCacheDir;
        $this->isLoggedIn = $isLoggedIn;
    }

    /**
     * Purges all cached pages
     *
     * @return string|null an error string if the directory is missing
     */
    public function purgeCachedPages(): ?string
    {
        if (!is_dir($this->pageCacheDir)) {
            $error = sprintf(t('Cannot purge %s: no directory'), $this->pageCacheDir);
            error_log($error);

            return $error;
        }

        array_map('unlink', glob($this->pageCacheDir . '/*.cache'));

        return null;
    }

    /**
     * Invalidates caches when the database is changed or the user logs out.
     *
     * The invalidation generation is bumped (atomically, under an exclusive
     * lock): any page rebuild that started before this point will refuse to
     * write its now outdated result, so the purge cannot be undone by a
     * concurrent generation.
     */
    public function invalidateCaches(): void
    {
        $this->bumpGeneration();

        // Purge page cache shared by sessions.
        $this->purgeCachedPages();
    }

    /**
     * Get CachedPage instance for provided URL.
     *
     * @param string      $pageUrl
     * @param ?DatePeriod $validityPeriod Optionally specify a time limit on requested cache
     *
     * @return CachedPage
     */
    public function getCachePage(string $pageUrl, ?DatePeriod $validityPeriod = null): CachedPage
    {
        return new CachedPage(
            $this->pageCacheDir,
            $pageUrl,
            false === $this->isLoggedIn,
            $validityPeriod,
            $this->readGeneration()
        );
    }

    /**
     * Reads the current cache invalidation generation (0 when uninitialized).
     */
    public function readGeneration(): int
    {
        $generationFile = $this->pageCacheDir . '/' . CachedPage::GENERATION_FILE;
        if (!is_file($generationFile)) {
            return 0;
        }

        $generation = @file_get_contents($generationFile);

        return $generation === false ? 0 : (int) $generation;
    }

    /**
     * Atomically increments the cache invalidation generation.
     */
    protected function bumpGeneration(): void
    {
        if (!is_dir($this->pageCacheDir)) {
            return;
        }

        $generationFile = $this->pageCacheDir . '/' . CachedPage::GENERATION_FILE;
        $handle = @fopen($generationFile, 'c+');
        if ($handle === false) {
            return;
        }

        try {
            // Serialize concurrent invalidations so no bump can be lost.
            if (flock($handle, LOCK_EX)) {
                $generation = (int) stream_get_contents($handle);
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) ($generation + 1));
                fflush($handle);
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
