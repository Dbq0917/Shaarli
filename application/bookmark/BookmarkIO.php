<?php

declare(strict_types=1);

namespace Shaarli\Bookmark;

use malkusch\lock\exception\LockAcquireException;
use malkusch\lock\mutex\Mutex;
use malkusch\lock\mutex\NoMutex;
use Shaarli\Bookmark\Exception\DatastoreNotInitializedException;
use Shaarli\Bookmark\Exception\EmptyDataStoreException;
use Shaarli\Bookmark\Exception\InvalidWritableDataException;
use Shaarli\Bookmark\Exception\NotEnoughSpaceException;
use Shaarli\Bookmark\Exception\NotWritableDataStoreException;
use Shaarli\Config\ConfigManager;

/**
 * Class BookmarkIO
 *
 * This class performs read/write operation to the file data store.
 * Used by BookmarkFileService.
 *
 * Writes are atomic (temporary file + rename), so reads never need to be
 * synchronized with writes and never block regular page rendering.
 * The whole read-modify-write cycle is synchronized at the service level,
 * see BookmarkFileService::save().
 *
 * @package Shaarli\Bookmark
 */
class BookmarkIO
{
    /**
     * @var string Datastore file path
     */
    protected $datastore;

    /**
     * @var ConfigManager instance
     */
    protected $conf;


    /** @var Mutex */
    protected $mutex;

    /**
     * string Datastore PHP prefix
     */
    protected static $phpPrefix = '<?php /* ';
    /**
     * string Datastore PHP suffix
     */
    protected static $phpSuffix = ' */ ?>';

    /**
     * @var string|null Raw content of the datastore as read by the last read() call
     */
    protected $lastReadContent;

    /**
     * LinksIO constructor.
     *
     * @param ConfigManager $conf  instance
     * @param Mutex|null    $mutex deprecated: locking is handled by BookmarkFileService
     */
    public function __construct(ConfigManager $conf, ?Mutex $mutex = null)
    {
        if ($mutex === null) {
            // This should only happen with legacy classes
            $mutex = new NoMutex();
        }
        $this->conf = $conf;
        $this->datastore = $conf->get('resource.datastore');
        $this->mutex = $mutex;
    }

    /**
     * Reads database from disk to memory
     *
     * @return Bookmark[]
     *
     * @throws NotWritableDataStoreException    Data couldn't be loaded
     * @throws EmptyDataStoreException          Datastore file exists but does not contain any bookmark
     * @throws DatastoreNotInitializedException File does not exists
     */
    public function read()
    {
        if (! file_exists($this->datastore)) {
            throw new DatastoreNotInitializedException();
        }

        if (!is_writable($this->datastore)) {
            throw new NotWritableDataStoreException($this->datastore);
        }

        // Lock-free read: writes are atomic (see write()), so we always get a complete file.
        $this->lastReadContent = file_get_contents($this->datastore);
        if ($this->lastReadContent === false) {
            throw new NotWritableDataStoreException($this->datastore);
        }

        $links = $this->decode($this->lastReadContent);

        if (empty($links)) {
            if (filesize($this->datastore) > 100) {
                throw new NotWritableDataStoreException($this->datastore);
            }
            throw new EmptyDataStoreException();
        }

        return $links;
    }

    /**
     * Decodes raw datastore content into bookmarks.
     *
     * @param string $content Raw datastore file content
     *
     * @return Bookmark[]|mixed Decoded datastore content
     */
    public function decode(string $content)
    {
        // Note that gzinflate is faster than gzuncompress.
        // See: http://www.php.net/manual/en/function.gzdeflate.php#96439
        return unserialize(gzinflate(base64_decode(
            substr($content, strlen(self::$phpPrefix), -strlen(self::$phpSuffix))
        )));
    }

    /**
     * Returns the raw datastore content as read by the last read() call.
     * It can be used as a snapshot of the datastore at read time,
     * e.g. to merge concurrent changes.
     *
     * @return string|null Raw datastore content, null if read() has not been called
     */
    public function getLastReadContent(): ?string
    {
        return $this->lastReadContent;
    }

    /**
     * Saves the database from memory to disk
     *
     * The datastore is first written to a temporary file, then atomically
     * renamed over the actual datastore, so concurrent readers always see
     * a complete file and never need to wait on a lock.
     *
     * @param Bookmark[] $links
     *
     * @throws NotWritableDataStoreException the datastore is not writable
     * @throws InvalidWritableDataException
     */
    public function write($links)
    {
        if (is_file($this->datastore) && !is_writeable($this->datastore)) {
            // The datastore exists but is not writeable
            throw new NotWritableDataStoreException($this->datastore);
        } elseif (!is_file($this->datastore) && !is_writeable(dirname($this->datastore))) {
            // The datastore does not exist and its parent directory is not writeable
            throw new NotWritableDataStoreException(dirname($this->datastore));
        }

        $data = base64_encode(gzdeflate(serialize($links)));

        if (empty($data)) {
            throw new InvalidWritableDataException();
        }

        $data = self::$phpPrefix . $data . self::$phpSuffix;

        if (!$this->checkDiskSpace($data)) {
            throw new NotEnoughSpaceException();
        }

        $temporaryFile = tempnam(dirname($this->datastore), basename($this->datastore) . '.');
        if ($temporaryFile === false || file_put_contents($temporaryFile, $data) === false) {
            throw new NotWritableDataStoreException($this->datastore);
        }

        // tempnam() creates files with 0600 permissions: restore usual file permissions.
        chmod($temporaryFile, 0644);

        if (!rename($temporaryFile, $this->datastore)) {
            unlink($temporaryFile);
            throw new NotWritableDataStoreException($this->datastore);
        }

        // Keep track of the datastore content we just wrote.
        $this->lastReadContent = $data;
    }

    /**
     * Wrapper applying mutex to provided function.
     * If the lock can't be acquired (e.g. some shared hosting provider), we execute the function without mutex.
     *
     * @see https://github.com/shaarli/Shaarli/issues/1650
     *
     * @param callable $function
     */
    protected function synchronized(callable $function): void
    {
        try {
            $this->mutex->synchronized($function);
        } catch (LockAcquireException $exception) {
            $function();
        }
    }

    /**
     * Make sure that there is enough disk space available to save the current data store.
     * We add an arbitrary margin of 500kB.
     *
     * @param string $data to be saved
     *
     * @return bool True if data can safely be saved
     */
    public function checkDiskSpace(string $data): bool
    {
        if (function_exists('disk_free_space') === false) {
            return true;
        }

        return disk_free_space(dirname($this->datastore)) > (strlen($data) + 1024 * 500);
    }
}
